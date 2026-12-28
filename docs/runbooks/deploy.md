# Deploy Runbook

`bin/deploy` ships code to the production server, which runs **on the
same machine** as the development checkout but at its own path. Each
deploy builds a fresh release directory and flips a `current` symlink,
so the previous release is always still on disk — rolling code back is
one symlink swap and takes seconds. **Rollback never touches data**:
restoring the database or stored files is the backup suite's job
([Backup & Restore](backup-restore.md)).

## Layout

```
$DEPLOY_PATH/                  # set in deploy.conf — the prod root
├── releases/<timestamp>-<sha>/   # one full app per deploy
├── shared/
│   ├── .env                   # the real production .env — lives here, never in git
│   ├── storage/               # uploads, logs, framework state — survives releases
│   └── modules_statuses.json  # prod's module enable/disable toggles
└── current -> releases/<...>  # what nginx serves: $DEPLOY_PATH/current/public
```

Releases carry no `.git`, no `node_modules` (only the built
`public/build`), and a `--no-dev` vendor. `modules_statuses.json` is
shared because the committed copy reflects the dev tree's toggles — a
deploy must not silently re-enable or disable prod modules.

## First-time setup

Two paths in, depending on whether production keeps its directory:

- **`takeover`** — convert the existing, running tree at `DEPLOY_PATH`
  **in place** (the usual case: prod already lives at a path everything
  references). No nginx change: the docroot
  (`$DEPLOY_PATH/public`) becomes a symlink to `current/public`.
- **`init`** — build into a **fresh** `DEPLOY_PATH` and repoint the
  web server once, by hand.

### Taking over the existing path (`takeover`)

```bash
cp deploy.conf.example deploy.conf   # DEPLOY_PATH = the live prod root
bin/deploy takeover
```

With `DEPLOY_PATH=/var/www/erp`, the sequence is:

1. **Staging build** (no downtime — the old tree keeps serving): the
   whole releases structure is built at `/var/www/erp.deploy-staging`
   — `.env` and `storage/` copied out of the live tree, first release
   built, safety `backups:run --force` taken from the staging release
   (same `.env`, same database — aborts before touching the live tree
   if it fails).
2. **Swap** (short maintenance window; the 503 page shows): old tree
   `artisan down` → final storage catch-up rsync → migrate +
   `module:migrate` → `erp` moved aside to `erp.legacy-<ts>` → staging
   moved into place → `public` symlink created → caches rebuilt in the
   final location (the staging build baked staging paths into the
   cached config) → `artisan up` → health check. A failed health check
   auto-reverts the swap (the database is not reverted —
   `backups:restore` if needed).

Stop old-tree queue workers and the scheduler **before** confirming
the swap if jobs can write files — maintenance mode stops the web and
pauses workers between jobs, but does not drain one already running,
and a file it commits after the catch-up rsync stays behind in the
legacy tree.
3. **Finish by hand** (printed at the end): repoint the scheduler cron
   at `$DEPLOY_PATH/current`, retarget + restart any supervised queue
   workers, and confirm the web user still has write access to
   `shared/storage` — the storage copies run `rsync -a`, which drops
   ACLs; with `DEPLOY_WEB_USER` set the takeover re-applies the grant
   itself, without it apply the backup runbook's `setfacl` pattern.
   nginx is untouched.

Revert is always the two moves back (`mv` the new tree aside, `mv
erp.legacy-<ts> erp`). Decommission the legacy tree once things have
settled. Releases use relative shared links, so the deploy root can be
moved wholesale — that's what makes the swap safe.

### Building into a fresh path (`init`)

```bash
cp deploy.conf.example deploy.conf   # then edit DEPLOY_PATH etc.
bin/deploy init --env-from=/path/to/prod/.env [--from=/path/to/old/prod/root]
```

- `--env-from` imports the **running server's real `.env`** into
  `shared/.env` (mode 640 + web group). Never point it at a dev `.env` —
  prod's database, mail and backup destinations are configured there.
- `--from` (optional) rsyncs the old root's `storage/` and copies its
  `modules_statuses.json` into `shared/` — use it when adopting an
  existing tree so uploads and logs carry across. Without it, `init`
  creates an empty shared storage for a fresh install.
- `init` refuses to run if `$DEPLOY_PATH` already exists populated —
  except to **resume an init that failed halfway** (a tree with
  `.deploy-state/` but no `current` yet). It never modifies the
  running server; it ends with the first release already built and
  live under `current/` (health-checked as far as the web server
  allows), and afterwards prints the changes to make by hand:

  1. nginx docroot → `root $DEPLOY_PATH/current/public;` then
     `nginx -t && systemctl reload nginx`
  2. scheduler cron →
     `* * * * * cd $DEPLOY_PATH/current && php artisan schedule:run >> /dev/null 2>&1`
     (use prod's PHP, e.g. `php8.3`)
  3. supervised queue workers, if any → point their `command` at
     `$DEPLOY_PATH/current/artisan` so they follow releases after
     `artisan queue:restart`
  4. web-user write access to `shared/storage` if php-fpm runs as a
     different user — set `DEPLOY_WEB_USER` (e.g. `www-data`) and every
     deploy re-applies the ACL grant automatically; otherwise apply the
     same `setfacl` pattern as the backup runbook by hand

### Adopting a running server into a fresh path (`init --from`)

Prefer `takeover` for keeping the path; this section applies when
building into a *new* `DEPLOY_PATH` while the old root keeps serving —
anything uploaded after the copy lands only in the old tree and would
vanish at cutover. Adopt in this order:

1. `bin/deploy init --env-from=... --from=/path/to/old/root` (bulk
   copy; the old server keeps serving)
2. Cutover window: put the **old** tree in maintenance mode
   (`cd /path/to/old/root && php artisan down`) and stop its
   scheduler/queue writers
3. Final catch-up copy:
   `rsync -a /path/to/old/root/storage/ $DEPLOY_PATH/shared/storage/`
   (additive on purpose — files deleted in the old tree during the
   window survive in shared storage; safer than `--delete` over prod
   uploads. Clear stragglers by hand if the Document list shows
   anything gone.)
4. Make the nginx/cron changes from init's notes, retarget any
   supervisor worker command at `$DEPLOY_PATH/current/artisan`, and
   **restart the worker group** (`supervisorctl restart <group>` —
   workers stopped in step 2 do not come back on their own)
5. `cd $DEPLOY_PATH/current && php artisan up`

The same catch-up rsync (steps 2–3) is also the answer if you ever
need to reconcile storage that drifted while both trees existed.

## Routine deploy

```bash
git push                        # deploys must be reproducible from origin
bin/deploy deploy               # or: --ref=v2.1 / --ref=origin/hotfix
```

What it does:

1. **Build** (no downtime — `current` keeps serving): exports the
   committed tree, links `shared/` state in, `composer install
   --no-dev`, `npm ci && npm run build`, fixes `public/storage`.
2. **Cutover** (short maintenance window; the self-contained 503 page
   shows): `artisan down` → `backups:run --force` **in the live
   release** (real data, real `.env` — the safety net before
   migrations; abort the deploy rather than migrate without it) →
   `queue:restart` → storage ACL re-grant when `DEPLOY_WEB_USER` is
   set → `migrate --force` + `module:migrate --force` in
   the new release → `config/route/view:cache` → symlink flip →
   `artisan up` → `queue:restart` → optional `DEPLOY_FPM_RELOAD`.
3. **Health check** on `APP_URL/up` (or `DEPLOY_HEALTH_URL`). If it
   fails, the script swaps straight back to the previous release and
   says so loudly. Migrations are **not** rolled back automatically —
   if the new schema is the problem, restore data per the backup
   runbook.

Preflights: ref must exist on origin (unpushed commits are refused),
~3 GB free space, a lock so two deploys can't interleave
(`.deploy-state/lock`).

One bounded race to know about: `queue:restart` asks workers to
finish their current job and exit — it does not wait. A long-running,
database-writing job can therefore overlap the migration window
(maintenance mode stops the web, not the queue). Deploy outside
job-heavy periods, or stop supervisor workers first and restart them
after, when that matters.

## Rollback

```bash
bin/deploy rollback             # swap current back to the previous release
bin/deploy rollback --to=20261221-143000-a1b2c3d
bin/deploy status               # see what's on disk first
```

Rollback re-warms the caches, brings the app back up and health-checks
it. The database is untouched: old code generally tolerates the newer
schema (migrations here are additive), and if it doesn't, the answer
is `backups:restore`, not schema surgery. Rolling back again
re-advances to the release you left.

One caveat: rollback returns code, not feature state. A feature whose
code keeps bookkeeping rows the old release cannot maintain should
not be rolled back over its own data — normalise the data first, not
just the run status (for the employee-advances release: reverse
processed runs whose payslips carry deductions, and on retained draft
payslips clear the deduction AND restore `net_pay` to
`round(gross - payg_withheld, 2)` — or simply remove and re-add those
payslips — before rolling back; the old code recomputes net without
the deduction and will mis-handle the advance balances the rows still
hold).

Old releases beyond `DEPLOY_KEEP` (default 5) are pruned after each
deploy; the current and previous releases are never pruned.

## Configuration (`deploy.conf`)

| Key                 | Default     | Meaning                                              |
| ------------------- | ----------- | ---------------------------------------------------- |
| `DEPLOY_PATH`       | — (required) | prod root; nginx serves `$DEPLOY_PATH/current/public` |
| `DEPLOY_REF`        | `origin/main` | ref to deploy; must exist on origin                  |
| `DEPLOY_PHP_BIN`    | `php`       | PHP for artisan/composer in releases                 |
| `DEPLOY_COMPOSER`   | `composer`  | composer binary                                      |
| `DEPLOY_KEEP`       | `5`         | releases kept for rollback                           |
| `DEPLOY_HEALTH_URL` | `APP_URL` from `shared/.env` | health-check base (`/up` is appended); `none` skips the check |
| `DEPLOY_BACKUP`     | `1`         | `backups:run --force` before migrating               |
| `DEPLOY_FPM_RELOAD` | —           | optional command after cutover (e.g. reload php-fpm) |
| `DEPLOY_WEB_USER`   | —           | web user (e.g. `www-data`) re-granted ACL access to `shared/storage` after storage imports and deploy backups |

PHP here is managed with **phpenv**. `bin/deploy` resolves the real
binary behind the phpenv shim (a PATH shim in front of phpenv's own
shims recurses), and pinning a version is a matter of setting
`PHPENV_VERSION=<ver>` in `deploy.conf`. For a non-phpenv server,
point `DEPLOY_PHP_BIN` at the version prod's php-fpm runs.

## Troubleshooting

- **500 with `MissingAppKeyException` after `config:clear`:** php-fpm's
  user cannot read `shared/.env`. It must be readable by the web user
  (`chgrp www-data shared/.env && chmod 640 shared/.env`); init and
  takeover install it that way (640 + web group, falling back to
  world-readable when the group can't be set). A cached config masks
  the problem because the key is baked into the cache file — it
  surfaces the moment the cache is cleared.
- **Backups page reports the local destination inaccessible
  ("Failed to open directory: Permission denied") after a takeover or
  storage import:** the storage copies run `rsync -a`, which drops
  POSIX ACLs — dirs the console user owns with tight modes (e.g.
  `shared/storage/app/backups/<name>/`, 0770) then lock the web user
  out. Set `DEPLOY_WEB_USER` so imports and deploys re-apply the
  grant, and heal the tree now with the backup runbook's `setfacl`
  pair (the archives themselves were fine — the page could not list
  them).
- **Module config reads null on prod (blank account codes, BAS label
  mappings gone):** the config cache was built without publishing
  module configs first. `mergeConfigFrom` is skipped under a warm
  cache, so deploys publish each enabled module's config into `config/`
  before `config:cache` (the providers declare `publishes()` — see
  docs/modules.md). `php artisan config:clear` is the immediate
  mitigation; never hand-run `config:cache` on a release without
  running `module:publish-config <Module>` first. Rollbacks
  deliberately run `config:clear` instead of rebuilding, so an old
  release predating `publishes()` still boots correctly.
- **`Class "Modules\…\Providers\…ServiceProvider" not found` during
  `composer install`, with "Plugins have been disabled automatically as
  you are running as root":** the takeover/deploy was run with sudo.
  Composer disables all plugins for root, so the wikimedia merge
  plugin never merges the module autoload. Remove the leftover staging
  tree (`<path>.deploy-staging` — it only ever holds copies), and
  rerun as the normal user. The script now refuses to start as root.
- **Stuck in maintenance mode** after a failed deploy: the 503 page is
  served from `storage/framework/down` (shared storage). `cd
  $DEPLOY_PATH/current && php artisan up`, or `bin/deploy rollback`.
- **`another deploy/rollback is already running`**: a stale lock after
  a kill — remove `$DEPLOY_PATH/.deploy-state/lock` once you're sure
  nothing is running.
- **Health check fails on both releases**: look at
  `shared/storage/logs/laravel.log`; the deploy itself is fine, the
  app has a runtime problem (often `.env`/service connectivity).
- **Full transcript of every deploy** is kept under
  `$DEPLOY_PATH/.deploy-state/console-*.log`, with one-line history in
  `deploys.log` (`bin/deploy status` shows the tail).
- **Testing the tooling**: point `--conf` at a scratch config with
  `DEPLOY_PATH` under `/tmp`, a synthetic sqlite `.env` with no
  `BACKUP_*` keys, and `--no-backup`. Never rehearse against the real
  backup destinations — they hold real prod data.

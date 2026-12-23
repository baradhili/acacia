# Backup & Restore Runbook

The application's backup feature is built on
[spatie/laravel-backup](https://github.com/spatie/laravel-backup) and
covers the seven heads of the Tao of Backup. A backup is only as good
as its weakest head, and a restore is only proven by actually testing
it — the feature ships both.

| Tao head | How it is covered |
|---|---|
| 1. Coverage | One complete unit per run: a single zip holding the database dump, **everything** on the public storage disk (uploads, logos, photos), and `.env`. Only caches/logs/framework state are excluded. |
| 2. Frequency | Daily at 04:00 via the scheduler, honouring the admin's frequency setting (daily/weekly/monthly); manual "Run Backup Now"; `backups:run --force` for after-significant-change runs. |
| 3. Separation | Every disk in `BACKUP_DESTINATION_DISKS` receives a full copy — configure the offsite destination (S3 or SFTP) from the Backups page, or the env-driven `s3-backups` disk, so at least one copy is offsite. |
| 4. History | Grandfather-father-son retention — everything kept 7 days, then a daily survives 4 weeks, a weekly survives 12 months, a monthly survives 2 years, then one per year (env-tunable, see `config/backup.php`). |
| 5. Testing | `backups:test-restore` restores the newest archive into a scratch database and verifies it — live data is never touched. |
| 6. Security | Archives are AES-encrypted (`BACKUP_ARCHIVE_PASSWORD`); every archive is inventoried with a SHA-256 and verified daily — corrupt or missing copies are flagged. |
| 7. Integrity | `backups:verify` snapshots the source (per-file hashes, per-table counts) daily and reports changes since the previous snapshot, so silent corruption is caught before it flows into backups. |

The admin **Backups** page (profile dropdown → Backups) is the control
surface: run, verify, test-restore, schedule, and the archive /
snapshot / restore-test history.

## What a backup contains

One zip per destination disk under `{disk-root}/{BACKUP_NAME}/`
(default name `acacia`), e.g. `/backups/acacia/2026-10-07-04-00-00.zip`:

- `db-dumps/*.sql` — the full database (native PHP sqlite dumper or
  `mysqldump` for MySQL);
- `storage/app/public/**` — the public storage disk, verbatim;
- `.env` — the environment file.

Entries are relative to the project root. When a password is
configured the whole zip is AES-256 encrypted — a stolen copy is
useless without the key.

## Configuration

```dotenv
# Local destination — point at dedicated storage (ideally an
# external volume) so backups survive losing the app disk.
# When PHP runs with open_basedir, the root must sit inside one of
# its allowed paths — an outside root makes every read and write of
# the disk throw, so the Backups page warns and runs refuse until
# BACKUP_PATH moves inside the allowed paths or the ini is widened
# (add the root to open_basedir for both php-fpm and the CLI, then
# restart php-fpm).
BACKUP_PATH=/backups

# Troubleshooting: backups run both as the web user (the Run Now
# button, php-fpm) and the console user (scheduler, artisan) — spatie
# stages the zip in storage/app/backup-temp, so whoever creates that
# dir first must not lock the other out:
#   setfacl -m u:www-data:rwx,u:<console-user>:rwx storage/app/backup-temp
#   setfacl -d -m u:www-data:rwx,u:<console-user>:rwx storage/app/backup-temp
# Symptom of getting it wrong: "mkdir(): Permission denied" from
# spatie/temporary-directory the moment a backup starts. The same
# dual-user dynamic applies to the destination tree itself: the
# backups disk creates directories 0755 (directory_visibility), but
# only the creating user (plus ACL grants) can write into a
# destination dir — if the Backups page ever reports the local disk
# as unreachable ("Failed to open directory: Permission denied"),
# re-run the setfacl pair (with -R, as the owning user or root) on
# {BACKUP_PATH} and the {name}/ directory inside it.
#
# Under the bin/deploy releases layout a default BACKUP_PATH resolves
# into shared/storage through the release's storage symlink — the path
# the page shows then starts with releases/<ts>-<sha>/, but the
# archives live in shared/. Takeover/init import that storage with
# rsync -a, which drops ACLs, so bin/deploy re-applies the grant
# (DEPLOY_WEB_USER in deploy.conf) after every import and deploy
# backup; the pair above remains the manual fix when it warns.

# Offsite separation: configure the offsite destination from the
# admin Backups page (S3 or SFTP; credentials are encrypted at rest,
# saving runs a connection test and enabling only sticks once the
# test passes — it publishes the `offsite` disk into
# BACKUP_DESTINATION_DISKS automatically). The env route below
# remains as the file-based alternative for it.
BACKUP_DESTINATION_DISKS=backups
BACKUP_S3_KEY=...
BACKUP_S3_SECRET=...
BACKUP_S3_REGION=ap-southeast-2
BACKUP_S3_BUCKET=acacia-backups

# Encryption (strongly recommended in production)
BACKUP_ARCHIVE_PASSWORD=long-random-secret

# Failure notifications — failure mails carry the error message and
# destination facts only; the full stack trace lives in the
# application log (the mail says as much).
BACKUP_NOTIFICATION_EMAIL=admin@example.com

# Retention — spatie's cascading GFS tiers, defaults shown. Everything
# is kept 7 days; a daily survives 4 weeks; a weekly survives 12
# months; a monthly survives 2 years; then one per year.
BACKUP_KEEP_ALL_DAYS=7
BACKUP_KEEP_DAILY_DAYS=28
BACKUP_KEEP_WEEKLY_WEEKS=52
BACKUP_KEEP_MONTHLY_MONTHS=24
BACKUP_KEEP_YEARLY_YEARS=2
```

The scheduler needs the usual cron entry:

```bash
* * * * * cd /path/to/prod && php artisan schedule:run >> /dev/null 2>&1
```

With `bin/deploy` the path is `$DEPLOY_PATH/current` — see
[deploy.md](deploy.md).

## Daily operation

- `backups:run` (04:00) — backup + cleanup + inventory + snapshot.
- `backups:verify` (04:30) — re-hash every archive against its
  recorded checksum; snapshot the source and report changes. Corrupt
  or missing archives flip the Backups page red.
- Backups page → **Test Restore Now** (or `backups:test-restore`)
  proves the newest archive restores.

## Restoring

### Test restore (never touches live data)

```bash
php artisan backups:test-restore                 # newest ok archive
php artisan backups:test-restore --file=2026-10-07-04-00-00.zip
php artisan backups:test-restore --path=/mnt/usb/rescue.zip       # any zip on this filesystem
```

Sources resolve exactly like `backups:restore`'s (see below):
`--disk/--file` finds the inventory row, and when there is none —
the fresh-server case, where the inventory was lost with the
database — searches the destination disks and registers what it
finds; `--path` tests any zip on this filesystem. Ad-hoc archives
have no integrity snapshot to compare row counts against, so their
verdict rests on the engine's integrity check alone (the recorded
result says so).

Extracts the dump and rebuilds it into a scratch database of the
dump's own engine — a sqlite file under `storage/app/backup-restore/`
(`PRAGMA integrity_check`) when the app runs sqlite, or a
create-and-drop `erp_restore_test_*` database on the configured
MySQL server (`CHECK TABLE` over every restored table) when it runs
MySQL: a mysqldump file cannot be imported into sqlite (the dialects
differ from the first `unsigned`). Row counts are compared against
the integrity snapshot taken with that backup; results and details
are recorded on the Backups page.

MySQL hosts need a one-time, narrowly-scoped grant so the app user
can create, drop and — crucially — import into the scratch
databases (the dump's own `LOCK TABLES` pairs are skipped by the
importer, but the tables themselves need CREATE/INSERT/SELECT/ALTER/
INDEX inside the scratch; MariaDB reports such shortfalls as 1044
"access denied to database"). As root:

```sql
GRANT ALL PRIVILEGES ON `erp_restore_test_%`.* TO '<db-user>'@'<db-host>';
FLUSH PRIVILEGES;
```

The pattern reaches only the throwaway `erp_restore_test_*`
databases — never real data. Without it the test fails cleanly with
the reason and nothing else is affected.

### Live restore (database)

```bash
php artisan backups:restore                      # lists recent archives, explains
php artisan backups:restore --file=2026-10-07-04-00-00.zip          # dry run
php artisan backups:restore --file=2026-10-07-04-00-00.zip --force  # actually restores
php artisan backups:restore --path=/mnt/usb/rescue.zip --force      # any zip on this filesystem
```

A source resolves in two modes. `--disk/--file` uses the inventory
row; when there is none it searches the destination disks (trying
the file name and its `{BACKUP_NAME}/` prefix) and registers what it
finds — so a fresh server with an empty inventory can restore
straight from the `s3-backups` or `offsite` destination. Only
destination disks are searched, and a freshly registered archive
says so (nothing has verified it before). `--path` restores any zip
on this filesystem — the rescue download, the usb stick, a copy
fetched from storage by hand; the command warns that no checksum has
ever been verified for it. A `--path` **directory** lists the
archives under it (itself and one level of subdirectories deep —
spatie stores archives under the `{BACKUP_NAME}/` prefix), newest
first, so you can pick one instead of knowing its name upfront.
Paths outside the paths `open_basedir` allows are refused with the
fix-it message.

#### Restoring from another instance

To pull a backup across from a second Acacia install (a scratch
copy, the old server, another firm's books on a new one):

```bash
php artisan backups:restore --path=../erp/storage/app/backups/   # lists the archives there
php artisan backups:test-restore --path=../erp/storage/app/backups/acacia/<newest>.zip
php artisan backups:restore --path=../erp/storage/app/backups/acacia/<newest>.zip --force
```

Two things must line up for a cross-instance restore to work:

- **Archive password** — the other instance's zips decrypt with its
  own `BACKUP_ARCHIVE_PASSWORD`; set this instance's env to match
  for the restore (or temporarily point at that instance's `.env`),
  then restore it afterwards.
- **Database engine** — the dump speaks the engine the *other*
  instance ran. A sqlite dump cannot import into MySQL and vice
  versa; the instances must share the engine (the scratch
  test-restore settles the question safely before anything live).

Foreign archives carry no integrity snapshot here, so the
test-restore's verdict rests on the integrity check alone — and the
restored database *replaces* this instance's, inventory included.

The command always takes a **fresh pre-restore backup first** and the
restorer keeps its own safety copy; a failed restore rolls back to
that copy. Any retained archive can be chosen — that is the
point-in-time choice. SQLite restores rebuild into a new database
file and swap it in after validation; because long-running web/queue
processes hold the old file open, **restart them after a restore**
(put the app in maintenance first on a busy system), then run
`backups:test-restore` and `php artisan migrate:status`.

MySQL restores import through the `mysql` CLI with the same
safety-copy-then-verify shape.

### Selective restore (single files)

Zip entries are project-root relative, so one file or subtree comes
back without a full restore (the zip asks for the password when
encrypted):

```bash
unzip -j /backups/acacia/2026-10-07-04-00-00.zip 'storage/app/public/uploads/2026/10/*' -d /tmp/restore
# then copy what you need back under storage/app/public
```

### New server / disaster recovery

1. Provision the host, clone the repository, `composer install`.
2. Restore `.env` from the archive (or rebuild it; the archive's copy
   includes the backup password itself — keep that secret safe).
3. Bring the archive within reach — the inventory is empty on a fresh
   server (it lived in the lost database), but the restore commands
   fall back to searching the destination disks, and `--path` takes a
   zip from anywhere:
   - **Remote destination:** set the `BACKUP_S3_*` env and add
     `s3-backups` to `BACKUP_DESTINATION_DISKS`, then
     `php artisan backups:restore --disk=s3-backups --file=<newest>.zip --force`.
     (The GUI-configured `offsite` disk cannot be used *before* the
     restore — its credentials live in the database being restored —
     so use the env disk, or reconfigure offsite from the Backups
     page after a fresh `migrate` and an admin login.)
   - **Any local copy:** download/scp the zip anywhere the PHP process
     can read, then `php artisan backups:restore --path=/tmp/rescue.zip --force`.
4. `composer dump-autoload && php artisan migrate:status`, restart
   workers, spot-check the books. The archive restored from is now in
   the inventory — `backups:verify` re-checks it from here on.

## Encryption and key rotation

- `BACKUP_ARCHIVE_PASSWORD` encrypts every future archive at rest.
  The restore tooling reads it from the environment automatically.
- If the password is compromised: treat old archives as burnt —
  destroy them at the storage layer, set the new password, run
  `backups:run --force`. Archives cannot be re-encrypted in place;
  they are immutable by design.

## Integrity snapshots (source health)

Each `backups:run` and `backups:verify` records a
`backup_integrity_snapshots` row: per-file SHA-256s across the public
disk and per-table row counts, plus the diff since the previous
snapshot. Investigate unexpected diffs (files removed, tables
shrinking) **before** they propagate into subsequent backups. The
operational `backup_*` tables themselves are excluded from manifests.

## Legacy archives (pre-Oct 2026, `backup:create`)

Older runs left `.sql.gz`/`.sqlite.gz` dumps under `{BACKUP_PATH}/db/`
and `.tar.gz` file archives under `{BACKUP_PATH}/files/`. They are not
in the new inventory; restore them manually:

```bash
# SQLite snapshot (VACUUM INTO)
gunzip -c db/database_*.sqlite.gz > database/database.sqlite
# Textual dump (either engine)
gunzip -c db/erp_*.sql.gz | mysql -u root -p erp
# Files
tar -xzvf files/files_*.tar.gz -C storage/app
```

Archive these directories away once anything depends on them; the new
engine never writes them.

## Verification schedule

| Test | Frequency | How |
|---|---|---|
| Archive checksums + presence | Daily, automatic | `backups:verify` |
| Source integrity snapshot | Daily, automatic | `backups:verify` |
| Scratch restore test | After each backup-worthy change; at least monthly | Backups page → Test Restore Now |
| Full disaster-recovery drill | Annually | New-server runbook above, on a scratch host |

Would you be comfortable erasing your disk right now and restoring
from backup? If not, run a test restore and find out why.

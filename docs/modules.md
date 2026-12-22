# Modules

The app is modularised with [nwidart/laravel-modules](https://nwidart.github.io/laravel-modules/)
(v13): each feature module is a mini-Laravel package under `Modules/<Name>/`,
discovered by its `module.json` and booted through its service provider.
Akaunting's architecture is the reference — their `modules/` directory is a
per-deployment drop-zone and the core exposes the registration contracts apps
hook into.

## Shipped modules

| Module | Owns | Notes |
|---|---|---|
| `Payroll` | Pay runs (weekly→quarterly), employees, PAYG withholding + super (NAT 1004), the wage reports (tax and super still owed per payee, wage payments by financial year), PSI assessment with PSI-residual director payslips | config exposed as `config('payroll.*')` |
| `Reconciliation` | Bank statement import, matching + learning, counterparty rules | bank tables live in the core squashed schema |
| `Shares` | Shareholding ledger, franking account, dividend runs | company identity (CompanyShareholder/ShareClass) stays core |
| `Crm` | Leads through the sales funnel, activity history, client conversion, monthly sales targets | first module authored in place (its migrations ship in the module) |
| `Resumes` | Employee resumes on the modified JSON Resume schema: upload against a payroll payee, keyword tailoring, PDF (LuaLaTeX) / DOCX (PHPWord) / JSON / LaTeX exports | depends on Payroll (employees FK); schema vendored in the module; view/export open to all signed-in staff, upload/delete limited to admins and the payee's linked user (`employees.user_id`); ships the partial the payroll payee view lists |
| `Skills` | The skill register: a library of skills linked to payroll payees at a proficiency level (beginner → expert) and to the core service catalogue as required skills | depends on Payroll (employee_skill FK); the core `Service` model stays untouched — both link tables are owned by the module; browsing open to all signed-in staff, editing (library CRUD + both matrices) limited to admins/accountants; the payroll payee view lists a payee's skills via a `Route::has`-guarded include (the Resumes pattern); bulk import from Rich Skills Descriptor (RSD) JSON files — idempotent on the RSD id, full descriptor kept in `skills.rsd` |
| `Taxation` | AU statutory reporting on the cash basis the ledger keeps: the GST report, the quarterly BAS (with lodgement freezing and ATO settlements) and the ATO Company Tax Return | extracted from the core `ReportController`; every URL and route name unchanged; config stays under the `ato_tax_report` key; the bas_* table migrations remain in the core schema (the Reconciliation bank-tables precedent); W1/W2 (Payroll) and franking/dividend labels (Shares) are `class_exists` soft deps, now module-to-module; report screens open to all signed-in staff, freezing/settling admin/accountant |
| `Practice` | Time and project analytics over the core time tracking: time by client/staff/project, the client-facing project timesheet, both project-profitability screens, and the hours-this-month/unbilled-time dashboard widgets | extracted from the core `ReportController` and `ProjectController`; every URL and route name unchanged; reads only core models — the time-tracking master data (projects, time entries, the timesheet grid) stays core; the profitability summary keeps its admin/accountant gate |
| `Proposals` | Quotes and estimates: line-item estimates with sections, optional extras and the draft → sent → accepted → converted lifecycle, conversion to invoices, and the CRM proposal-stage hand-off | extracted from the core `EstimateController`/`Estimate` models; every URL and route name unchanged; the estimates tables stay in the core squashed schema (the Reconciliation bank-tables precedent); the documents morph seam keeps resolving legacy `App\Models\Estimate` rows via a provider morph-map alias (no data migration); reads core Client/Project/Service/Invoice models; the CRM lead link is a module-to-module soft dep (`class_exists` in the controller, `Route::has` guards in the CRM lead view) |

All nine carry `"core": true` in their manifest — they ship with the app and
cannot be uninstalled from the GUI (only disabled). `modules_statuses.json`
is committed so fresh clones boot with them enabled; disabling from the GUI
rewrites it locally, which is per-deployment state.

## Module anatomy

```
Modules/Payroll/
├── module.json          # name, alias, version, providers, core flag
├── composer.json        # PSR-4 Modules\Payroll\ → "" (merged by the
│                        #   wikimedia composer-merge-plugin — root
│                        #   composer.json extra.merge-plugin includes
│                        #   Modules/*/composer.json)
├── Providers/PayrollServiceProvider.php
├── routes/web.php
├── Http/Controllers/  Models/  Services/  Mail/  Console/
├── resources/views/   # feature-named dirs (payroll/, psi/)
├── database/migrations/
├── config/config.php  # merges as config('payroll.*')
└── Tests/             # runs in the phpunit "Modules" suite
```

## The registration contracts

Modules never edit shell views. From the service provider's `boot()`:

- **Config** — `mergeConfigFrom(__DIR__.'/../config/config.php', '<key>')`
  **plus** a matching
  `$this->publishes([__DIR__.'/../config/config.php' => config_path('<key>.php')], 'config')`.
  Both are required: `mergeConfigFrom` is a no-op once the
  configuration is cached, so production's `config:cache` only sees
  module config that has been published into `config/` first — deploys
  run `module:publish-config <Module>` per module before caching, and
  the published name must be the merge key (Taxation publishes
  `ato_tax_report.php`, not `taxation.php`). A module with config but
  no `publishes()` reads as nulls under a warm cache.

- **Nav** — `App\Support\Nav`: `addSidebar(items)`, `addTopbar(items)` and
  `addTopbarChild('DropdownLabel', $item)` to slot one item into another
  module's — or the core's — dropdown (the child's active-route patterns
  join the dropdown's) — e.g. PSI Assessment under Setup, the Taxation
  BAS item under Reports, or Resumes under the Employees section Payroll
  owns. Module providers boot before the core registers its dropdowns,
  so `addTopbarChild` children may arrive before their dropdown exists —
  the registry holds them and attaches them when the dropdown registers.
  Items carry `type` (link/heading/divider/dropdown), `position`, `roles`,
  `active` route patterns, `icon` (inner SVG) and optional `add` shortcut
  routes. A dropdown with no `roles` of its own can mix gated and open
  children (Employees: the admin/accountant payee master data plus the
  staff-visible Resumes item) — children filter individually and an
  emptied dropdown drops out.
- **Dashboard widgets** — `App\Support\Widgets::add(class, span, position, label)`;
  the dashboard grid renders each user's saved layout over the registry
  (ids = class basenames, which the `widget_preferences` rows persist);
  the label is a translation key (e.g. `widgets.labels.pipeline` — keys
  live in `lang/en/widgets.php`) shown by the edit-mode catalog, and
  position slots the widget into the shipped default grid.

## Hard-won rules for new modules

1. **Module routes must declare the `web` group explicitly**
   (`Route::middleware(['web', 'auth', ...])`). Provider-loaded routes
   inherit no group — without `SubstituteBindings` controllers receive
   *empty models*, and sessions/CSRF drop.
2. **Watch same-namespace references when moving code.** A class that
   referenced `PeriodLockService` unqualified inside `App\Services` needs
   `use App\Services\PeriodLockService;` once it lives in a module
   namespace.
3. **Module migrations run in isolated processes** (see
   `ModuleManager::runArtisan`) — an in-process `Artisan::call` shares the
   caller's DB transaction, which sqlite refuses.
4. **Factories stay in `database/factories`**; a moved model pins them via
   `newFactory()` because the convention resolves module models to a
   non-existent module factory namespace.
5. **Core → module seams degrade via `class_exists`** (the BAS W1/W2 labels
   on Payroll; the franking hook, tax-report balances and opening-share
   backfill on Shares — both now invoked from the Taxation module's
   reports, module-to-module). Keep this pattern for new soft
   dependencies.
6. **Resource route parameters must match the controller's variable.**
   `Route::resource('payroll-employees', ...)` generates `{payroll_employee}`;
   a controller typing `Employee $employee` silently receives an *empty*
   model — no 404, just wrong behaviour (edit renders the create form,
   update inserts duplicates). Declare
   `->parameters(['payroll-employees' => 'employee'])`.
7. **A `method="POST"` form aimed at a PUT route needs `@method('PUT')`**
   — on the edit variant only, or the create POST gets spoofed into a
   405. Cover it in tests with a spoofed
   `$this->post($url, ['_method' => 'PUT', ...])`, which exercises the
   real browser path.

## Installing and managing modules

The admin **Modules** screen (user menu → Admin → Modules) lists installed
modules with enable/disable, update for git-installed ones, and uninstall
(rolls back the module's migrations — dropping its tables — and deletes the
directory; refused for `core: true`).

**Install from GitHub**: paste an `https://github.com/…` repository URL. The
repo is cloned to a temp dir, its `module.json` validated (name, version,
providers; the module root or one `Modules/<Name>/` level deep), then moved
into `Modules/`, autoloaded, migrated and enabled — a failed install leaves
nothing behind. Local paths under the project are accepted in non-production
environments (used by the hermetic `ModulesAdminTest` fixture).

CLI equivalents: `module:list`, `module:enable/disable <Name>`,
`module:migrate`, `module:migrate-rollback`.

## Splitting a module into its own repository

History is preserved with a subtree split:

```bash
git subtree split -P Modules/Payroll -b split/erp-payroll
git push git@github.com:you/erp-payroll.git split/erp-payroll:main
```

Then uninstall the shipped copy and install from the new repository URL on
the Modules screen — the module becomes a git checkout (Update button
appears, `module:update` fast-forwards it).

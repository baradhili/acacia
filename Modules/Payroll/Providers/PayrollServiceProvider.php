<?php

namespace Modules\Payroll\Providers;

use App\Models\User;
use App\Support\Nav;
use Illuminate\Support\ServiceProvider;
use Modules\Payroll\Console\Commands\SyncUsersCommand;
use Modules\Payroll\Observers\UserObserver;

/**
 * The Payroll module's boot: routes, views, migrations, its config
 * (exposed under the top-level 'payroll' key exactly as before the
 * module existed, so PayrollService's config reads are untouched) and
 * its contributions to the shell — the sidebar Payroll entry, the
 * Employees topbar section, the PSI Assessment item under the Setup
 * dropdown and the Wage Payments report under the Reports dropdown.
 */
class PayrollServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/config.php', 'payroll');

        // mergeConfigFrom is skipped when the config is cached, so the
        // same file must be publishable into config/ for `config:cache`
        // to capture it (deploys run module:publish-config first).
        $this->publishes([__DIR__.'/../config/config.php' => config_path('payroll.php')], 'config');

        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');

        $this->loadRoutesFrom(__DIR__.'/../routes/web.php');

        // Every staff-side user shows as a payee (portal clients
        // excepted) — seeded on user creation, backfilled with
        // payroll:sync-users.
        User::observe(UserObserver::class);

        $this->commands([
            SyncUsersCommand::class,
        ]);

        // Views resolve by their existing feature-namespaced names
        // ('payroll.index', 'psi.index') via the added location; the
        // 'payroll::' namespace exists for explicit module references.
        $this->loadViewsFrom(__DIR__.'/../resources/views', 'payroll');
        $this->app['view']->addLocation(__DIR__.'/../resources/views');

        $nav = $this->app->make(Nav::class);
        $nav->addSidebar($this->sidebarItems());
        $nav->addTopbar($this->topbarItems());
        $nav->addTopbarChild('Setup', $this->setupPsiItem());
        $nav->addTopbarChild('Reports', $this->reportsWagesItem());
    }

    protected function sidebarItems(): array
    {
        return [
            ['type' => 'link', 'label' => 'Payroll', 'route' => 'payroll.index', 'active' => ['payroll.*'],
                'icon' => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 9V7a2 2 0 00-2-2H5a2 2 0 00-2 2v6a2 2 0 002 2h2m2 4h10a2 2 0 002-2v-6a2 2 0 00-2-2H9a2 2 0 00-2 2v6a2 2 0 002 2zm7-5a2 2 0 11-4 0 2 2 0 014 0z"></path>',
                'add' => 'payroll.runs.create', 'addTitle' => 'New Pay Run',
                'roles' => ['admin', 'accountant'], 'position' => 25],
            // The PSI assessment is where the quarterly director flow
            // starts — the attribution remainder a psi_residual payee
            // draws — so it sits beside Payroll, not only under Setup.
            ['type' => 'link', 'label' => 'PSI Assessment', 'route' => 'psi.index',
                'active' => ['psi.*'],
                'icon' => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2m-6 9l2 2 4-4"></path>',
                'roles' => ['admin', 'accountant'], 'position' => 26],
        ];
    }

    protected function setupPsiItem(): array
    {
        return [
            'type' => 'link', 'label' => 'PSI Assessment', 'route' => 'psi.index',
            'active' => ['psi.*'], 'position' => 67,
        ];
    }

    /**
     * The wage report under the Reports dropdown. It carries the
     * module's own gate — payroll figures stay behind admin/
     * accountant even though the rest of the Reports menu is open
     * to every signed-in user.
     */
    protected function reportsWagesItem(): array
    {
        return [
            'type' => 'link', 'label' => __('payroll.reports.nav'), 'route' => 'reports.payroll',
            'active' => ['reports.payroll'], 'roles' => ['admin', 'accountant'], 'position' => 32,
        ];
    }

    /**
     * The Employees topbar section. The dropdown itself carries no
     * roles — it also hosts staff-visible children other modules slot
     * in via addTopbarChild('Employees', ...) — while the payee master
     * data child keeps the payroll admin/accountant gate its routes
     * enforce (the list is where payees are edited).
     */
    protected function topbarItems(): array
    {
        return [
            ['type' => 'dropdown', 'label' => 'Employees', 'position' => 30,
                'active' => ['payroll.employees.*'], 'children' => [
                    ['type' => 'link', 'label' => 'Payroll employees', 'route' => 'payroll.employees.index',
                        'active' => ['payroll.employees.*'], 'roles' => ['admin', 'accountant']],
                ]],
        ];
    }
}

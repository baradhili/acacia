<?php

namespace Modules\Resumes\Providers;

use App\Support\Nav;
use Illuminate\Support\ServiceProvider;
use Modules\Resumes\Console\Commands\FetchResumeSchemaCommand;

/**
 * The Resumes module's boot: routes, views, migrations, its config
 * (exposed under the top-level 'resumes' key) and its contribution
 * to the shell — the Resumes item in the Employees topbar section,
 * visible to every signed-in user.
 */
class ResumesServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/config.php', 'resumes');

        // mergeConfigFrom is skipped when the config is cached, so the
        // same file must be publishable into config/ for `config:cache`
        // to capture it (deploys run module:publish-config first).
        $this->publishes([__DIR__.'/../config/config.php' => config_path('resumes.php')], 'config');

        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');

        $this->loadRoutesFrom(__DIR__.'/../routes/web.php');

        // Views resolve by their feature-namespaced names
        // ('resumes.index') via the added location; the 'resumes::'
        // namespace exists for explicit module references.
        $this->loadViewsFrom(__DIR__.'/../resources/views', 'resumes');
        $this->app['view']->addLocation(__DIR__.'/../resources/views');

        $this->commands([
            FetchResumeSchemaCommand::class,
        ]);

        $nav = $this->app->make(Nav::class);
        // The Employees section Payroll owns; no-op when Payroll is
        // disabled, since the dropdown then never exists.
        $nav->addTopbarChild('Employees', $this->employeesResumesItem());
    }

    protected function employeesResumesItem(): array
    {
        return [
            // No 'roles' key: resumes are deliberately visible to all
            // authenticated users, unlike the payroll data above them.
            'type' => 'link', 'label' => 'Resumes', 'route' => 'resumes.index', 'active' => ['resumes.*'],
        ];
    }
}

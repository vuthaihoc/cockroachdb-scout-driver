<?php

declare(strict_types=1);

namespace Hocvt\CrdbScout;

use Hocvt\CrdbScout\Commands\CrdbIndexesCommand;
use Hocvt\CrdbScout\Engines\CrdbEngine;
use Illuminate\Support\ServiceProvider;
use Laravel\Scout\Builder;
use Laravel\Scout\EngineManager;
use RuntimeException;

class CrdbScoutServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->mergeConfigFrom(
            __DIR__.'/../config/scout-crdb.php',
            'scout-crdb',
        );
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Publish config.
        $this->publishes([
            __DIR__.'/../config/scout-crdb.php' => config_path('scout-crdb.php'),
        ], 'scout-crdb-config');

        // Register Artisan command.
        if ($this->app->runningInConsole()) {
            $this->commands([CrdbIndexesCommand::class]);
        }

        // Register the CockroachDB engine under the 'crdb' driver name.
        $this->app->make(EngineManager::class)->extend('crdb', function () {
            return new CrdbEngine;
        });

        // Register the searchInFields() macro.
        //
        // This macro is intentionally CRDB-specific: it throws a RuntimeException
        // when called on a model that is not using the CrdbEngine. This makes
        // the coupling explicit and prevents silent no-ops when switching drivers.
        //
        // The field list is stored under a reserved key in Builder->wheres and is
        // consumed (and removed from SQL) by CrdbEngine::addAdditionalConstraints().
        Builder::macro('searchInFields', function (array $fields): static {
            /** @var Builder $this */
            $engine = $this->model->searchableUsing();

            if (! $engine instanceof CrdbEngine) {
                throw new RuntimeException(sprintf(
                    'searchInFields() is only supported by the CockroachDB Scout engine (crdb). '.
                    'The model [%s] is currently using [%s]. '.
                    'Set SCOUT_DRIVER=crdb or override searchableUsing() on the model.',
                    get_class($this->model),
                    get_class($engine),
                ));
            }

            $this->wheres[CrdbEngine::SEARCH_IN_FIELDS_KEY] = $fields;

            return $this;
        });
    }
}

<?php

namespace ApiMedia\LaravelProfanity;

use ApiMedia\LaravelProfanity\Internal\ProfanityReporter;
use ApiMedia\Profanity\Contracts\ExplainsProfanity;
use ApiMedia\Profanity\Contracts\ProfanityContract;
use ApiMedia\Profanity\Profanity;
use Illuminate\Support\ServiceProvider;

final class ProfanityServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/profanity.php', 'profanity');

        $this->app->singleton(ProfanityRegistry::class);
        $this->app->singleton(ProfanityReporter::class);
        $this->app->scoped(Profanity::class, fn ($app) => $app->make(ProfanityFactory::class)->build());
        $this->app->scoped(ProfanityContract::class, function ($app): ProfanityContract {
            $filter = $app->make(Profanity::class);

            if (! $app->make(ProfanityFactory::class)->passesOnMatchError()) {
                return $filter;
            }

            $wrapper = $filter instanceof ExplainsProfanity ? ExplainingPassOnMatchError::class : PassOnMatchError::class;

            return new $wrapper($filter, $app->make(ProfanityReporter::class), ProfanityFilter::ruleModel());
        });
    }

    public function boot(): void
    {
        $this->loadTranslationsFrom(__DIR__.'/../lang', 'profanity');

        if (! $this->app->runningInConsole()) {
            return;
        }

        $this->publishes([
            __DIR__.'/../config/profanity.php' => config_path('profanity.php'),
        ], 'profanity-config');

        $this->publishes([
            __DIR__.'/../lang' => lang_path('vendor/profanity'),
        ], 'profanity-translations');

        $migration = 'create_laravel_profanity_rules_table.php';
        $existing = glob(database_path('migrations/*_'.$migration));
        $this->publishes([
            __DIR__.'/../database/migrations/'.$migration => $existing[0] ?? database_path('migrations/'.date('Y_m_d_His').'_'.$migration),
        ], 'profanity-migrations');
    }
}

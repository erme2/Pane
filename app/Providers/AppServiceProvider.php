<?php

namespace App\Providers;

use App\Models\Maps\MapSource;
use App\Models\Maps\MapTable;
use App\Services\AppMaps;
use App\Support\Maps\TablePrefixes;
use App\Support\ProductionConfigGuard;
use App\Support\SessionCookieConfig;
use Illuminate\Support\ServiceProvider;
use RuntimeException;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        if ($this->app['config']->get('app.env') === 'production') {
            $problems = ProductionConfigGuard::problems($this->app['config']);

            if ($problems !== []) {
                throw new RuntimeException('Unsafe production configuration: '.implode(' ', $problems));
            }
        }

        if (
            ! SessionCookieConfig::allowsInsecureSessionCookies($this->app['config']->get('app.env'))
            && $this->app['config']->get('session.secure') !== true
        ) {
            throw new RuntimeException('Unsafe non-local configuration: SESSION_SECURE_COOKIE must be true unless APP_ENV is local or testing.');
        }

        TablePrefixes::assertNoOverlap(
            (string) $this->app['config']->get('database.table_prefix', ''),
            (string) $this->app['config']->get('database.app_table_prefix', ''),
        );
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->app->scoped(AppMaps::class);

        $forget = fn () => $this->app->make(AppMaps::class)->forget();
        foreach ([MapTable::class, MapSource::class] as $model) {
            $model::saved($forget);
            $model::deleted($forget);
        }
    }
}

<?php

namespace Artaskynet\Files;

use Artaskynet\Files\Console\CacheArtaFilesSettings;
use Artaskynet\Files\Console\ClearArtaFilesSettings;
use Artaskynet\Files\Console\PruneArtaFiles;
use Artaskynet\Files\Console\SyncArtaFileGroups;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class ArtaFilesServiceProvider extends ServiceProvider
{
	public function register(): void
	{
		$this->mergeConfigFrom(__DIR__.'/../config/artafiles.php', 'artafiles');

		$this->app->singleton(ArtaFilesClient::class);
		$this->app->singleton(ArtaFiles::class);
		// Scoped: Octane и воркер очереди создают его заново на запрос и задачу, и настройки читаются из кеша свежими.
		$this->app->scoped(ArtaFilesSettings::class);
	}

	public function boot(): void
	{
		$this->loadMigrationsFrom(__DIR__.'/../database/migrations');

		if ($this->app->runningInConsole()) {
			$this->commands([
				PruneArtaFiles::class,
				SyncArtaFileGroups::class,
				CacheArtaFilesSettings::class,
				ClearArtaFilesSettings::class,
			]);

			// php artisan optimize получает настройки Files заново, optimize:clear убирает их из кеша.
			$this->optimizes(optimize: 'artafiles:settings', clear: 'artafiles:settings-clear', key: 'artafiles-settings');

			// php artisan vendor:publish --tag=artafiles-config
			$this->publishes([
				__DIR__.'/../config/artafiles.php' => config_path('artafiles.php'),
			], ['artafiles', 'artafiles-config']);

			// php artisan vendor:publish --tag=artafiles-migrations
			$this->publishes([
				__DIR__.'/../database/migrations' => database_path('migrations'),
			], ['artafiles', 'artafiles-migrations']);
		}

		if (config('artafiles.prune.enabled', true)) {
			$this->callAfterResolving(Schedule::class, function (Schedule $schedule) {
				// onOneServer: при нескольких серверах с планировщиком очистка идёт на одном
				// (нужен общий кеш с атомарными блокировками: redis, database, memcached).
				$schedule->command('artafiles:prune')->hourly()->withoutOverlapping()->onOneServer();
			});
		}

		if (config('artafiles.settings.schedule', true)) {
			$this->callAfterResolving(Schedule::class, function (Schedule $schedule) {
				// --keep: если Files недоступен, остаются прежние настройки.
				$schedule->command('artafiles:settings --keep')->hourly()->withoutOverlapping()->onOneServer();
			});
		}

		if (config('artafiles.groups.sync', false)) {
			$this->callAfterResolving(Schedule::class, function (Schedule $schedule) {
				$schedule->command('artafiles:sync-groups')->dailyAt('04:00')->withoutOverlapping()->onOneServer();
			});
		}

		if (config('artafiles.routes.enabled', true)) {
			// Лимитер приложения с тем же именем, объявленный в его провайдере, имеет приоритет.
			$this->app->booted(function () {
				if (RateLimiter::limiter('artafiles') === null) {
					RateLimiter::for('artafiles', fn (Request $request) => Limit::perMinute((int) config('artafiles.routes.per_minute', 60))
						->by($request->user()?->getAuthIdentifier() ?: $request->ip()));
				}
			});

			$this->loadRoutesFrom(__DIR__.'/../routes/artafiles.php');
		}
	}
}

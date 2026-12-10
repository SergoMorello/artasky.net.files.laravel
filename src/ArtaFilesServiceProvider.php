<?php

namespace Artaskynet\Files;

use Artaskynet\Files\Console\PruneArtaFiles;
use Artaskynet\Files\Http\ArtaFileController;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

class ArtaFilesServiceProvider extends ServiceProvider
{
	public function register(): void
	{
		$this->mergeConfigFrom(__DIR__.'/../config/artafiles.php', 'artafiles');

		$this->app->singleton(ArtaFilesClient::class);
		$this->app->singleton(ArtaFiles::class);
	}

	public function boot(): void
	{
		$this->loadMigrationsFrom(__DIR__.'/../database/migrations');

		if ($this->app->runningInConsole()) {
			$this->commands([PruneArtaFiles::class]);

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
				$schedule->command('artafiles:prune')->hourly()->withoutOverlapping();
			});
		}

		if (config('artafiles.routes.enabled', true)) {
			Route::middleware(config('artafiles.routes.middleware', ['api', 'auth:sanctum']))
				->prefix(config('artafiles.routes.prefix', 'api/v1/artafiles'))
				->name('artafiles.')
				->group(function () {
					Route::post('/upload', [ArtaFileController::class, 'upload'])->name('upload');
					Route::delete('/{id}', [ArtaFileController::class, 'destroy'])->whereUuid('id')->name('destroy');
					Route::get('/{type}/{id}', [ArtaFileController::class, 'index'])->name('index');
				});
		}
	}
}

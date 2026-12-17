<?php

namespace Artaskynet\Files\Console;

use Artaskynet\Files\ArtaFilesSettings;
use Illuminate\Console\Command;

/**
 * Убирает настройки Files из кеша сайта (`php artisan optimize:clear`): адреса строятся из ARTAFILES_URL,
 * пока artafiles:settings не получит их снова.
 */
class ClearArtaFilesSettings extends Command
{
	protected $signature = 'artafiles:settings-clear';

	protected $description = 'Убрать настройки ARTA SKYnet Files из кеша';

	public function handle(ArtaFilesSettings $settings): int
	{
		$settings->forget();
		$this->components->info('Настройки Files убраны из кеша.');

		return self::SUCCESS;
	}
}

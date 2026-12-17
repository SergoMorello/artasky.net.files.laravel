<?php

namespace Artaskynet\Files\Console;

use Artaskynet\Files\ArtaFilesSettings;
use Artaskynet\Files\Exceptions\ArtaFilesException;
use Illuminate\Console\Command;
use Illuminate\Http\Client\ConnectionException;

/**
 * Сбрасывает настройки Files в кеше сайта и запрашивает их заново по сервисному ключу. Запускается
 * `php artisan optimize` и по расписанию (с --keep).
 */
class CacheArtaFilesSettings extends Command
{
	protected $signature = 'artafiles:settings {--keep : При ошибке оставить прежние настройки в кеше}';

	protected $description = 'Получить настройки ARTA SKYnet Files заново';

	public function handle(ArtaFilesSettings $settings): int
	{
		try {
			$fresh = $settings->refresh();
		} catch (ArtaFilesException|ConnectionException $e) {
			if (! $this->option('keep')) {
				// Без настроек адреса строятся из ARTAFILES_URL: Files отдаёт файлы и по ним.
				$settings->forget();
			}
			$this->components->error('Настройки Files не получены: '.$this->reason($e));

			return self::FAILURE;
		}

		$this->components->info('Настройки Files получены.');
		$this->components->twoColumnDetail('Файлы', (string) data_get($fresh, 'urls.file', '—'));
		$this->components->twoColumnDetail('Владелец ключа', trim(data_get($fresh, 'owner.type', '—').' '.data_get($fresh, 'owner.plan.name', '')));

		return self::SUCCESS;
	}

	private function reason(ArtaFilesException|ConnectionException $e): string
	{
		return match ($e->getMessage()) {
			'service_key_route_forbidden' => 'ключу не выдан маршрут «Настройки Files» (GET /api/v1/config)',
			'service_key_missing' => 'не задан ARTAFILES_SERVICE_KEY',
			default => $e->getMessage(),
		};
	}
}

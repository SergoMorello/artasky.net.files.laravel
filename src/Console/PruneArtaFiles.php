<?php

namespace Artaskynet\Files\Console;

use Artaskynet\Files\ArtaFiles;
use Illuminate\Console\Command;
use Throwable;

/**
 * Удаляет загрузки, которые так и не привязали к модели (форму не сохранили, файл заменили до сохранения).
 */
class PruneArtaFiles extends Command
{
	protected $signature = 'artafiles:prune {--hours= : Возраст непривязанной загрузки в часах}';

	protected $description = 'Удалить непривязанные загрузки ARTA SKYnet Files';

	public function handle(): int
	{
		$hours = (int) ($this->option('hours') ?? config('artafiles.prune.after_hours', 24));
		$model = ArtaFiles::model();
		$deleted = 0;
		$failed = 0;

		$model::query()
			->unattached()
			->where('created_at', '<', now()->subHours($hours))
			->chunkById(100, function ($files) use (&$deleted, &$failed) {
				foreach ($files as $file) {
					try {
						$file->delete();
						$deleted++;
					} catch (Throwable $e) {
						$failed++;
						report($e);
					}
				}
			});

		$this->info("Deleted: {$deleted}, Failed: {$failed}");

		return self::SUCCESS;
	}
}

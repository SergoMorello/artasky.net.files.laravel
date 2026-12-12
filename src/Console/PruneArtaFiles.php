<?php

namespace Artaskynet\Files\Console;

use Artaskynet\Files\ArtaFiles;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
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
		$cutoff = now()->subHours($hours);
		$deleted = 0;
		$failed = 0;

		$model::query()
			->unattached()
			->where('created_at', '<', $cutoff)
			->chunkById(100, function ($files) use ($cutoff, &$deleted, &$failed) {
				foreach ($files as $file) {
					try {
						$removed = DB::transaction(fn () => $file->newQuery()
							->whereKey($file->getKey())
							->unattached()
							->where('created_at', '<', $cutoff)
							->lockForUpdate()
							->first()?->delete());
						$deleted += (int) $removed;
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

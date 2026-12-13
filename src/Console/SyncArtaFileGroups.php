<?php

namespace Artaskynet\Files\Console;

use Artaskynet\Files\ArtaFiles;
use Artaskynet\Files\Models\ArtaFileGroup;
use Illuminate\Console\Command;
use Throwable;

/**
 * Сверяет папки групп в Files с записями arta_files: файлы, о которых сайт не знает (запись удалена
 * в обход событий, удаление в Files не прошло), Files удаляет.
 */
class SyncArtaFileGroups extends Command
{
	protected $signature = 'artafiles:sync-groups
		{group?* : Группы для сверки, по умолчанию все}
		{--minutes=60 : Не трогать файлы, загруженные за последние столько минут}';

	protected $description = 'Удалить из папок групп в ARTA SKYnet Files файлы, которых нет на сайте';

	public function handle(ArtaFiles $files): int
	{
		$before = now()->subMinutes(max(0, (int) $this->option('minutes')));
		$failed = 0;

		ArtaFileGroup::query()
			->when($this->argument('group'), fn ($query, array $groups) => $query->whereIn('key', $groups))
			->orderBy('id')
			->each(function (ArtaFileGroup $group) use ($files, $before, &$failed) {
				try {
					$deleted = $files->syncGroup($group->key, $before);
					$this->info("{$group->key}: удалено ".count($deleted));
				} catch (Throwable $e) {
					$failed++;
					report($e);
					$this->error("{$group->key}: {$e->getMessage()}");
				}
			});

		return $failed ? self::FAILURE : self::SUCCESS;
	}
}

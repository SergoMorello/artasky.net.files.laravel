<?php

namespace Artaskynet\Files;

use Artaskynet\Files\Models\ArtaFile;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\Relations\MorphOne;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Файлы ARTA SKYnet Files у модели. Файлы делятся на коллекции — int-константы модели
 * (ArtaFile::DEFAULT_COLLECTION = 0, self::FILE_GALLERY, …).
 *
 * При включённом Relation::enforceMorphMap() модель с трейтом должна быть в morph map.
 */
trait HasArtaFiles
{
	public static function bootHasArtaFiles(): void
	{
		static::deleted(function (self $model) {
			// Мягко удалённая модель ещё может быть восстановлена: файлы остаются до forceDelete.
			if (method_exists($model, 'isForceDeleting') && ! $model->isForceDeleting()) {
				return;
			}

			$model->artaFiles()->get()->each->delete();
		});
	}

	public function artaFiles(): MorphMany
	{
		$model = ArtaFiles::model();

		// Тот же порядок, что у artaFileOne(): первый файл коллекции везде один и тот же.
		// Не по created_at: MIN() в ofMany() пропускает строки с NULL.
		return $this->morphMany($model, 'fileable')
			->orderBy('sort')
			->orderBy((new $model)->getKeyName());
	}

	/**
	 * Файлы одной коллекции: $post->artaFilesIn(Post::FILE_GALLERY)->get().
	 */
	public function artaFilesIn(int $collection): MorphMany
	{
		return $this->artaFiles()->where('collection', $collection);
	}

	/**
	 * Первый файл коллекции как отношение, для eager loading. Для своей коллекции объявите
	 * отношение в модели: public function avatar(): MorphOne { return $this->artaFileOne(self::FILE_AVATAR); }
	 */
	public function artaFileOne(int $collection = ArtaFile::DEFAULT_COLLECTION): MorphOne
	{
		$model = ArtaFiles::model();

		// В PostgreSQL нет MIN() для uuid, а ofMany() всегда агрегирует ключ: там берём первый файл
		// из упорядоченного запроса. Подгрузка через with() тогда читает всю коллекцию.
		if ($this->getConnection()->getDriverName() === 'pgsql') {
			return $this->artaFilesIn($collection)->one();
		}

		return $this->morphOne($model, 'fileable')->ofMany(
			['sort' => 'min', (new $model)->getKeyName() => 'min'],
			fn ($query) => $query->where('collection', $collection),
			'arta_file_'.$collection,
		);
	}

	/**
	 * Первый файл коллекции (аватар, обложка) или null.
	 */
	public function artaFile(int $collection = ArtaFile::DEFAULT_COLLECTION): ?ArtaFile
	{
		return $this->artaFilesIn($collection)->first();
	}

	/**
	 * Загружает файл в Files и сразу привязывает его к модели.
	 *
	 * @param  UploadedFile|string  $file  загруженный файл или путь на диске
	 */
	public function addArtaFile(UploadedFile|string $file, int $collection = ArtaFile::DEFAULT_COLLECTION, array $options = []): ArtaFile
	{
		// Загрузка идёт вне транзакции, привязка — под блокировкой модели, как в attachArtaFiles():
		// так параллельные загрузки в одну коллекцию не получают одинаковый sort.
		$record = app(ArtaFiles::class)->upload($file, [
			...array_diff_key($options, array_flip(['fileable', 'sort'])),
			'collection' => $collection,
		]);

		try {
			return DB::transaction(function () use ($record, $collection) {
				$this->lockForArtaFiles();

				$record->sort = $this->nextArtaFileSort($collection);
				$record->fileable()->associate($this);
				$record->save();

				return $record;
			});
		} catch (Throwable $e) {
			// Запись удаляется вместе с файлом в Files.
			rescue(fn () => $record->delete(), report: false);

			throw $e;
		}
	}

	/**
	 * Привязывает ранее загруженные через маршрут пакета файлы (id записей arta_files).
	 * Берутся только непривязанные файлы, загруженные $uploadedBy (по умолчанию — текущим пользователем),
	 * поэтому id можно брать прямо из запроса.
	 *
	 * @param  iterable<string|ArtaFile>  $files
	 * @return Collection<int, ArtaFile> привязанные файлы
	 */
	public function attachArtaFiles(iterable $files, int $collection = ArtaFile::DEFAULT_COLLECTION, int|string|null $uploadedBy = null): Collection
	{
		$ids = $this->artaFileIds($files);
		$model = ArtaFiles::model();

		if ($ids->isEmpty()) {
			return (new $model)->newCollection();
		}

		return DB::transaction(function () use ($ids, $collection, $uploadedBy, $model) {
			$this->lockForArtaFiles();

			$found = $model::query()
				->whereKey($ids->all())
				->unattached()
				->uploadedBy($uploadedBy ?? Auth::id())
				->orderBy((new $model)->getKeyName())
				->lockForUpdate()
				->get()
				->sortBy(fn (ArtaFile $file) => $ids->search($file->getKey()))
				->values();

			$sort = $this->nextArtaFileSort($collection);

			foreach ($found as $file) {
				$file->collection = $collection;
				$file->sort = $sort++;
				$file->fileable()->associate($this);
				$file->save();
			}

			return $found;
		});
	}

	public function attachArtaFile(string|ArtaFile $file, int $collection = ArtaFile::DEFAULT_COLLECTION, int|string|null $uploadedBy = null): ?ArtaFile
	{
		return $this->attachArtaFiles([$file], $collection, $uploadedBy)->first();
	}

	/**
	 * Оставляет в коллекции ровно переданные файлы в переданном порядке: новые привязывает,
	 * отсутствующие в списке удаляет (и в Files).
	 *
	 * @param  iterable<string|ArtaFile>  $files
	 */
	public function syncArtaFiles(iterable $files, int $collection = ArtaFile::DEFAULT_COLLECTION, int|string|null $uploadedBy = null): Collection
	{
		$ids = $this->artaFileIds($files);

		return DB::transaction(function () use ($ids, $collection, $uploadedBy) {
			$this->lockForArtaFiles();

			$current = $this->artaFilesIn($collection)->get()->keyBy(fn (ArtaFile $file) => $file->getKey());

			$current->except($ids->all())->each->delete();

			$this->attachArtaFiles($ids->diff($current->keys()), $collection, $uploadedBy);

			$all = $this->artaFilesIn($collection)->get()->keyBy(fn (ArtaFile $file) => $file->getKey());

			foreach ($ids as $position => $id) {
				if ($file = $all->get($id)) {
					$file->sort = $position;
					$file->save();
				}
			}

			return $this->artaFilesIn($collection)->get();
		});
	}

	/**
	 * Заменяет единственный файл коллекции (аватар, обложка). Принимает загруженный файл
	 * или id ранее загруженной записи arta_files (не путь на диске: строка всегда считается id,
	 * поэтому значение из запроса безопасно); null очищает коллекцию. Если id не найден
	 * среди своих непривязанных файлов, коллекция не меняется и возвращается null.
	 * $options — опции загрузки для UploadedFile (`group`, `name`, `access`, …), как у addArtaFile().
	 */
	public function setArtaFile(UploadedFile|string|ArtaFile|null $file, int $collection = ArtaFile::DEFAULT_COLLECTION, int|string|null $uploadedBy = null, array $options = []): ?ArtaFile
	{
		// Загрузка в Files — до транзакции: HTTP-запрос не держит блокировки.
		if ($file instanceof UploadedFile) {
			$file = $this->addArtaFile($file, $collection, $options);
		}

		return DB::transaction(function () use ($file, $collection, $uploadedBy) {
			$this->lockForArtaFiles();

			$new = $file === null
				? null
				// Тот же файл, что уже стоит в коллекции (форму сохранили без изменений), остаётся.
				: $this->artaFilesIn($collection)->whereKey($file instanceof ArtaFile ? $file->getKey() : $file)->first()
					?? $this->attachArtaFile($file, $collection, $uploadedBy);

			if ($file !== null && $new === null) {
				return null;
			}

			$this->artaFilesIn($collection)
				->when($new, fn ($query) => $query->whereKeyNot($new->getKey()))
				->get()
				->each->delete();

			return $new;
		});
	}

	/**
	 * Удаляет файл модели (и в Files). Чужой файл не трогает.
	 */
	public function detachArtaFile(string|ArtaFile $file): bool
	{
		$id = $file instanceof ArtaFile ? $file->getKey() : $file;
		$found = $this->artaFiles()->whereKey($id)->first();

		return $found ? (bool) $found->delete() : false;
	}

	public function clearArtaFiles(?int $collection = null): void
	{
		($collection === null ? $this->artaFiles() : $this->artaFilesIn($collection))->get()->each->delete();
	}

	/**
	 * Блокирует строку модели до конца транзакции: привязки к одной модели идут по очереди,
	 * и nextArtaFileSort() не выдаёт двум файлам одинаковый sort.
	 */
	protected function lockForArtaFiles(): void
	{
		$this->newQueryWithoutScopes()->whereKey($this->getKey())->lockForUpdate()->first([$this->getKeyName()]);
	}

	/**
	 * @param  iterable<string|ArtaFile>  $files
	 * @return \Illuminate\Support\Collection<int, string>
	 */
	protected function artaFileIds(iterable $files): \Illuminate\Support\Collection
	{
		return collect($files)
			->map(fn ($file) => $file instanceof ArtaFile ? $file->getKey() : $file)
			->filter(fn ($id) => is_string($id) && $id !== '')
			->unique()
			->values();
	}

	protected function nextArtaFileSort(int $collection): int
	{
		$max = $this->artaFilesIn($collection)->reorder()->max('sort');

		return $max === null ? 0 : (int) $max + 1;
	}
}

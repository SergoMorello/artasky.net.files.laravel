<?php

namespace Artaskynet\Files;

use Artaskynet\Files\Models\ArtaFile;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\Relations\MorphOne;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Файлы ARTA SKYnet Files у модели. Файлы делятся на коллекции ('default', 'avatar', 'documents', …).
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
		return $this->morphMany(ArtaFiles::model(), 'fileable')->orderBy('sort')->orderBy('created_at');
	}

	/**
	 * Файлы одной коллекции: $post->artaFilesIn('gallery')->get().
	 */
	public function artaFilesIn(string $collection): MorphMany
	{
		return $this->artaFiles()->where('collection', $collection);
	}

	/**
	 * Первый файл коллекции как отношение, для eager loading. Для своей коллекции объявите
	 * отношение в модели: public function avatar(): MorphOne { return $this->artaFileOne('avatar'); }
	 */
	public function artaFileOne(string $collection = 'default'): MorphOne
	{
		return $this->morphOne(ArtaFiles::model(), 'fileable')
			->ofMany(['sort' => 'min', 'id' => 'min'], fn ($query) => $query->where('collection', $collection), 'arta_file_'.$collection);
	}

	/**
	 * Первый файл коллекции (аватар, обложка) или null.
	 */
	public function artaFile(string $collection = 'default'): ?ArtaFile
	{
		return $this->artaFilesIn($collection)->first();
	}

	/**
	 * Загружает файл в Files и сразу привязывает его к модели.
	 *
	 * @param  UploadedFile|string  $file  загруженный файл или путь на диске
	 */
	public function addArtaFile(UploadedFile|string $file, string $collection = 'default', array $options = []): ArtaFile
	{
		return app(ArtaFiles::class)->upload($file, [
			...$options,
			'collection' => $collection,
			'fileable' => $this,
			'sort' => $this->nextArtaFileSort($collection),
		]);
	}

	/**
	 * Привязывает ранее загруженные через маршрут пакета файлы (id записей arta_files).
	 * Берутся только непривязанные файлы, загруженные $uploadedBy (по умолчанию — текущим пользователем),
	 * поэтому id можно брать прямо из запроса.
	 *
	 * @param  iterable<string|ArtaFile>  $files
	 * @return Collection<int, ArtaFile> привязанные файлы
	 */
	public function attachArtaFiles(iterable $files, string $collection = 'default', int|string|null $uploadedBy = null): Collection
	{
		$ids = collect($files)
			->map(fn ($file) => $file instanceof ArtaFile ? $file->getKey() : $file)
			->filter(fn ($id) => is_string($id) && $id !== '')
			->unique()
			->values();

		$model = ArtaFiles::model();

		if ($ids->isEmpty()) {
			return (new $model)->newCollection();
		}

		$found = $model::query()
			->whereKey($ids->all())
			->unattached()
			->uploadedBy($uploadedBy ?? Auth::id())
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
	}

	public function attachArtaFile(string|ArtaFile $file, string $collection = 'default', int|string|null $uploadedBy = null): ?ArtaFile
	{
		return $this->attachArtaFiles([$file], $collection, $uploadedBy)->first();
	}

	/**
	 * Оставляет в коллекции ровно переданные файлы в переданном порядке: новые привязывает,
	 * отсутствующие в списке удаляет (и в Files).
	 *
	 * @param  iterable<string|ArtaFile>  $files
	 */
	public function syncArtaFiles(iterable $files, string $collection = 'default', int|string|null $uploadedBy = null): Collection
	{
		$ids = collect($files)
			->map(fn ($file) => $file instanceof ArtaFile ? $file->getKey() : $file)
			->filter(fn ($id) => is_string($id) && $id !== '')
			->unique()
			->values();

		return DB::transaction(function () use ($ids, $collection, $uploadedBy) {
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
	 */
	public function setArtaFile(UploadedFile|string|ArtaFile|null $file, string $collection = 'default', int|string|null $uploadedBy = null): ?ArtaFile
	{
		$new = match (true) {
			$file === null => null,
			$file instanceof UploadedFile => $this->addArtaFile($file, $collection),
			// Тот же файл, что уже стоит в коллекции (форму сохранили без изменений), остаётся.
			default => $this->artaFilesIn($collection)->whereKey($file instanceof ArtaFile ? $file->getKey() : $file)->first()
				?? $this->attachArtaFile($file, $collection, $uploadedBy),
		};

		if ($file !== null && $new === null) {
			return null;
		}

		$this->artaFilesIn($collection)
			->when($new, fn ($query) => $query->whereKeyNot($new->getKey()))
			->get()
			->each->delete();

		return $new;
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

	public function clearArtaFiles(?string $collection = null): void
	{
		($collection === null ? $this->artaFiles() : $this->artaFilesIn($collection))->get()->each->delete();
	}

	protected function nextArtaFileSort(string $collection): int
	{
		$max = $this->artaFilesIn($collection)->reorder()->max('sort');

		return $max === null ? 0 : (int) $max + 1;
	}
}

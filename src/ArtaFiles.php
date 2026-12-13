<?php

namespace Artaskynet\Files;

use Artaskynet\Files\Exceptions\ArtaFilesException;
use Artaskynet\Files\Models\ArtaFile;
use Artaskynet\Files\Models\ArtaFileGroup;
use Closure;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use InvalidArgumentException;
use Symfony\Component\Mime\MimeTypes;
use Throwable;

/**
 * Загрузка файла в ARTA SKYnet Files и сохранение его метаданных в arta_files.
 */
class ArtaFiles
{
	public function __construct(private readonly ArtaFilesClient $client)
	{
	}

	/**
	 * @param  UploadedFile|string  $file  загруженный файл или путь на диске
	 * С группой (`group`) файл одним запросом ложится в папку группы в Files; без группы для файла
	 * создаётся своя ссылка.
	 *
	 * @param  array{name?: string, mime_type?: string|null, access?: int, group?: string|null, collection?: int, sort?: int, user_id?: int|string|null, fileable?: Model|null}  $options
	 */
	public function upload(UploadedFile|string $file, array $options = []): ArtaFile
	{
		$collection = $options['collection'] ?? ArtaFile::DEFAULT_COLLECTION;
		if (! is_int($collection)) {
			throw new InvalidArgumentException('The file collection must be an integer.');
		}

		[$path, $name, $mimeType] = $this->describe($file, $options);
		$access = (int) ($options['access'] ?? config('artafiles.access', 0));
		$group = $options['group'] ?? null;

		if ($group !== null) {
			$group = static::groupKey($group);
			[$remote, $folder] = $this->inGroupFolder($group, $access, fn (string $folderId) => $this->client->upload($path, $name, $mimeType, $folderId));
			$link = ['id' => $folder->link_id];
		} else {
			$remote = $this->client->upload($path, $name, $mimeType);
			// Без ссылки Files удалит файл через 2 часа.
			$link = $this->client->createLink([$remote['id']], $name, $access);
		}

		try {
			return $this->store($remote, $link, $name, $mimeType, $collection, [...$options, 'group' => $group]);
		} catch (Throwable $e) {
			// Запись не сохранилась: не оставляем в Files файл, на который никто не ссылается.
			rescue(fn () => $this->client->deleteFile($remote['id'], keepLink: $group !== null), report: false);

			throw $e;
		}
	}

	/**
	 * Папка группы в Files: создаётся при первой загрузке в группу и запоминается в arta_file_groups.
	 * Под блокировкой кеша, чтобы параллельные первые загрузки не создали две папки.
	 */
	public function groupFolder(string $group, ?int $access = null): ArtaFileGroup
	{
		$group = static::groupKey($group);

		return ArtaFileGroup::query()->where('key', $group)->first()
			?? Cache::lock('artafiles:group:'.$group, 30)->block(30, fn () => ArtaFileGroup::query()->where('key', $group)->first()
				?? ArtaFileGroup::query()->create([
					'key' => $group,
					'link_id' => $this->client->createFolder($group, $access ?? (int) config('artafiles.access', 0))['id']
						?? throw new ArtaFilesException('invalid_folder_response'),
				]));
	}

	/**
	 * Сверяет папку группы с записями сайта: файлы папки, которых нет в arta_files, Files удаляет.
	 * Файлы, загруженные позже $before (по умолчанию час назад), не трогаются: их запись могла ещё
	 * не сохраниться. Возвращает id удалённых файлов.
	 *
	 * @return list<string>
	 */
	public function syncGroup(string $group, ?DateTimeInterface $before = null): array
	{
		$folder = ArtaFileGroup::query()->where('key', static::groupKey($group))->first();
		if (! $folder) {
			return [];
		}

		$model = static::model();
		$ids = $model::query()->where('group', $folder->key)->pluck((new $model)->getKeyName())->all();

		return $this->client->syncFolder($folder->link_id, $ids, $before ?? now()->subHour());
	}

	/**
	 * Переносит файл группы в другую группу: в Files — в её папку, на сайте — меняет group и link_id.
	 * Например, черновик, загруженный до того, как стала известна модель, — в группу модели.
	 * Файл без группы (со своей ссылкой) перенести нельзя: ArtaFilesException('file_not_in_group').
	 */
	public function moveToGroup(ArtaFile $file, string $group): ArtaFile
	{
		$group = static::groupKey($group);
		if ($file->group === $group) {
			return $file;
		}
		if ($file->group === null) {
			throw new ArtaFilesException('file_not_in_group');
		}

		[$moved, $folder] = $this->inGroupFolder($group, (int) ($file->access ?? config('artafiles.access', 0)),
			fn (string $folderId) => $this->client->moveFiles($folderId, [$file->getKey()]));

		if (! in_array($file->getKey(), $moved, true)) {
			throw new ArtaFilesException('file_not_moved');
		}

		$file->forceFill(['group' => $group, 'link_id' => $folder->link_id])->save();

		return $file;
	}

	/**
	 * Вызывает $call с id папки группы. Если папку удалили в Files, она создаётся заново и вызов повторяется.
	 *
	 * @template T
	 * @param  Closure(string): T  $call
	 * @return array{0: T, 1: ArtaFileGroup} результат и папка, с которой он получен
	 */
	private function inGroupFolder(string $group, int $access, Closure $call): array
	{
		$folder = $this->groupFolder($group, $access);

		try {
			return [$call($folder->link_id), $folder];
		} catch (ArtaFilesException $e) {
			if ($e->status() !== 404 || $e->getMessage() !== 'file_link_not_found') {
				throw $e;
			}
		}

		$folder->delete();
		$folder = $this->groupFolder($group, $access);

		return [$call($folder->link_id), $folder];
	}

	public static function groupKey(string $group): string
	{
		$group = trim($group);

		if ($group === '' || mb_strlen($group) > 255) {
			throw new InvalidArgumentException('The file group must be a non-empty string of at most 255 characters.');
		}

		return $group;
	}

	private function store(array $remote, array $link, string $name, ?string $mimeType, int $collection, array $options): ArtaFile
	{
		$model = static::model();
		$name = $remote['name'] ?? $name;
		$mimeType = $remote['mime_type'] ?? $mimeType;

		/** @var ArtaFile $record */
		$record = new $model([
			'id' => $remote['id'],
			'extension' => static::extension($name, $mimeType),
			'name' => $name,
			'mime_type' => $mimeType,
			'size' => $remote['size'] ?? null,
			'thumbhash' => $remote['thumbhash'] ?? null,
			'downloads_count' => $remote['downloads_count'] ?? 0,
			'is_downloadable' => $remote['is_downloadable'] ?? true,
			'access' => $remote['access'] ?? 0,
			'link_id' => $link['id'] ?? null,
			'link_route' => $link['link_route'] ?? null,
			'collection' => $collection,
			'sort' => (int) ($options['sort'] ?? 0),
			'user_id' => array_key_exists('user_id', $options) ? $options['user_id'] : Auth::id(),
		]);

		// Без группы колонка не пишется: сайт, обновивший пакет без миграции, загружает как раньше.
		if (($options['group'] ?? null) !== null) {
			$record->group = $options['group'];
		}

		if (($options['fileable'] ?? null) instanceof Model) {
			$record->fileable()->associate($options['fileable']);
		}

		$record->save();

		return $record;
	}

	/**
	 * @return class-string<ArtaFile>
	 */
	public static function model(): string
	{
		return config('artafiles.model', ArtaFile::class);
	}

	/**
	 * Расширение из имени файла, а если его нет — по MIME-типу. Без точки, в нижнем регистре.
	 */
	public static function extension(?string $name, ?string $mimeType = null): ?string
	{
		$extension = strtolower(pathinfo((string) $name, PATHINFO_EXTENSION));

		if ($extension === '' && $mimeType) {
			$extension = MimeTypes::getDefault()->getExtensions($mimeType)[0] ?? '';
		}

		return preg_match('/^[a-z0-9]{1,16}$/', $extension) ? $extension : null;
	}

	private function describe(UploadedFile|string $file, array $options): array
	{
		if ($file instanceof UploadedFile) {
			if (! $file->isValid()) {
				throw new ArtaFilesException('file_upload_failed');
			}

			return [
				$file->getRealPath(),
				$options['name'] ?? $file->getClientOriginalName(),
				$options['mime_type'] ?? $file->getMimeType(),
			];
		}

		return [
			$file,
			$options['name'] ?? basename($file),
			$options['mime_type'] ?? (is_file($file) ? (mime_content_type($file) ?: null) : null),
		];
	}
}

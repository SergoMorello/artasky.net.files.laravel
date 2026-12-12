<?php

namespace Artaskynet\Files;

use Artaskynet\Files\Exceptions\ArtaFilesException;
use Artaskynet\Files\Models\ArtaFile;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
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
	 * @param  array{name?: string, mime_type?: string|null, access?: int, collection?: int, sort?: int, user_id?: int|string|null, fileable?: Model|null}  $options
	 */
	public function upload(UploadedFile|string $file, array $options = []): ArtaFile
	{
		$collection = $options['collection'] ?? ArtaFile::DEFAULT_COLLECTION;
		if (! is_int($collection)) {
			throw new InvalidArgumentException('The file collection must be an integer.');
		}

		[$path, $name, $mimeType] = $this->describe($file, $options);

		$remote = $this->client->upload($path, $name, $mimeType);
		// Без ссылки Files удалит файл через сутки и не отдаст его по id.
		$link = $this->client->createLink([$remote['id']], $name, (int) ($options['access'] ?? config('artafiles.access', 0)));

		try {
			return $this->store($remote, $link, $name, $mimeType, $collection, $options);
		} catch (Throwable $e) {
			// Запись не сохранилась: не оставляем в Files файл, на который никто не ссылается.
			rescue(fn () => $this->client->deleteFile($remote['id']), report: false);

			throw $e;
		}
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

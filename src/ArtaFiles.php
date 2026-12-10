<?php

namespace Artaskynet\Files;

use Artaskynet\Files\Exceptions\ArtaFilesException;
use Artaskynet\Files\Models\ArtaFile;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\Mime\MimeTypes;
use Throwable;

/**
 * Загрузка файла в ARTA SKYnet Files и запись о нём (id и расширение) в arta_files.
 */
class ArtaFiles
{
	public function __construct(private readonly ArtaFilesClient $client)
	{
	}

	/**
	 * @param  UploadedFile|string  $file  загруженный файл или путь на диске
	 * @param  array{name?: string, mime_type?: string|null, access?: int, collection?: string, sort?: int, user_id?: int|string|null, fileable?: Model|null}  $options
	 */
	public function upload(UploadedFile|string $file, array $options = []): ArtaFile
	{
		[$path, $name, $mimeType] = $this->describe($file, $options);

		$remote = $this->client->upload($path, $name, $mimeType);
		// Без ссылки Files удалит файл через сутки и не отдаст его по id.
		$this->client->createLink([$remote['id']], $name, (int) ($options['access'] ?? config('artafiles.access', 0)));

		try {
			return $this->store($remote, $name, $mimeType, $options);
		} catch (Throwable $e) {
			// Запись не сохранилась: не оставляем в Files файл, на который никто не ссылается.
			rescue(fn () => $this->client->deleteFile($remote['id']), report: false);

			throw $e;
		}
	}

	private function store(array $remote, string $name, ?string $mimeType, array $options): ArtaFile
	{
		$model = static::model();

		/** @var ArtaFile $record */
		$record = new $model([
			'id' => $remote['id'],
			'extension' => static::extension($remote['name'] ?? $name, $remote['mime_type'] ?? $mimeType),
			'collection' => $options['collection'] ?? 'default',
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

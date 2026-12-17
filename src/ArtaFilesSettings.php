<?php

namespace Artaskynet\Files;

use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Cache;

/**
 * Настройки ARTA SKYnet Files (GET /api/v1/config): адреса файлов, лимиты загрузки, размеры превью и настройки
 * владельца ключа (тариф, оригиналы, водяной знак). Хранятся в кеше сайта; Files опрашивают только команды
 * (artafiles:settings — при `php artisan optimize` и по расписанию), не страницы. Пока настроек в кеше нет,
 * адреса строятся из config('artafiles.url'), как раньше: Files отдаёт файлы и по этим путям.
 */
class ArtaFilesSettings
{
	public const CACHE_KEY = 'artafiles:settings';

	/** Запись из кеша, прочитанная один раз: сервис scoped, Octane и воркер очереди создают его заново на запрос и задачу. */
	private ?array $cached = null;

	private bool $read = false;

	public function __construct(private readonly ArtaFilesClient $client) {}

	/**
	 * Настройка по ключу с точками (`urls.file`, `owner.plan.storage_limit`); без ключа — все.
	 * null, пока настройки не получены.
	 */
	public function get(?string $key = null, mixed $default = null): mixed
	{
		return data_get($this->cached()['settings'] ?? null, $key, $default);
	}

	/** Настройки получены из Files и лежат в кеше. */
	public function loaded(): bool
	{
		return $this->cached() !== null;
	}

	/** Когда настройки получены из Files (unix time); null, пока их нет. */
	public function fetchedAt(): ?int
	{
		return $this->cached()['fetched_at'] ?? null;
	}

	/**
	 * Запрашивает настройки в Files и кладёт в кеш. При ошибке кеш не меняется, исключение уходит выше.
	 *
	 * @throws \Artaskynet\Files\Exceptions\ArtaFilesException
	 * @throws \Illuminate\Http\Client\ConnectionException
	 */
	public function refresh(): array
	{
		$settings = $this->client->fetchSettings();
		$this->cached = ['settings' => $settings, 'fetched_at' => time()];
		$this->read = true;
		$this->store()->forever(self::CACHE_KEY, $this->cached);

		return $settings;
	}

	public function forget(): void
	{
		$this->store()->forget(self::CACHE_KEY);
		$this->cached = null;
		$this->read = true;
	}

	/** Адрес просмотра файла; с $size — превью картинки этого размера. */
	public function fileUrl(string $id, ?string $extension = null, ?int $size = null): string
	{
		if ($size !== null) {
			$template = $this->get('urls.preview') ?? $this->base().'/content/{id}?size={size}';

			return $this->fill($template, $id, $extension, $size);
		}

		return $this->fill($this->get('urls.file') ?? $this->base().'/content/{id}', $id, $extension);
	}

	/**
	 * Адрес, который пакет отдаёт как `url` файла: скачивание, а с ARTAFILES_DOWNLOAD_PATH=content — просмотр.
	 * Другой путь строится из ARTAFILES_URL, как раньше.
	 */
	public function downloadUrl(string $id, ?string $extension = null): string
	{
		$path = trim((string) config('artafiles.download_path', 'download'), '/');

		$template = match ($path) {
			'download' => $this->get('urls.download'),
			'content' => $this->get('urls.file'),
			default => null,
		} ?? $this->base().'/'.$path.'/{id}';

		return $this->fill($template, $id, $extension);
	}

	/** Файлы до этого размера уходят одним запросом: меньшее из ARTAFILES_MULTIPART_LIMIT и лимита Files. */
	public function multipartLimit(): int
	{
		return $this->atMostFiles((int) config('artafiles.multipart_limit'));
	}

	/** Размер чанка: ARTAFILES_CHUNK_SIZE, но не больше, чем Files принимает одним запросом. */
	public function chunkSize(): int
	{
		return max(1, $this->atMostFiles((int) config('artafiles.chunk_size')));
	}

	private function atMostFiles(int $local): int
	{
		$remote = (int) $this->get('upload.max_multipart_size', 0);

		return $remote > 0 ? min($local, $remote) : $local;
	}

	private function fill(string $template, string $id, ?string $extension, ?int $size = null): string
	{
		return strtr($template, [
			'{id}' => rawurlencode($id).($extension ? '.'.rawurlencode($extension) : ''),
			'{size}' => (string) $size,
		]);
	}

	private function base(): string
	{
		return rtrim((string) config('artafiles.url'), '/');
	}

	/**
	 * Запись из кеша: адреса строятся для каждого файла списка, кеш читается один раз.
	 *
	 * @return array{settings: array, fetched_at: int}|null
	 */
	private function cached(): ?array
	{
		if (! $this->read) {
			$cached = $this->store()->get(self::CACHE_KEY);
			$this->cached = is_array($cached) && is_array($cached['settings'] ?? null) ? $cached : null;
			$this->read = true;
		}

		return $this->cached;
	}

	private function store(): Repository
	{
		return Cache::store(config('artafiles.settings.store'));
	}
}

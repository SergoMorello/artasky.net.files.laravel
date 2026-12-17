<?php

namespace Artaskynet\Files;

use Artaskynet\Files\Exceptions\ArtaFilesException;
use Closure;
use DateTimeInterface;
use GuzzleHttp\Exception\ConnectException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

/**
 * Запросы сервера сайта к API ARTA SKYnet Files с сервисным ключом.
 */
class ArtaFilesClient
{
	/**
	 * Ошибки cURL, при которых запрос до сервера не дошёл: не разрешилось имя, не удалось соединиться,
	 * не прошло TLS-рукопожатие.
	 */
	private const NOT_SENT_ERRORS = [6, 7, 35];

	/**
	 * Загружает файл с диска и возвращает File из Files с его метаданными.
	 * С $folderId файл в том же запросе попадает в эту папку. Без папки Files удаляет файл через 2 часа:
	 * после загрузки создайте ссылку через createLink().
	 */
	public function upload(string $path, string $name, ?string $mimeType = null, ?string $folderId = null): array
	{
		$size = @filesize($path);

		if ($size === false || ! is_readable($path)) {
			throw new ArtaFilesException('file_not_readable');
		}

		$file = $size <= $this->settings()->multipartLimit()
			? $this->uploadMultipart($path, $name, $mimeType, $folderId)
			: $this->uploadChunked($path, $size, $name, $mimeType, $folderId);

		if (! is_string($file['id'] ?? null)) {
			throw new ArtaFilesException('invalid_upload_response');
		}

		return $file;
	}

	/**
	 * Создаёт ссылку (LinkFile) на загруженные файлы: Files удаляет файлы без ссылки через сутки
	 * и отдаёт файл только через активную ссылку. Возвращает LinkFile из Files.
	 */
	public function createLink(array $fileIds, string $name, int $access): array
	{
		$response = $this->request()->post('/api/v1/upload/save', [
			'name' => mb_substr($name, 0, 255),
			'files' => array_values($fileIds),
			'access' => $access,
		]);

		return $this->json($response);
	}

	/**
	 * Создаёт пустую папку для группы файлов. Короткой ссылки и архива у неё нет: файлы отдаются по id.
	 * Возвращает LinkFile из Files.
	 */
	public function createFolder(string $name, int $access): array
	{
		$response = $this->request()->post('/api/v1/upload/save', [
			'name' => mb_substr($name, 0, 255),
			'access' => $access,
		]);

		return $this->json($response);
	}

	/**
	 * Оставляет в папке только файлы $fileIds, остальные Files удаляет. С $before удаляются только файлы,
	 * загруженные раньше этого времени. Возвращает id удалённых файлов.
	 *
	 * @param  list<string>  $fileIds
	 * @return list<string>
	 */
	public function syncFolder(string $folderId, array $fileIds, ?DateTimeInterface $before = null): array
	{
		$response = $this->request()->put('/api/v1/links/'.rawurlencode($folderId).'/files', array_filter([
			'files' => array_values($fileIds),
			'before' => $before?->format(DateTimeInterface::ATOM),
		], fn ($value) => $value !== null));

		return array_values((array) ($this->json($response)['deleted'] ?? []));
	}

	/**
	 * Переносит файлы из их папок в папку $folderId. Возвращает id перенесённых: файл не из папки
	 * (у него своя ссылка) или чужой не переносится.
	 *
	 * @param  list<string>  $fileIds
	 * @return list<string>
	 */
	public function moveFiles(string $folderId, array $fileIds): array
	{
		$response = $this->request()->post('/api/v1/links/'.rawurlencode($folderId).'/files/move', [
			'files' => array_values($fileIds),
			'brief' => true,
		]);

		return array_values((array) ($this->json($response)['moved'] ?? []));
	}

	/**
	 * Удаляет файл. Ссылка или папка, где он лежал, удаляется вместе с последним файлом,
	 * если не передан $keepLink (папка группы остаётся). Уже удалённый файл не ошибка.
	 */
	public function deleteFile(string $fileId, bool $keepLink = false): void
	{
		$response = $this->request()->delete('/api/v1/files/'.rawurlencode($fileId), $keepLink ? ['keep_link' => 1] : []);

		if ($response->status() !== 404) {
			$this->json($response);
		}
	}

	/**
	 * Настройки Files для этого ключа (GET /api/v1/config): адреса, лимиты, настройки владельца.
	 * Ключу нужен маршрут «Настройки Files». Запрос только читает, поэтому повторяется при любой сетевой ошибке.
	 */
	public function fetchSettings(): array
	{
		return $this->json($this->send(
			fn () => $this->request()
				->connectTimeout((int) config('artafiles.settings.connect_timeout', 5))
				->timeout((int) config('artafiles.settings.timeout', 15))
				->get('/api/v1/config'),
			fn () => true,
		));
	}

	private function uploadMultipart(string $path, string $name, ?string $mimeType, ?string $folderId): array
	{
		// Повтор после обрыва в худшем случае оставит в Files лишний файл: без папки Files удалит его через 2 часа,
		// лишний файл в папке группы удалит сверка (artafiles:sync-groups).
		// Каждая попытка открывает файл заново: прочитанный наполовину поток отправил бы обрезанный файл.
		$response = $this->send(function () use ($path, $name, $mimeType, $folderId) {
			$stream = fopen($path, 'rb') ?: throw new ArtaFilesException('file_not_readable');

			try {
				return $this->request()
					->withHeaders($this->fileHeaders($name, $mimeType, $folderId))
					->attach('file', $stream, $name)
					->post('/api/v1/upload');
			} finally {
				if (is_resource($stream)) {
					fclose($stream);
				}
			}
		}, fn () => true);

		return $this->json($response);
	}

	private function uploadChunked(string $path, int $size, string $name, ?string $mimeType, ?string $folderId): array
	{
		$chunkSize = $this->settings()->chunkSize();
		$total = (int) ceil($size / $chunkSize);
		$remoteId = null;
		$stream = fopen($path, 'rb');

		try {
			for ($index = 0; $index < $total; $index++) {
				$chunk = fread($stream, $chunkSize);

				// Пустой чанк — файл укоротился во время загрузки.
				if ($chunk === false || $chunk === '') {
					throw new ArtaFilesException('file_read_failed');
				}

				$headers = $this->fileHeaders($name, $mimeType, $folderId) + [
					'X-Chunk-Total' => (string) $total,
					'X-Chunk-Index' => (string) $index,
				];

				if ($remoteId !== null) {
					$headers['X-File-Id'] = $remoteId;
				}

				// Files дописывает чанк в конец временного файла, поэтому чанк после первого повторяется,
				// только если запрос до сервера не дошёл. Первый чанк всегда начинает новую загрузку.
				$result = $this->json($this->send(
					fn () => $this->request()
						->withHeaders($headers)
						->withBody($chunk, 'application/octet-stream')
						->post('/api/v1/upload'),
					fn (ConnectionException $e) => $index === 0 || $this->notSent($e),
				));

				if ($index === $total - 1) {
					return $result;
				}

				$remoteId = $result['file_id'] ?? throw new ArtaFilesException('invalid_upload_response');
			}
		} finally {
			if (is_resource($stream)) {
				fclose($stream);
			}
		}

		throw new ArtaFilesException('invalid_upload_response');
	}

	/**
	 * Отправляет запрос и повторяет его при сетевой ошибке, если $retryable её разрешает.
	 * Ответы с ошибкой HTTP не повторяются: их разбирает json().
	 *
	 * @param  Closure(): Response  $request
	 * @param  Closure(ConnectionException): bool  $retryable
	 */
	private function send(Closure $request, Closure $retryable): Response
	{
		$delays = array_values((array) config('artafiles.retry_delays', [1000, 3000]));

		for ($attempt = 0; ; $attempt++) {
			try {
				return $request();
			} catch (ConnectionException $e) {
				if (! array_key_exists($attempt, $delays) || ! $retryable($e)) {
					throw $e;
				}

				Sleep::usleep((int) $delays[$attempt] * 1000);
			}
		}
	}

	private function notSent(ConnectionException $e): bool
	{
		$previous = $e->getPrevious();

		if (! $previous instanceof ConnectException) {
			return false;
		}

		$errno = (int) ($previous->getHandlerContext()['errno'] ?? 0);

		// 28 — таймаут: безопасен, только если истекло время соединения, а не ответа.
		return in_array($errno, self::NOT_SENT_ERRORS, true)
			|| ($errno === 28 && preg_match('/(Connection|Resolving) timed out/i', $previous->getMessage()) === 1);
	}

	private function fileHeaders(string $name, ?string $mimeType, ?string $folderId): array
	{
		return array_filter([
			'x-name' => rawurlencode($name),
			'x-ext' => $mimeType,
			// Файл сразу ложится в папку группы, без отдельного запроса.
			'X-Link-Id' => $folderId,
			'X-Attach' => $folderId === null ? null : '1',
		]);
	}

	private function json(Response $response): array
	{
		if ($response->failed()) {
			throw ArtaFilesException::fromResponse($response);
		}

		$data = $response->json();

		if (! is_array($data)) {
			throw new ArtaFilesException('invalid_response', $response->status());
		}

		return $data;
	}

	/** Лимиты из настроек Files. Берутся при каждой загрузке: настройки scoped, а клиент — singleton. */
	private function settings(): ArtaFilesSettings
	{
		return app(ArtaFilesSettings::class);
	}

	private function baseUrl(): string
	{
		return rtrim((string) config('artafiles.url'), '/');
	}

	private function request(): PendingRequest
	{
		$key = config('artafiles.service_key');

		if (! is_string($key) || $key === '') {
			throw new ArtaFilesException('service_key_missing');
		}

		return Http::baseUrl($this->baseUrl())
			->withToken($key)
			->acceptJson()
			->connectTimeout((int) config('artafiles.connect_timeout', 10))
			->timeout((int) config('artafiles.timeout', 120));
	}
}

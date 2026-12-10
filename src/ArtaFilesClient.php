<?php

namespace Artaskynet\Files;

use Artaskynet\Files\Exceptions\ArtaFilesException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Запросы сервера сайта к API ARTA SKYnet Files с сервисным ключом.
 */
class ArtaFilesClient
{
	/**
	 * Загружает файл с диска и возвращает File из Files (id, name, mime_type, size).
	 * Файл без ссылки Files удаляет через сутки: после загрузки создайте ссылку через createLink().
	 */
	public function upload(string $path, string $name, ?string $mimeType = null): array
	{
		$size = @filesize($path);

		if ($size === false || ! is_readable($path)) {
			throw new ArtaFilesException('file_not_readable');
		}

		$file = $size <= (int) config('artafiles.multipart_limit')
			? $this->uploadMultipart($path, $name, $mimeType)
			: $this->uploadChunked($path, $size, $name, $mimeType);

		if (! is_string($file['id'] ?? null)) {
			throw new ArtaFilesException('invalid_upload_response');
		}

		return $file;
	}

	/**
	 * Создаёт ссылку (LinkFile) на загруженные файлы: Files удаляет файлы без ссылки через сутки
	 * и отдаёт файл только через активную ссылку. Сайт ссылку не хранит.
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
	 * Удаляет файл (вместе с его ссылкой, если других файлов в ней нет). Уже удалённый файл не ошибка.
	 */
	public function deleteFile(string $fileId): void
	{
		$response = $this->request()->delete('/api/v1/files/'.rawurlencode($fileId));

		if ($response->status() !== 404) {
			$this->json($response);
		}
	}

	private function uploadMultipart(string $path, string $name, ?string $mimeType): array
	{
		$stream = fopen($path, 'rb');

		try {
			$response = $this->request()
				->withHeaders($this->fileHeaders($name, $mimeType))
				->attach('file', $stream, $name)
				->post('/api/v1/upload');
		} finally {
			if (is_resource($stream)) {
				fclose($stream);
			}
		}

		return $this->json($response);
	}

	private function uploadChunked(string $path, int $size, string $name, ?string $mimeType): array
	{
		$chunkSize = max(1, (int) config('artafiles.chunk_size'));
		$total = (int) ceil($size / $chunkSize);
		$remoteId = null;
		$stream = fopen($path, 'rb');

		try {
			for ($index = 0; $index < $total; $index++) {
				$chunk = fread($stream, $chunkSize);

				if ($chunk === false) {
					throw new ArtaFilesException('file_read_failed');
				}

				$headers = $this->fileHeaders($name, $mimeType) + [
					'X-Chunk-Total' => (string) $total,
					'X-Chunk-Index' => (string) $index,
				];

				if ($remoteId !== null) {
					$headers['X-File-Id'] = $remoteId;
				}

				$result = $this->json(
					$this->request()
						->withHeaders($headers)
						->withBody($chunk, 'application/octet-stream')
						->post('/api/v1/upload')
				);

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

	private function fileHeaders(string $name, ?string $mimeType): array
	{
		return array_filter([
			'x-name' => rawurlencode($name),
			'x-ext' => $mimeType,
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

	private function baseUrl(): string
	{
		return rtrim((string) config('artafiles.url'), '/');
	}

	private function request(): PendingRequest
	{
		return Http::baseUrl($this->baseUrl())
			->withToken((string) config('artafiles.service_key'))
			->acceptJson()
			->timeout((int) config('artafiles.timeout', 120));
	}
}

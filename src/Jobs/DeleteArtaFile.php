<?php

namespace Artaskynet\Files\Jobs;

use Artaskynet\Files\ArtaFilesClient;
use Artaskynet\Files\Exceptions\ArtaFilesException;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Удаляет файл в ARTA SKYnet Files после удаления записи о нём на сайте.
 */
class DeleteArtaFile implements ShouldQueue
{
	use Dispatchable, InteractsWithQueue, Queueable;

	public int $tries = 5;

	/**
	 * @param  bool  $keepLink  оставить папку, даже если файл был в ней последним (папка группы)
	 */
	public function __construct(public readonly string $fileId, public readonly bool $keepLink = false)
	{
	}

	public function backoff(): array
	{
		return [10, 60, 300, 900];
	}

	public function handle(ArtaFilesClient $client): void
	{
		try {
			$client->deleteFile($this->fileId, $this->keepLink);
		} catch (ArtaFilesException $e) {
			// Отказ Files (нет прав, неверный ключ, файл в ссылке с другими) повтором не исправить.
			// Повторяются только сетевые ошибки, 429 и 5xx.
			if ($this->isPermanent($e)) {
				$this->fail($e);

				return;
			}

			throw $e;
		}
	}

	private function isPermanent(ArtaFilesException $e): bool
	{
		return $e->getMessage() === 'service_key_missing'
			|| ($e->status() >= 400 && $e->status() < 500 && $e->status() !== 429);
	}
}

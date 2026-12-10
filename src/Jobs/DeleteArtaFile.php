<?php

namespace Artaskynet\Files\Jobs;

use Artaskynet\Files\ArtaFilesClient;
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

	public function __construct(public readonly string $fileId)
	{
	}

	public function backoff(): array
	{
		return [10, 60, 300, 900];
	}

	public function handle(ArtaFilesClient $client): void
	{
		$client->deleteFile($this->fileId);
	}
}

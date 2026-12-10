<?php

namespace Artaskynet\Files\Exceptions;

use Illuminate\Http\Client\Response;
use RuntimeException;

/**
 * Ошибка обращения к ARTA SKYnet Files. Сообщение — код ошибки Files
 * (storage_limit_exceeded, file_is_big, user_plan_not_found, …) или пакета.
 */
class ArtaFilesException extends RuntimeException
{
	public function __construct(string $message, private readonly int $status = 0)
	{
		parent::__construct($message, $status);
	}

	public static function fromResponse(Response $response): self
	{
		$message = $response->json('message');

		return new self(is_string($message) && $message !== '' ? $message : 'request_failed', $response->status());
	}

	public function status(): int
	{
		return $this->status;
	}
}

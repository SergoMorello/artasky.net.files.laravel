<?php

namespace Artaskynet\Files\Models;

use Artaskynet\Files\Jobs\DeleteArtaFile;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * Файл в ARTA SKYnet Files и его привязка к модели сайта. Хранятся только id файла в Files
 * и расширение; адрес строится из них (artafiles.url + artafiles.download_path + id.расширение).
 *
 * @property string $id UUID файла (File) в Files
 * @property string|null $extension расширение без точки, в нижнем регистре
 * @property string $collection
 * @property int $sort
 * @property int|string|null $user_id кто загрузил файл
 * @property-read string $url адрес файла в Files
 */
class ArtaFile extends Model
{
	public $incrementing = false;

	protected $keyType = 'string';

	protected $fillable = [
		'id',
		'extension',
		'collection',
		'sort',
		'user_id',
	];

	protected $hidden = [
		'fileable_type',
		'fileable_id',
		'user_id',
	];

	protected $appends = [
		'url',
	];

	protected $casts = [
		'sort' => 'integer',
	];

	public function getTable(): string
	{
		return config('artafiles.table', 'arta_files');
	}

	protected static function booted(): void
	{
		// Запись удалена (вместе с моделью, заменой, sync или prune): файл в Files больше не нужен.
		static::deleted(function (self $file) {
			if (config('artafiles.delete_remote', true)) {
				DeleteArtaFile::dispatch($file->getKey())
					->onQueue(config('artafiles.queue'))
					->afterCommit();
			}
		});
	}

	public function fileable(): MorphTo
	{
		return $this->morphTo();
	}

	public function getUrlAttribute(): string
	{
		return static::urlFor($this->getKey(), $this->extension);
	}

	/**
	 * Адрес файла в Files по id и расширению.
	 */
	public static function urlFor(string $id, ?string $extension = null): string
	{
		return rtrim((string) config('artafiles.url'), '/')
			.'/'.trim((string) config('artafiles.download_path', 'download'), '/')
			.'/'.rawurlencode($id)
			.($extension ? '.'.rawurlencode($extension) : '');
	}

	public function isAttached(): bool
	{
		return $this->fileable_type !== null && $this->fileable_id !== null;
	}

	public function scopeUnattached(Builder $query): void
	{
		$query->whereNull('fileable_id');
	}

	public function scopeInCollection(Builder $query, string $collection): void
	{
		$query->where('collection', $collection);
	}

	public function scopeUploadedBy(Builder $query, int|string|null $userId): void
	{
		$userId === null ? $query->whereNull('user_id') : $query->where('user_id', (string) $userId);
	}
}

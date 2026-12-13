<?php

namespace Artaskynet\Files\Models;

use Artaskynet\Files\Jobs\DeleteArtaFile;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * Файл в ARTA SKYnet Files, его метаданные на момент загрузки и привязка к модели сайта.
 *
 * @property string $id UUID файла (File) в Files
 * @property string|null $extension расширение без точки, в нижнем регистре
 * @property string|null $name
 * @property string|null $mime_type
 * @property int|null $size
 * @property string|null $thumbhash
 * @property int|null $downloads_count
 * @property bool|null $is_downloadable
 * @property int|null $access
 * @property string|null $link_id
 * @property string|null $link_route
 * @property string|null $group группа файла: его папка в Files (ArtaFileGroup)
 * @property int $collection
 * @property int $sort
 * @property int|string|null $user_id кто загрузил файл
 * @property-read string $url адрес скачивания
 * @property-read string $route адрес скачивания
 * @property-read string $content_url адрес для просмотра
 */
class ArtaFile extends Model
{
	public const DEFAULT_COLLECTION = 0;

	public $incrementing = false;

	protected $keyType = 'string';

	protected $fillable = [
		'id',
		'extension',
		'name',
		'mime_type',
		'size',
		'thumbhash',
		'downloads_count',
		'is_downloadable',
		'access',
		'link_id',
		'link_route',
		'group',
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
		'route',
		'content_url',
	];

	protected $casts = [
		'collection' => 'integer',
		'sort' => 'integer',
		'size' => 'integer',
		'downloads_count' => 'integer',
		'is_downloadable' => 'boolean',
		'access' => 'integer',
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
				// Файл группы удаляется из её папки, сама папка остаётся.
				DeleteArtaFile::dispatch($file->getKey(), $file->group !== null)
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

	public function getRouteAttribute(): string
	{
		return $this->url;
	}

	public function getContentUrlAttribute(): string
	{
		return $this->contentUrl();
	}

	public function contentUrl(?int $size = null): string
	{
		return rtrim((string) config('artafiles.url'), '/').'/content/'.rawurlencode($this->getKey())
			.($size === null ? '' : '?size='.$size);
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

	public function scopeInCollection(Builder $query, int $collection): void
	{
		$query->where('collection', $collection);
	}

	public function scopeUploadedBy(Builder $query, int|string|null $userId): void
	{
		$userId === null ? $query->whereNull('user_id') : $query->where('user_id', (string) $userId);
	}
}

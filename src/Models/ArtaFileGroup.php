<?php

namespace Artaskynet\Files\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Группа файлов сайта и её папка в ARTA SKYnet Files.
 *
 * @property int $id
 * @property string $key ключ группы, он же имя папки в Files
 * @property string $link_id UUID папки (LinkFile) в Files
 */
class ArtaFileGroup extends Model
{
	protected $fillable = [
		'key',
		'link_id',
	];

	public function getTable(): string
	{
		return config('artafiles.group_table', 'arta_file_groups');
	}

	public function files(): HasMany
	{
		return $this->hasMany(config('artafiles.model', ArtaFile::class), 'group', 'key');
	}
}

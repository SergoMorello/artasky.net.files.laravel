<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
	public function up(): void
	{
		$this->convert(true, function (?string $type, string $name): int {
			$map = config('artafiles.legacy_collections', [])[$type ?? ''] ?? [];
			$value = $map[$name] ?? ($name === 'default' ? 0 : filter_var($name, FILTER_VALIDATE_INT));

			if (! is_int($value)) {
				throw new RuntimeException(sprintf(
					'Map collection "%s" for fileable_type "%s" in artafiles.legacy_collections before migrating'
						.' (if it is already there, the config is cached: run php artisan config:clear).',
					$name, $type ?? ''
				));
			}

			return $value;
		});
	}

	public function down(): void
	{
		$this->convert(false, function (?string $type, int $value): string {
			$map = config('artafiles.legacy_collections', [])[$type ?? ''] ?? [];
			$name = array_search($value, $map, true);

			return $name === false ? ($value === 0 ? 'default' : (string) $value) : (string) $name;
		});
	}

	private function convert(bool $toInteger, Closure $convert): void
	{
		$table = config('artafiles.table', 'arta_files');
		$index = ['fileable_type', 'fileable_id', 'collection'];
		$query = DB::table($table);
		$groups = $query->distinct()->get(['fileable_type', 'collection']);

		// Проверяем все старые значения до изменения схемы.
		$values = $groups->map(fn ($row) => $convert($row->fileable_type, $row->collection));

		Schema::table($table, function (Blueprint $table) use ($toInteger) {
			if ($toInteger) {
				$table->bigInteger('new_collection')->default(0);
			} else {
				$table->string('new_collection', 64)->default('default');
			}
		});

		foreach ($groups as $key => $group) {
			DB::table($table)
				->where('fileable_type', $group->fileable_type)
				->where('collection', $group->collection)
				->update(['new_collection' => $values[$key]]);
		}

		Schema::table($table, fn (Blueprint $table) => $table->dropIndex($index));
		Schema::table($table, fn (Blueprint $table) => $table->dropColumn('collection'));
		Schema::table($table, fn (Blueprint $table) => $table->renameColumn('new_collection', 'collection'));
		Schema::table($table, fn (Blueprint $table) => $table->index($index));
	}
};

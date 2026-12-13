<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
	/**
	 * Группы файлов: каждой группе соответствует папка в Files, файлы группы загружаются в неё.
	 */
	public function up(): void
	{
		Schema::create(config('artafiles.group_table', 'arta_file_groups'), function (Blueprint $table) {
			$table->id();
			$table->string('key')->unique();
			$table->uuid('link_id');
			$table->timestamps();
		});

		Schema::table(config('artafiles.table', 'arta_files'), function (Blueprint $table) {
			$table->string('group')->nullable()->index();
		});
	}

	public function down(): void
	{
		Schema::table(config('artafiles.table', 'arta_files'), function (Blueprint $table) {
			$table->dropIndex(['group']);
			$table->dropColumn('group');
		});

		Schema::dropIfExists(config('artafiles.group_table', 'arta_file_groups'));
	}
};

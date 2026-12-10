<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
	public function up(): void
	{
		Schema::create(config('artafiles.table', 'arta_files'), function (Blueprint $table) {
			// UUID файла (File) в ARTA SKYnet Files: по нему и расширению строится адрес файла.
			$table->uuid('id')->primary();
			$table->string('extension', 16)->nullable();
			// Модель, к которой привязан файл. Строковый id подходит и для целых, и для UUID ключей.
			$table->string('fileable_type')->nullable();
			$table->string('fileable_id', 36)->nullable();
			$table->string('collection', 64)->default('default');
			$table->unsignedInteger('sort')->default(0);
			// Кто загрузил: только он может привязать файл из запроса.
			$table->string('user_id', 36)->nullable()->index();
			$table->timestamps();

			$table->index(['fileable_type', 'fileable_id', 'collection']);
		});
	}

	public function down(): void
	{
		Schema::dropIfExists(config('artafiles.table', 'arta_files'));
	}
};

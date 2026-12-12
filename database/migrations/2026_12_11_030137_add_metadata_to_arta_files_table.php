<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
	public function up(): void
	{
		Schema::table(config('artafiles.table', 'arta_files'), function (Blueprint $table) {
			$table->string('name')->nullable();
			$table->string('mime_type')->nullable();
			$table->unsignedBigInteger('size')->nullable();
			$table->string('thumbhash')->nullable();
			$table->unsignedBigInteger('downloads_count')->nullable();
			$table->boolean('is_downloadable')->nullable();
			$table->unsignedTinyInteger('access')->nullable();
			$table->uuid('link_id')->nullable();
			$table->string('link_route')->nullable();
		});
	}

	public function down(): void
	{
		Schema::table(config('artafiles.table', 'arta_files'), function (Blueprint $table) {
			$table->dropColumn([
				'name', 'mime_type', 'size', 'thumbhash', 'downloads_count', 'is_downloadable',
				'access', 'link_id', 'link_route',
			]);
		});
	}
};

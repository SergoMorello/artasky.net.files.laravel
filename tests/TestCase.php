<?php

namespace Artaskynet\Files\Tests;

use Artaskynet\Files\ArtaFilesServiceProvider;
use Artaskynet\Files\HasArtaFiles;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphOne;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Orchestra\Testbench\TestCase as Orchestra;

abstract class TestCase extends Orchestra
{
	protected function getPackageProviders($app): array
	{
		return [ArtaFilesServiceProvider::class];
	}

	protected function defineEnvironment($app): void
	{
		$app['config']->set('database.default', 'testing');
		$app['config']->set('artafiles.url', 'https://files.test');
		$app['config']->set('artafiles.service_key', 'sk_test');
		$app['config']->set('artafiles.routes.middleware', ['api', 'auth', 'throttle:artafiles']);
		$app['config']->set('auth.providers.users.model', TestUser::class);
	}

	protected function setUp(): void
	{
		parent::setUp();

		Schema::create('users', function (Blueprint $table) {
			$table->id();
			$table->string('name')->nullable();
		});

		Schema::create('posts', function (Blueprint $table) {
			$table->id();
			$table->string('title')->nullable();
		});

		Relation::enforceMorphMap([
			'1' => TestUser::class,
			'20' => Post::class,
		]);
	}

	protected function defineDatabaseMigrations(): void
	{
		$this->loadMigrationsFrom(__DIR__.'/../database/migrations');
	}

	/**
	 * Files отвечает на upload файлом с новым UUID, на upload/save — ссылкой.
	 */
	protected function fakeFiles(string $name = 'photo.JPG', ?string $mimeType = 'image/jpeg'): void
	{
		Http::fake([
			'files.test/api/v1/upload' => fn () => Http::response([
				'id' => (string) Str::uuid(),
				'name' => $name,
				'mime_type' => $mimeType,
				'size' => 5,
				'thumbhash' => $mimeType === 'image/jpeg' ? '4/cZB5o4aHh/h4eAiId3eIdw' : null,
				'is_downloadable' => true,
				'access' => 0,
				'link_id' => null,
				'user_id' => 99,
			]),
			'files.test/api/v1/upload/save' => Http::response([
				'id' => (string) Str::uuid(),
				'link' => 'AbCd',
				'link_route' => 'https://files.test/AbCd',
			]),
			'files.test/api/v1/files/*' => Http::response(['id' => 'deleted']),
		]);
	}

	protected function tempFile(string $content = 'hello'): string
	{
		$path = tempnam(sys_get_temp_dir(), 'artafiles');
		file_put_contents($path, $content);

		return $path;
	}
}

class TestUser extends Authenticatable
{
	protected $table = 'users';

	public $timestamps = false;

	protected $guarded = [];
}

class Post extends Model
{
	use HasArtaFiles;

	public const FILE_GALLERY = 1;
	public const FILE_AVATAR = 2;
	public const FILE_DOCS = 3;

	public $timestamps = false;

	protected $guarded = [];

	public function gallery(): MorphOne
	{
		return $this->artaFileOne(self::FILE_GALLERY);
	}
}

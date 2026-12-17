<?php

namespace Artaskynet\Files\Tests;

use Artaskynet\Files\ArtaFiles;
use Artaskynet\Files\ArtaFilesSettings;
use Artaskynet\Files\Models\ArtaFile;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;

class ArtaFilesSettingsTest extends TestCase
{
	/** Ответ Files на GET /api/v1/config с отдельным доменом контента. */
	private const SETTINGS = [
		'urls' => [
			'site' => 'https://files.test',
			'api' => 'https://files.test/api/v1',
			'content' => 'https://content.test',
			'file' => 'https://content.test/{id}',
			'preview' => 'https://content.test/{id}?size={size}',
			'download' => 'https://content.test/download/{id}',
			'link' => 'https://files.test/{link}',
		],
		'upload' => ['max_file_size' => 1_000_000, 'max_multipart_size' => 4],
		'owner' => ['type' => 'api_client', 'plan' => ['name' => 'Компания', 'storage_limit' => 50_000_000]],
	];

	public function test_the_command_fetches_the_settings_with_the_key_and_file_addresses_follow_them(): void
	{
		Http::fake(['files.test/api/v1/config' => Http::response(self::SETTINGS)]);
		$id = (string) Str::uuid();

		$this->artisan('artafiles:settings')->assertSuccessful();

		Http::assertSent(fn (Request $request) => $request->method() === 'GET'
			&& $request->url() === 'https://files.test/api/v1/config'
			&& $request->hasHeader('Authorization', 'Bearer sk_test'));

		$file = new ArtaFile(['id' => $id, 'extension' => 'jpg']);
		$this->assertSame("https://content.test/download/{$id}.jpg", $file->url);
		$this->assertSame("https://content.test/{$id}", $file->content_url);
		$this->assertSame("https://content.test/{$id}?size=256", $file->contentUrl(256));
		$this->assertSame('Компания', app(ArtaFilesSettings::class)->get('owner.plan.name'));
	}

	public function test_with_the_content_download_path_the_url_opens_the_file(): void
	{
		config(['artafiles.download_path' => 'content']);
		Http::fake(['files.test/api/v1/config' => Http::response(self::SETTINGS)]);
		$this->artisan('artafiles:settings')->assertSuccessful();
		$id = (string) Str::uuid();

		$this->assertSame("https://content.test/{$id}.pdf", ArtaFile::urlFor($id, 'pdf'));
	}

	public function test_pages_never_ask_files_and_without_settings_addresses_come_from_the_files_url(): void
	{
		Http::preventStrayRequests();
		$id = (string) Str::uuid();

		$file = new ArtaFile(['id' => $id, 'extension' => 'jpg']);
		$this->assertSame("https://files.test/download/{$id}.jpg", $file->url);
		$this->assertSame("https://files.test/content/{$id}?size=64", $file->contentUrl(64));
		$this->assertFalse(app(ArtaFilesSettings::class)->loaded());
	}

	public function test_settings_are_read_from_the_cache_in_a_new_request(): void
	{
		Cache::forever(ArtaFilesSettings::CACHE_KEY, ['settings' => self::SETTINGS, 'fetched_at' => time()]);
		$this->app->forgetScopedInstances();
		$id = (string) Str::uuid();

		$this->assertSame("https://content.test/download/{$id}", ArtaFile::urlFor($id));
	}

	public function test_a_failed_fetch_resets_the_cache_and_fails(): void
	{
		Cache::forever(ArtaFilesSettings::CACHE_KEY, ['settings' => self::SETTINGS, 'fetched_at' => time()]);
		Http::fake(['files.test/api/v1/config' => Http::response(['message' => 'service_key_route_forbidden'], 403)]);

		Log::spy();

		$this->artisan('artafiles:settings')
			->expectsOutputToContain('«Настройки Files»')
			->assertFailed();

		Log::shouldHaveReceived('warning')->withArgs(fn (string $message) => str_contains($message, '«Настройки Files»'));

		$this->assertNull(Cache::get(ArtaFilesSettings::CACHE_KEY));
		$id = (string) Str::uuid();
		$this->assertSame("https://files.test/download/{$id}", ArtaFile::urlFor($id));
	}

	public function test_the_scheduled_refresh_keeps_the_old_settings_when_files_is_down(): void
	{
		Cache::forever(ArtaFilesSettings::CACHE_KEY, ['settings' => self::SETTINGS, 'fetched_at' => 1]);
		Http::fake(['files.test/api/v1/config' => Http::response(['message' => 'Server Error'], 500)]);

		$this->artisan('artafiles:settings --keep')->assertFailed();

		$this->assertSame(1, Cache::get(ArtaFilesSettings::CACHE_KEY)['fetched_at']);
	}

	public function test_the_clear_command_removes_the_settings(): void
	{
		Cache::forever(ArtaFilesSettings::CACHE_KEY, ['settings' => self::SETTINGS, 'fetched_at' => time()]);

		$this->artisan('artafiles:settings-clear')->assertSuccessful();

		$this->assertNull(Cache::get(ArtaFilesSettings::CACHE_KEY));
	}

	public function test_optimize_and_optimize_clear_run_the_commands(): void
	{
		$this->assertContains('artafiles:settings', ServiceProvider::$optimizeCommands);
		$this->assertContains('artafiles:settings-clear', ServiceProvider::$optimizeClearCommands);
	}

	public function test_uploads_keep_within_the_multipart_size_files_accepts(): void
	{
		config(['artafiles.multipart_limit' => 50 * 1024 * 1024, 'artafiles.chunk_size' => 10 * 1024 * 1024]);
		Cache::forever(ArtaFilesSettings::CACHE_KEY, ['settings' => self::SETTINGS, 'fetched_at' => time()]);
		$id = (string) Str::uuid();
		$uploadId = (string) Str::uuid();
		Http::fake([
			'files.test/api/v1/upload' => function (Request $request) use ($id, $uploadId) {
				return $request->header('X-Chunk-Index')[0] === '2'
					? Http::response(['id' => $id, 'name' => 'a.txt', 'size' => 10])
					: Http::response(['file_id' => $uploadId]);
			},
			'files.test/api/v1/upload/save' => Http::response(['id' => (string) Str::uuid(), 'link_route' => 'https://files.test/AbCd']),
		]);

		app(ArtaFiles::class)->upload($this->tempFile('0123456789'), ['name' => 'a.txt']);

		$chunks = Http::recorded(fn (Request $request) => $request->url() === 'https://files.test/api/v1/upload');
		$this->assertCount(3, $chunks, '10 bytes in chunks of the 4 bytes Files takes in one request');
	}
}

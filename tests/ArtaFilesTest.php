<?php

namespace Artaskynet\Files\Tests;

use Artaskynet\Files\ArtaFiles;
use Artaskynet\Files\ArtaFilesClient;
use Artaskynet\Files\Jobs\DeleteArtaFile;
use Artaskynet\Files\Exceptions\ArtaFilesException;
use Artaskynet\Files\Models\ArtaFile;
use GuzzleHttp\Exception\ConnectException;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;

class ArtaFilesTest extends TestCase
{
	public function test_upload_stores_file_metadata_and_routes(): void
	{
		$this->fakeFiles();

		$file = app(ArtaFiles::class)->upload($this->tempFile(), ['name' => 'фото 1.JPG', 'mime_type' => 'image/jpeg', 'user_id' => 7]);
		$remoteId = Http::recorded()[0][1]->json('id');
		$linkId = Http::recorded()[1][1]->json('id');

		$this->assertSame($remoteId, $file->id);
		$this->assertSame('jpg', $file->extension);
		$this->assertSame("https://files.test/download/{$remoteId}.jpg", $file->url);
		$this->assertSame(7, (int) $file->fresh()->user_id);
		$attributes = $file->fresh()->toArray();
		$expected = [
			'name' => 'photo.JPG',
			'mime_type' => 'image/jpeg',
			'size' => 5,
			'thumbhash' => '4/cZB5o4aHh/h4eAiId3eIdw',
			'downloads_count' => 0,
			'is_downloadable' => true,
			'access' => 0,
			'link_id' => $linkId,
			'link_route' => 'https://files.test/AbCd',
			'url' => "https://files.test/download/{$remoteId}.jpg",
			'route' => "https://files.test/download/{$remoteId}.jpg",
			'content_url' => "https://files.test/content/{$remoteId}",
		];
		foreach ($expected as $key => $value) {
			$this->assertSame($value, $attributes[$key], $key);
		}
		$this->assertSame("https://files.test/content/{$remoteId}?size=320", $file->contentUrl(320));
		$this->assertArrayNotHasKey('user_id', $attributes);

		Http::assertSent(fn (Request $request) => $request->url() === 'https://files.test/api/v1/upload'
			&& $request->hasHeader('Authorization', 'Bearer sk_test')
			&& $request->hasHeader('x-name', rawurlencode('фото 1.JPG'))
			&& $request->isMultipart());

		// Ссылка создаётся, чтобы Files не удалил файл.
		Http::assertSent(fn (Request $request) => $request->url() === 'https://files.test/api/v1/upload/save'
			&& $request['files'] === [$remoteId]
			&& $request['access'] === 0);
	}

	public function test_extension_falls_back_to_mime_type_and_download_path_is_configurable(): void
	{
		config(['artafiles.download_path' => '/f/']);
		$this->fakeFiles('README', 'application/pdf');

		$file = app(ArtaFiles::class)->upload($this->tempFile(), ['name' => 'README']);

		$this->assertSame('pdf', $file->extension);
		$this->assertSame("https://files.test/f/{$file->id}.pdf", $file->url);
		$this->assertNull(ArtaFiles::extension('archive', null));
		$this->assertNull(ArtaFiles::extension('bad.ex t', null));
		$this->assertSame('https://files.test/f/abc', ArtaFile::urlFor('abc'));
	}

	public function test_large_file_is_uploaded_in_chunks(): void
	{
		config(['artafiles.multipart_limit' => 4, 'artafiles.chunk_size' => 4]);

		Http::fake([
			'files.test/api/v1/upload' => Http::sequence()
				->push(['file_id' => 'tmp-1'])
				->push(['file_id' => 'tmp-1'])
				->push(['id' => '11111111-1111-4111-8111-111111111111', 'name' => 'big.bin', 'size' => 10]),
			'files.test/api/v1/upload/save' => Http::response(['id' => '22222222-2222-4222-8222-222222222222', 'link' => 'Big']),
		]);

		$file = app(ArtaFiles::class)->upload($this->tempFile('0123456789'), ['name' => 'big.bin']);

		$this->assertSame('11111111-1111-4111-8111-111111111111', $file->id);
		$this->assertSame('bin', $file->extension);

		$chunks = Http::recorded(fn (Request $request) => $request->url() === 'https://files.test/api/v1/upload');
		$this->assertCount(3, $chunks);
		$this->assertSame(['0123', '4567', '89'], $chunks->map(fn ($pair) => $pair[0]->body())->all());
		$this->assertSame(['0', '1', '2'], $chunks->map(fn ($pair) => $pair[0]->header('X-Chunk-Index')[0])->all());
		$this->assertFalse($chunks[0][0]->hasHeader('X-File-Id'));
		$this->assertTrue($chunks[2][0]->hasHeader('X-File-Id', 'tmp-1'));
		$this->assertTrue($chunks[2][0]->hasHeader('X-Chunk-Total', '3'));
	}

	public function test_files_error_is_thrown_and_nothing_saved(): void
	{
		Http::fake(['files.test/*' => Http::response(['message' => 'storage_limit_exceeded'], 403)]);

		try {
			app(ArtaFiles::class)->upload($this->tempFile());
			$this->fail('Exception expected');
		} catch (ArtaFilesException $e) {
			$this->assertSame('storage_limit_exceeded', $e->getMessage());
			$this->assertSame(403, $e->status());
		}

		$this->assertSame(0, ArtaFile::count());
	}

	public function test_add_file_to_model_and_read_collections(): void
	{
		$this->fakeFiles();
		$post = Post::create();

		$first = $post->addArtaFile($this->tempFile(), Post::FILE_GALLERY);
		$second = $post->addArtaFile(UploadedFile::fake()->create('doc.pdf', 1, 'application/pdf'), Post::FILE_GALLERY);

		$this->assertSame('20', (string) $first->fileable_type);
		$this->assertSame([0, 1], $post->artaFilesIn(Post::FILE_GALLERY)->pluck('sort')->all());
		$this->assertSame($first->id, $post->artaFile(Post::FILE_GALLERY)->id);
		$this->assertNotSame($first->id, $second->id);
		$this->assertNull($post->artaFile(Post::FILE_AVATAR));

		$cover = $post->addArtaFile($this->tempFile());
		$this->assertSame($cover->id, Post::with('artaFileOne')->first()->artaFileOne->id);

		$loaded = Post::with('artaFiles')->withCount('artaFiles')->findOrFail($post->id);
		$this->assertSame(3, $loaded->arta_files_count);
		$this->assertSame($post->artaFiles->modelKeys(), $loaded->artaFiles->modelKeys());
		$this->assertSame($loaded->artaFiles->toArray(), $loaded->toArray()['arta_files']);
		Http::assertSentCount(6);
	}

	public function test_file_without_stored_metadata_keeps_its_download_route(): void
	{
		$post = Post::create();
		$id = '11111111-1111-4111-8111-111111111111';
		$post->artaFiles()->create(['id' => $id, 'extension' => 'jpg']);

		$file = $post->artaFiles->first();

		$this->assertNull($file->name);
		$this->assertNull($file->thumbhash);
		$this->assertSame("https://files.test/download/{$id}.jpg", $file->route);
	}

	public function test_collection_migration_converts_existing_model_collections(): void
	{
		$migration = require __DIR__.'/../database/migrations/2026_12_11_130000_convert_arta_file_collections_to_integers.php';
		$migration->down();
		$post = Post::create();

		$base = ['id' => '11111111-1111-4111-8111-111111111111', 'fileable_type' => '20', 'fileable_id' => $post->id];
		DB::table('arta_files')->insert($base + ['collection' => 'gallery']);
		DB::table('arta_files')->insert(['id' => '22222222-2222-4222-8222-222222222222']);

		try {
			$migration->up();
			$this->fail('The migration must report an unmapped collection.');
		} catch (\RuntimeException $exception) {
			$this->assertStringContainsString('Map collection "gallery"', $exception->getMessage());
		}
		$this->assertSame('gallery', DB::table('arta_files')->where('id', $base['id'])->value('collection'));

		config(['artafiles.legacy_collections' => ['20' => ['gallery' => Post::FILE_GALLERY]]]);
		$migration->up();

		$this->assertSame($base['id'], $post->artaFile(Post::FILE_GALLERY)->id);
		$this->assertSame(ArtaFile::DEFAULT_COLLECTION, ArtaFile::unattached()->sole()->collection);

		$migration->down();
		$this->assertSame('gallery', DB::table('arta_files')->where('id', $base['id'])->value('collection'));
		$migration->up();
	}

	public function test_attach_takes_only_own_unattached_uploads(): void
	{
		$this->fakeFiles();
		$post = Post::create();
		$other = Post::create();

		$own = app(ArtaFiles::class)->upload($this->tempFile(), ['user_id' => 1]);
		$foreign = app(ArtaFiles::class)->upload($this->tempFile(), ['user_id' => 2]);
		$taken = $other->addArtaFile($this->tempFile());

		$attached = $post->attachArtaFiles([$own->id, $foreign->id, $taken->id, 'garbage'], Post::FILE_DOCS, 1);

		$this->assertSame([$own->id], $attached->pluck('id')->all());
		$this->assertSame($other->id, (int) $taken->fresh()->fileable_id);
		$this->assertNull($foreign->fresh()->fileable_id);
	}

	public function test_sync_and_set_replace_files(): void
	{
		$this->fakeFiles();
		$post = Post::create();

		$a = app(ArtaFiles::class)->upload($this->tempFile(), ['user_id' => 1]);
		$b = app(ArtaFiles::class)->upload($this->tempFile(), ['user_id' => 1]);
		$c = app(ArtaFiles::class)->upload($this->tempFile(), ['user_id' => 1]);

		$post->syncArtaFiles([$a->id, $b->id], Post::FILE_DOCS, 1);
		$synced = $post->syncArtaFiles([$c->id, $a->id], Post::FILE_DOCS, 1);

		$this->assertSame([$c->id, $a->id], $synced->pluck('id')->all());
		$this->assertNull(ArtaFile::find($b->id));

		$avatar = app(ArtaFiles::class)->upload($this->tempFile(), ['user_id' => 1]);
		$post->setArtaFile($avatar->id, Post::FILE_AVATAR, 1);
		$this->assertSame($avatar->id, $post->setArtaFile($avatar->id, Post::FILE_AVATAR, 1)?->id);

		$next = app(ArtaFiles::class)->upload($this->tempFile(), ['user_id' => 1]);
		$post->setArtaFile($next->id, Post::FILE_AVATAR, 1);

		$this->assertSame([$next->id], $post->artaFilesIn(Post::FILE_AVATAR)->pluck('id')->all());
		$this->assertNull($post->setArtaFile('/etc/passwd', Post::FILE_AVATAR, 1));
		$this->assertSame($next->id, $post->artaFile(Post::FILE_AVATAR)->id);
	}

	public function test_deleting_model_deletes_its_files_in_files_service(): void
	{
		$this->fakeFiles();
		$post = Post::create();
		$first = $post->addArtaFile($this->tempFile(), Post::FILE_GALLERY);
		$second = $post->addArtaFile($this->tempFile(), Post::FILE_AVATAR);
		$kept = Post::create()->addArtaFile($this->tempFile());

		$post->delete();

		$this->assertSame([$kept->id], ArtaFile::pluck('id')->all());

		$deleted = Http::recorded(fn (Request $request) => $request->method() === 'DELETE')
			->map(fn ($pair) => $pair[0]->url())
			->sort()->values()->all();

		$expected = collect([$first->id, $second->id])
			->map(fn ($id) => "https://files.test/api/v1/files/{$id}")
			->sort()->values()->all();

		$this->assertSame($expected, $deleted);
		Http::assertSent(fn (Request $request) => $request->method() === 'DELETE' && $request->hasHeader('Authorization', 'Bearer sk_test'));
	}

	public function test_remote_deletion_is_queued_after_commit_and_can_be_disabled(): void
	{
		$this->fakeFiles();
		$post = Post::create();
		$a = $post->addArtaFile($this->tempFile());
		$b = $post->addArtaFile($this->tempFile());

		Queue::fake();

		DB::transaction(fn () => $post->detachArtaFile($a));
		Queue::assertPushed(DeleteArtaFile::class, fn (DeleteArtaFile $job) => $job->fileId === $a->id);

		config(['artafiles.delete_remote' => false]);
		$post->detachArtaFile($b);
		Queue::assertPushed(DeleteArtaFile::class, 1);
	}

	public function test_already_deleted_remote_file_is_not_an_error(): void
	{
		Http::fake(['files.test/api/v1/files/*' => Http::sequence()
			->push(['message' => 'file_not_found'], 404)
			->push(['message' => 'file_link_has_other_files'], 409)]);

		app(ArtaFilesClient::class)->deleteFile('11111111-1111-4111-8111-111111111111');

		$this->expectExceptionMessage('file_link_has_other_files');
		app(ArtaFilesClient::class)->deleteFile('11111111-1111-4111-8111-111111111111');
	}

	public function test_upload_route_and_model_files_route(): void
	{
		$this->fakeFiles('a.txt', 'text/plain');
		$user = TestUser::create(['name' => 'u']);
		$post = Post::create();

		$response = $this->actingAs($user)
			->post('/api/v1/artafiles/upload', ['file' => UploadedFile::fake()->create('a.txt', 1)])
			->assertCreated();

		$id = $response->json('id');
		$response->assertJsonPath('url', "https://files.test/download/{$id}.txt");

		$post->attachArtaFile($id, Post::FILE_DOCS);

		$this->actingAs($user)->getJson("/api/v1/artafiles/20/{$post->id}")->assertForbidden();
		$this->actingAs($user)->getJson('/api/v1/artafiles/App%5CSecret/1')->assertNotFound();

		Gate::define('view', fn () => true);

		$this->getJson("/api/v1/artafiles/20/{$post->id}?collection=docs")
			->assertUnprocessable()
			->assertJsonValidationErrors('collection');
		$this->getJson("/api/v1/artafiles/20/{$post->id}?collection=0")->assertOk()->assertExactJson([]);

		$this->actingAs($user)
			->getJson("/api/v1/artafiles/20/{$post->id}?collection=".Post::FILE_DOCS)
			->assertOk()
			->assertJsonPath('0.id', $id)
			->assertJsonPath('0.extension', 'txt')
			->assertJsonPath('0.collection', Post::FILE_DOCS)
			->assertJsonPath('0.name', 'a.txt')
			->assertJsonPath('0.mime_type', 'text/plain')
			->assertJsonPath('0.size', 5)
			->assertJsonPath('0.route', "https://files.test/download/{$id}.txt");
	}

	public function test_destroy_route_allows_only_uploader_for_unattached(): void
	{
		$this->fakeFiles();
		$owner = TestUser::create();
		$stranger = TestUser::create();
		$file = app(ArtaFiles::class)->upload($this->tempFile(), ['user_id' => $owner->id]);

		$this->actingAs($stranger)->deleteJson("/api/v1/artafiles/{$file->id}")->assertForbidden();
		$this->actingAs($owner)->deleteJson("/api/v1/artafiles/{$file->id}")->assertOk();

		$this->assertNull(ArtaFile::find($file->id));
	}

	public function test_prune_removes_old_unattached_uploads(): void
	{
		$this->fakeFiles();
		$post = Post::create();

		$old = app(ArtaFiles::class)->upload($this->tempFile());
		$old->forceFill(['created_at' => now()->subDays(2)])->save();
		$fresh = app(ArtaFiles::class)->upload($this->tempFile());
		$attached = $post->addArtaFile($this->tempFile());
		$attached->forceFill(['created_at' => now()->subDays(2)])->save();

		$this->artisan('artafiles:prune')->assertSuccessful();

		$this->assertNull(ArtaFile::find($old->id));
		$this->assertNotNull(ArtaFile::find($fresh->id));
		$this->assertNotNull(ArtaFile::find($attached->id));
	}

	private function connectError(Request $request, int $errno, string $message): ConnectException
	{
		return new ConnectException("cURL error {$errno}: {$message}", $request->toPsrRequest(), null, ['errno' => $errno]);
	}

	public function test_multipart_upload_is_retried_with_the_whole_file_after_a_network_error(): void
	{
		Sleep::fake();
		$bodies = [];

		Http::fake([
			'files.test/api/v1/upload' => function (Request $request) use (&$bodies) {
				$bodies[] = $request->body();

				if (count($bodies) === 1) {
					throw $this->connectError($request, 28, 'Operation timed out after 120000 milliseconds');
				}

				return Http::response(['id' => '11111111-1111-4111-8111-111111111111', 'name' => 'a.txt']);
			},
			'files.test/api/v1/upload/save' => Http::response(['id' => '22222222-2222-4222-8222-222222222222']),
		]);

		$file = app(ArtaFiles::class)->upload($this->tempFile('hello'), ['name' => 'a.txt']);

		$this->assertSame('11111111-1111-4111-8111-111111111111', $file->id);
		$this->assertCount(2, $bodies);
		$this->assertStringContainsString('hello', $bodies[1]);
		Sleep::assertSleptTimes(1);
	}

	public function test_later_chunk_is_retried_only_when_it_never_reached_files(): void
	{
		Sleep::fake();
		config(['artafiles.multipart_limit' => 4, 'artafiles.chunk_size' => 4]);
		$indexes = [];

		Http::fake(['files.test/api/v1/upload' => function (Request $request) use (&$indexes) {
			$index = $request->header('X-Chunk-Index')[0];
			$indexes[] = $index;

			return match (count($indexes)) {
				1 => Http::response(['file_id' => 'tmp-1']),
				// Не соединились: чанк не дошёл, повтор безопасен.
				2 => throw $this->connectError($request, 7, 'Failed to connect to files.test port 443'),
				3 => Http::response(['file_id' => 'tmp-1']),
				// Ответ не дождались: Files мог дописать чанк, повтор задвоил бы данные.
				default => throw $this->connectError($request, 28, 'Operation timed out after 120000 milliseconds'),
			};
		}]);

		try {
			app(ArtaFiles::class)->upload($this->tempFile('0123456789'), ['name' => 'big.bin']);
			$this->fail('Exception expected');
		} catch (ConnectionException) {
		}

		$this->assertSame(['0', '1', '1', '2'], $indexes);
		$this->assertSame(0, ArtaFile::count());
	}

	public function test_missing_service_key_fails_before_any_request(): void
	{
		Http::fake();
		config(['artafiles.service_key' => null]);

		try {
			app(ArtaFiles::class)->upload($this->tempFile());
			$this->fail('Exception expected');
		} catch (ArtaFilesException $e) {
			$this->assertSame('service_key_missing', $e->getMessage());
		}

		Http::assertNothingSent();
	}

	public function test_delete_job_fails_at_once_on_refusal_and_retries_server_errors(): void
	{
		Http::fake(['files.test/api/v1/files/*' => Http::sequence()
			->push(['message' => 'forbidden'], 403)
			->push(['message' => 'server_error'], 503)]);

		$refused = (new DeleteArtaFile('11111111-1111-4111-8111-111111111111'))->withFakeQueueInteractions();
		$refused->handle(app(ArtaFilesClient::class));
		$refused->assertFailed();

		$this->expectExceptionMessage('server_error');
		(new DeleteArtaFile('11111111-1111-4111-8111-111111111111'))->handle(app(ArtaFilesClient::class));
	}

	public function test_prune_is_scheduled_on_one_server(): void
	{
		$event = collect(app(Schedule::class)->events())
			->first(fn ($event) => str_contains($event->command, 'artafiles:prune'));

		$this->assertNotNull($event);
		$this->assertTrue($event->onOneServer);
		$this->assertTrue($event->withoutOverlapping);
	}

	public function test_package_routes_are_rate_limited(): void
	{
		config(['artafiles.routes.per_minute' => 1]);
		$user = TestUser::create();

		$this->actingAs($user)->deleteJson('/api/v1/artafiles/11111111-1111-4111-8111-111111111111')->assertNotFound();
		$this->actingAs($user)->deleteJson('/api/v1/artafiles/11111111-1111-4111-8111-111111111111')->assertTooManyRequests();
	}

	public function test_first_file_is_the_same_with_and_without_eager_loading_when_sort_ties(): void
	{
		$post = Post::create();
		$post->artaFiles()->create(['id' => 'bbbbbbbb-1111-4111-8111-111111111111', 'collection' => Post::FILE_GALLERY]);
		$post->artaFiles()->create(['id' => 'aaaaaaaa-1111-4111-8111-111111111111', 'collection' => Post::FILE_GALLERY]);

		$this->assertSame('aaaaaaaa-1111-4111-8111-111111111111', $post->artaFile(Post::FILE_GALLERY)->id);
		$this->assertSame(
			'aaaaaaaa-1111-4111-8111-111111111111',
			Post::with('gallery')->findOrFail($post->id)->gallery->id,
		);
	}
}

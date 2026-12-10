<?php

namespace Artaskynet\Files\Tests;

use Artaskynet\Files\ArtaFiles;
use Artaskynet\Files\ArtaFilesClient;
use Artaskynet\Files\Jobs\DeleteArtaFile;
use Artaskynet\Files\Exceptions\ArtaFilesException;
use Artaskynet\Files\Models\ArtaFile;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;

class ArtaFilesTest extends TestCase
{
	public function test_upload_stores_only_files_id_and_extension(): void
	{
		$this->fakeFiles();

		$file = app(ArtaFiles::class)->upload($this->tempFile(), ['name' => 'фото 1.JPG', 'mime_type' => 'image/jpeg', 'user_id' => 7]);
		$remoteId = Http::recorded()->first()[1]->json('id');

		$this->assertSame($remoteId, $file->id);
		$this->assertSame('jpg', $file->extension);
		$this->assertSame("https://files.test/download/{$remoteId}.jpg", $file->url);
		$this->assertSame("https://files.test/download/{$remoteId}.jpg", ArtaFile::find($remoteId)->toArray()['url']);
		$this->assertSame(
			['id', 'extension', 'fileable_type', 'fileable_id', 'collection', 'sort', 'user_id', 'created_at', 'updated_at'],
			Schema::getColumnListing('arta_files')
		);

		Http::assertSent(fn (Request $request) => $request->url() === 'https://files.test/api/v1/upload'
			&& $request->hasHeader('Authorization', 'Bearer sk_test')
			&& $request->hasHeader('x-name', rawurlencode('фото 1.JPG'))
			&& $request->isMultipart());

		// Ссылка создаётся, чтобы Files не удалил файл, но на сайте не хранится.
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

		$first = $post->addArtaFile($this->tempFile(), 'gallery');
		$second = $post->addArtaFile(UploadedFile::fake()->create('doc.pdf', 1, 'application/pdf'), 'gallery');

		$this->assertSame('20', (string) $first->fileable_type);
		$this->assertSame([0, 1], $post->artaFilesIn('gallery')->pluck('sort')->all());
		$this->assertSame($first->id, $post->artaFile('gallery')->id);
		$this->assertNotSame($first->id, $second->id);
		$this->assertNull($post->artaFile('avatar'));

		$cover = $post->addArtaFile($this->tempFile());
		$this->assertSame($cover->id, Post::with('artaFileOne')->first()->artaFileOne->id);
	}

	public function test_attach_takes_only_own_unattached_uploads(): void
	{
		$this->fakeFiles();
		$post = Post::create();
		$other = Post::create();

		$own = app(ArtaFiles::class)->upload($this->tempFile(), ['user_id' => 1]);
		$foreign = app(ArtaFiles::class)->upload($this->tempFile(), ['user_id' => 2]);
		$taken = $other->addArtaFile($this->tempFile());

		$attached = $post->attachArtaFiles([$own->id, $foreign->id, $taken->id, 'garbage'], 'docs', 1);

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

		$post->syncArtaFiles([$a->id, $b->id], 'docs', 1);
		$synced = $post->syncArtaFiles([$c->id, $a->id], 'docs', 1);

		$this->assertSame([$c->id, $a->id], $synced->pluck('id')->all());
		$this->assertNull(ArtaFile::find($b->id));

		$avatar = app(ArtaFiles::class)->upload($this->tempFile(), ['user_id' => 1]);
		$post->setArtaFile($avatar->id, 'avatar', 1);
		$this->assertSame($avatar->id, $post->setArtaFile($avatar->id, 'avatar', 1)?->id);

		$next = app(ArtaFiles::class)->upload($this->tempFile(), ['user_id' => 1]);
		$post->setArtaFile($next->id, 'avatar', 1);

		$this->assertSame([$next->id], $post->artaFilesIn('avatar')->pluck('id')->all());
		$this->assertNull($post->setArtaFile('/etc/passwd', 'avatar', 1));
		$this->assertSame($next->id, $post->artaFile('avatar')->id);
	}

	public function test_deleting_model_deletes_its_files_in_files_service(): void
	{
		$this->fakeFiles();
		$post = Post::create();
		$first = $post->addArtaFile($this->tempFile(), 'gallery');
		$second = $post->addArtaFile($this->tempFile(), 'avatar');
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

		$post->attachArtaFile($id, 'docs');

		$this->actingAs($user)->getJson("/api/v1/artafiles/20/{$post->id}")->assertForbidden();
		$this->actingAs($user)->getJson('/api/v1/artafiles/App%5CSecret/1')->assertNotFound();

		Gate::define('view', fn () => true);

		$this->actingAs($user)
			->getJson("/api/v1/artafiles/20/{$post->id}?collection=docs")
			->assertOk()
			->assertJsonPath('0.id', $id)
			->assertJsonPath('0.extension', 'txt')
			->assertJsonPath('0.url', "https://files.test/download/{$id}.txt");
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
}

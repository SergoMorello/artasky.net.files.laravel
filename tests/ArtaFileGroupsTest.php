<?php

namespace Artaskynet\Files\Tests;

use Artaskynet\Files\ArtaFiles;
use Artaskynet\Files\Models\ArtaFile;
use Artaskynet\Files\Models\ArtaFileGroup;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

class ArtaFileGroupsTest extends TestCase
{
	private const FOLDER = '22222222-2222-4222-8222-222222222222';

	public function test_a_groups_files_go_into_its_folder_in_one_request_each(): void
	{
		$this->fakeGroupFiles();
		$post = Post::create();

		$first = $post->addArtaFile($this->tempFile(), Post::FILE_GALLERY, ['group' => 'posts']);
		$second = $post->addArtaFile($this->tempFile(), Post::FILE_GALLERY, ['group' => 'posts']);
		$plain = $post->addArtaFile($this->tempFile(), Post::FILE_DOCS);

		$this->assertSame('posts', $first->group);
		$this->assertSame(self::FOLDER, $second->link_id);
		$this->assertSame(1, ArtaFileGroup::count());
		// Without a group the file gets its own link, as before.
		$this->assertNull($plain->group);
		$this->assertNotSame(self::FOLDER, $plain->link_id);

		// One folder for the group, then one upload per file, straight into it.
		$saves = Http::recorded(fn (Request $request) => $request->url() === 'https://files.test/api/v1/upload/save');
		$this->assertCount(2, $saves);
		$this->assertSame('posts', $saves[0][0]['name']);
		$uploads = Http::recorded(fn (Request $request) => $request->url() === 'https://files.test/api/v1/upload');
		$this->assertCount(3, $uploads);
		$uploads->take(2)->each(fn ($pair) => $this->assertTrue($pair[0]->hasHeader('X-Link-Id', self::FOLDER) && $pair[0]->hasHeader('X-Attach', '1')));
		$this->assertFalse($uploads->last()[0]->hasHeader('X-Link-Id'));
	}

	public function test_a_groups_file_is_deleted_from_its_folder_and_the_folder_stays(): void
	{
		$this->fakeGroupFiles();
		$post = Post::create();
		$file = $post->addArtaFile($this->tempFile(), Post::FILE_GALLERY, ['group' => 'posts']);
		$plain = $post->addArtaFile($this->tempFile(), Post::FILE_DOCS);

		$post->detachArtaFile($file);
		$post->detachArtaFile($plain);

		Http::assertSent(fn (Request $request) => $request->method() === 'DELETE'
			&& $request->url() === "https://files.test/api/v1/files/{$file->id}"
			&& $request['keep_link'] === 1);
		Http::assertSent(fn (Request $request) => $request->method() === 'DELETE'
			&& $request->url() === "https://files.test/api/v1/files/{$plain->id}"
			&& !isset($request['keep_link']));
	}

	public function test_a_sync_sends_the_groups_files_and_keeps_recent_uploads(): void
	{
		$this->fakeGroupFiles();
		$post = Post::create();
		$kept = $post->addArtaFile($this->tempFile(), Post::FILE_GALLERY, ['group' => 'posts']);
		Post::create()->addArtaFile($this->tempFile(), Post::FILE_GALLERY, ['group' => 'other']);

		$this->artisan('artafiles:sync-groups', ['group' => ['posts'], '--minutes' => 30])->assertSuccessful();

		Http::assertSent(fn (Request $request) => $request->method() === 'PUT'
			&& $request->url() === 'https://files.test/api/v1/links/'.self::FOLDER.'/files'
			&& $request['files'] === [$kept->id]
			&& abs(now()->subMinutes(30)->diffInSeconds($request['before'])) < 5);
		$this->assertCount(1, Http::recorded(fn (Request $request) => $request->method() === 'PUT'));
	}

	public function test_set_takes_the_group_for_an_uploaded_file(): void
	{
		$this->fakeGroupFiles();
		$post = Post::create();

		$avatar = $post->setArtaFile(UploadedFile::fake()->create('a.jpg', 1), Post::FILE_AVATAR, options: ['group' => 'avatars']);

		$this->assertSame('avatars', $avatar->group);
		$this->assertSame('avatars', ArtaFileGroup::sole()->key);
	}

	public function test_a_file_is_moved_into_another_groups_folder(): void
	{
		$target = '44444444-4444-4444-8444-444444444444';
		Http::fake([
			'files.test/api/v1/upload/save' => Http::sequence()->push(['id' => self::FOLDER])->push(['id' => $target]),
			'files.test/api/v1/upload' => fn () => Http::response(['id' => (string) Str::uuid(), 'name' => 'a.txt']),
			'files.test/api/v1/links/*/files/move' => fn (Request $request) => Http::response(['moved' => $request['files']]),
		]);
		$file = app(ArtaFiles::class)->upload($this->tempFile(), ['name' => 'a.txt', 'group' => 'drafts']);

		app(ArtaFiles::class)->moveToGroup($file, 'avatars');

		$this->assertSame(['avatars', $target], [$file->fresh()->group, $file->fresh()->link_id]);
		Http::assertSent(fn (Request $request) => $request->url() === "https://files.test/api/v1/links/{$target}/files/move"
			&& $request['files'] === [$file->id] && $request['brief'] === true);

		$plain = new ArtaFile(['id' => (string) Str::uuid()]);
		$this->expectExceptionMessage('file_not_in_group');
		app(ArtaFiles::class)->moveToGroup($plain, 'avatars');
	}

	public function test_a_folder_deleted_in_files_is_made_again(): void
	{
		$attempts = 0;
		Http::fake([
			'files.test/api/v1/upload/save' => Http::sequence()
				->push(['id' => self::FOLDER])
				->push(['id' => '33333333-3333-4333-8333-333333333333']),
			'files.test/api/v1/upload' => function () use (&$attempts) {
				return ++$attempts === 2
					? Http::response(['message' => 'file_link_not_found'], 404)
					: Http::response(['id' => (string) Str::uuid(), 'name' => 'a.txt']);
			},
		]);

		app(ArtaFiles::class)->upload($this->tempFile(), ['name' => 'a.txt', 'group' => 'posts']);
		$file = app(ArtaFiles::class)->upload($this->tempFile(), ['name' => 'a.txt', 'group' => 'posts']);

		$this->assertSame('33333333-3333-4333-8333-333333333333', $file->link_id);
		$this->assertSame('33333333-3333-4333-8333-333333333333', ArtaFileGroup::sole()->link_id);
		$this->assertSame(2, ArtaFile::count());
	}

	private function fakeGroupFiles(): void
	{
		Http::fake([
			'files.test/api/v1/upload/save' => function (Request $request) {
				return Http::response(isset($request['files'])
					? ['id' => (string) Str::uuid(), 'link_route' => 'https://files.test/AbCd']
					: ['id' => self::FOLDER]);
			},
			'files.test/api/v1/upload' => fn () => Http::response(['id' => (string) Str::uuid(), 'name' => 'a.txt', 'size' => 5]),
			'files.test/api/v1/links/*' => Http::response(['deleted' => []]),
			'files.test/api/v1/files/*' => Http::response(['id' => 'deleted']),
		]);
	}
}

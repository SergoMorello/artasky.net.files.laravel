# artaskynet/files

Upload files to [ARTA SKYnet Files](https://files.artasky.net) from a Laravel backend and attach them to any Eloquent model.

The package:

- uploads a file to Files with the site's service key: up to 50 MB in one multipart request, larger files in chunks;
- creates a share link for every uploaded file in Files (Files deletes files without a link after two hours), or, with a
  group, puts the file straight into the group's folder in Files in the same request;
- stores the Files UUID, extension and upload metadata in its own `arta_files` table, including the share link ID and URL;
- attaches records to any model through the `HasArtaFiles` trait, in integer collections defined by model constants (`avatar`, `gallery`, …);
- serializes each record with `url` and `content_url`, built from the addresses Files gives in its settings
  (for example a separate content host, `https://content.artasky.net/download/{id}.{extension}`), or from
  `ARTAFILES_URL` until it has them: `https://files.artasky.net/download/{id}.{extension}`;
- keeps Files' settings (addresses, upload limits, the key owner's plan and settings) in the site's cache and fetches
  them again on `php artisan optimize` (see [Files settings](#files-settings));
- registers routes to upload through the backend, list a model's files and delete a file;
- deletes the file in Files when its record is deleted — with the model, on replace/sync or by pruning
  (queued job, after commit);
- prunes uploads never attached to a model;
- reconciles each group's folder in Files with `arta_files` on request (`artafiles:sync-groups`).

## Requirements

- PHP 8.2+, Laravel 11.27–12
- A queue worker (remote deletion runs as a job)
- A service key. For a company site, ask a Files admin for an **API client** (`/admin/clients`) and a key issued to
  it: the site's files then belong to the client and count against the client's plan, not a person's account.
  A key from a user's **API keys** page also works and acts as that user. Give the key these routes:
  - `GET api/v1/config` (Files settings: file addresses, upload limits, the owner's settings)
  - `POST api/v1/upload` (upload files)
  - `POST api/v1/upload/save` (create a link)
  - `DELETE api/v1/files/{file_id}` (delete a file)
  - `PUT api/v1/links/{link_id}/files` (reconcile a folder's files), only for `artafiles:sync-groups`
  - `POST api/v1/links/{link_id}/files/move` (move files between folders), only for `moveToGroup()`

## Installation

```bash
composer require artaskynet/files
php artisan migrate
```

```dotenv
ARTAFILES_URL=https://files.artasky.net
ARTAFILES_SERVICE_KEY=sk_...
```

| Variable                    | Default                     | Description                                                     |
|-----------------------------|-----------------------------|-----------------------------------------------------------------|
| `ARTAFILES_URL`             | `https://files.artasky.net` | Files base URL.                                                 |
| `ARTAFILES_DOWNLOAD_PATH`   | `download`                  | What `url` is: `download` — the download address, `content` — the address that opens the file. Any other path: `{url}/{path}/{id}.{extension}`. |
| `ARTAFILES_SERVICE_KEY`     | —                           | Service key (`sk_…`). **Server-side only.**                     |
| `ARTAFILES_TIMEOUT`         | `120`                       | Request timeout, seconds.                                       |
| `ARTAFILES_CONNECT_TIMEOUT` | `10`                        | Connection timeout, seconds.                                    |
| `ARTAFILES_MULTIPART_LIMIT` | 50 MB                       | Files up to this size go in one request; keep ≤ Files' `FILE_MAX_MULTIPART_SIZE`. |
| `ARTAFILES_CHUNK_SIZE`      | 10 MB                       | Chunk size for larger files.                                    |
| `ARTAFILES_ACCESS`          | `0`                         | `0` — anyone with the link may download, `1` — signed-in Files users only. |
| `ARTAFILES_DELETE_REMOTE`   | `true`                      | Delete the file in Files when its record is deleted.            |
| `ARTAFILES_QUEUE`           | default queue               | Queue for the deletion job.                                     |
| `ARTAFILES_MAX_KB`          | 102400                      | Max size for the upload route, KB.                              |
| `ARTAFILES_RATE_LIMIT`      | `60`                        | Requests per minute per user to the package routes.             |
| `ARTAFILES_SYNC_GROUPS`     | `false`                     | Schedule `artafiles:sync-groups` daily.                         |
| `ARTAFILES_SETTINGS_STORE`  | default store               | Cache store for Files settings; shared (redis, database) with several servers. |
| `ARTAFILES_SETTINGS_SCHEDULE` | `true`                    | Fetch Files settings hourly (`artafiles:settings --keep`).      |

On a network error an upload is retried after the pauses in `retry_delays` (1 s, 3 s). Files appends each
chunk to the upload, so a chunk after the first is retried only when the request never reached Files
(DNS, connection or connect-timeout errors). Without `ARTAFILES_SERVICE_KEY` every call throws
`ArtaFilesException('service_key_missing')` before sending anything.

Publish the config to change routes, middleware, table, model or validation:

```bash
php artisan vendor:publish --tag=artafiles-config
```

## Attaching files to a model

```php
use Artaskynet\Files\HasArtaFiles;

class Post extends Model
{
    use HasArtaFiles;

    public const FILE_GALLERY = 1;
    public const FILE_DOCUMENTS = 2;
    public const FILE_COVER = 3;

    // Optional: one file of a collection as a relation, for eager loading.
    public function cover(): MorphOne
    {
        return $this->artaFileOne(self::FILE_COVER);
    }
}
```

Files are ordered by `sort`, then by id, so `artaFile()` and `artaFileOne()` return the same first file.
On PostgreSQL `artaFileOne()` is a plain ordered relation (there is no `MIN()` for `uuid`), so eager loading
reads the whole collection of each model.

With `Relation::enforceMorphMap()` the model must be in the morph map.
Define collection constants on each model. Values are local to that model.
The default collection is `0` when the argument is omitted.

```php
// Upload from the backend and attach.
$post->addArtaFile($request->file('photo'), Post::FILE_GALLERY);
$post->addArtaFile(storage_path('app/report.pdf'), Post::FILE_DOCUMENTS, ['name' => 'Отчёт.pdf']);

// Attach files uploaded earlier through the package route (ids from the request).
// Only unattached files uploaded by the current user are taken.
$post->attachArtaFiles($request->input('files', []), Post::FILE_GALLERY);

// Keep exactly these files, in this order; the rest are deleted (in Files too).
$post->syncArtaFiles($request->input('files', []), Post::FILE_GALLERY);

// One file per collection: replaces the previous one, null clears it.
$post->setArtaFile($request->input('cover_id'), Post::FILE_COVER);

$post->artaFiles;                         // all files
$posts = Post::with('artaFiles')->get();  // eager load files for a list of models
$post->artaFilesIn(Post::FILE_GALLERY)->get(); // one collection
$post->artaFile(Post::FILE_COVER);             // first file of a collection or null
$post->detachArtaFile($fileId);       // delete one file (in Files too)
ArtaFile::urlFor($id, 'jpg');         // address of a file by id and extension
$post->clearArtaFiles(Post::FILE_GALLERY);
```

Each record serializes as:

```json
{
  "id": "9b3c0e2a-…",
  "extension": "jpg",
  "name": "photo.jpg",
  "mime_type": "image/jpeg",
  "size": 3145728,
  "thumbhash": "4/cZB5o4aHh/h4eAiId3eIdw",
  "downloads_count": 0,
  "is_downloadable": true,
  "access": 0,
  "link_id": "4c44a865-…",
  "link_route": "https://files.artasky.net/AbCd",
  "collection": 1,
  "sort": 0,
  "created_at": "…",
  "updated_at": "…",
  "url": "https://files.artasky.net/download/9b3c0e2a-….jpg",
  "route": "https://files.artasky.net/download/9b3c0e2a-….jpg",
  "content_url": "https://files.artasky.net/content/9b3c0e2a-…"
}
```

The extension comes from the file name, or from the MIME type when the name has none.
Use `$file->contentUrl(320)` for a resized preview when `thumbhash` is present.
The relation and JSON responses read metadata from the local database. Fields such as `downloads_count`
and `access` reflect the file at upload time. Files enforces access using both the file and its share link.
Before upgrading, map any existing collection names in your app's `config/artafiles.php`.
Use the stored `fileable_type` as the key (a morph-map alias, or the full class name), and `''` for unattached files.
For example, `'legacy_collections' => ['post' => ['gallery' => Post::FILE_GALLERY]]`.
The migration converts `default` to `0` and keeps existing integer codes. It reports unmapped names before changing the table.
Then run `php artisan migrate`. Earlier records keep their download URLs and have `null` for metadata
that wasn't stored at upload time.

Deleting the model deletes its files, on the site and in Files (for soft-deleting models, on `forceDelete`).
Files removes the file from its link (a folder in Files) and deletes the link with its last file. A file already gone
(404) counts as deleted.

Without a model, `app(\Artaskynet\Files\ArtaFiles::class)->upload($file, $options)` returns an unattached record.
Errors from Files are thrown as `ArtaFilesException` with the Files error code as the message
(`storage_limit_exceeded`, `file_is_big`, `user_plan_not_found`, …) and `status()`.

## Groups

A group is a folder in Files for a set of the site's files (`posts`, `avatars`, …): one upload request per file
instead of an upload plus a share link, and no share link per file. The package makes the folder on the first upload
to the group (named after the group, without a short link or an archive, `access` from that upload) and keeps its ID
in `arta_file_groups`. A folder deleted in Files is made again on the next upload.

The group is given with each upload, in the `group` option; without it the file gets its own share link as before.
There is no default group.

```php
app(ArtaFiles::class)->upload($file, ['group' => 'posts']);
$post->addArtaFile($request->file('photo'), Post::FILE_GALLERY, ['group' => 'posts']);
$user->setArtaFile($request->file('avatar'), User::FILE_AVATAR, options: ['group' => 'avatars']);
```

The package route (`POST {prefix}/upload`) uploads without a group. When the model is not known at upload time
(a browser upload before the form is saved), upload the draft into a drafts group from your own route and move it
into the model's group once it is saved:

```php
$draft = app(ArtaFiles::class)->upload($file, ['group' => 'drafts']);
// …after the record is saved:
app(ArtaFiles::class)->moveToGroup($user->avatarFile, 'avatars');
```

`moveToGroup()` moves the file into the group's folder in Files (one request) and updates `group` and `link_id`;
a file without a group has its own link and cannot be moved (`file_not_in_group`). A group's file keeps its group (`group`, `link_id`) when
attached to a model. Deleting its record deletes the file from the folder and keeps the folder (`keep_link`).

`php artisan artafiles:sync-groups [group…] [--minutes=60]` sends each group's IDs from `arta_files` to Files, which
deletes the folder's files missing from the list (records deleted without model events, failed remote deletions).
Files uploaded in the last `--minutes` are kept, since their record may not be saved yet. `ARTAFILES_SYNC_GROUPS=true`
schedules it daily at 04:00. Turn it on only where `arta_files` is complete: a site with an empty or another database
and the same key would delete the groups' files.

## Routes

Under `api/v1/artafiles` with the `api`, `auth:sanctum` and `throttle:artafiles` middleware (configurable).
The `artafiles` rate limiter allows `ARTAFILES_RATE_LIMIT` requests a minute per user; define your own
`RateLimiter::for('artafiles', …)` in a service provider to replace it. A published config from an older
version keeps its own `routes.middleware`: add `throttle:artafiles` there.

| Method   | Path                         | Description |
|----------|------------------------------|-------------|
| `POST`   | `/upload`                    | Multipart field `file` (and optional `name`). Uploads through the backend and returns an unattached record. Send its `id` with the model's form and attach it on the server. |
| `GET`    | `/{type}/{id}?collection=1`  | Files of a model. `type` is the morph map alias, the model must use `HasArtaFiles`, and the user needs the `view` ability on it (no policy means denied). |
| `DELETE` | `/{id}`                      | Deletes a record: an unattached one by its uploader, an attached one with the `update` ability on its model. |

## Browser upload

Use the npm package [`artaskynet.files`](https://www.npmjs.com/package/artaskynet.files). It talks to the routes above and provides:

- progress and cancelling for each upload;
- an upload queue with retries and size and type checks;
- readable error messages;
- a React hook (`artaskynet.files/react`).

```ts
import { createArtaFilesClient } from 'artaskynet.files';

const files = createArtaFilesClient();             // or { token }, { uploadUrl: '/images/upload' }, …
const { id } = await files.upload(file, { onProgress: ({ percent }) => setProgress(percent) });
```

`browser/upload.ts` in this Composer package is kept for sites that already import it from
`vendor/artaskynet/files/browser/upload`. New code should use the npm package.

Send the returned `id` in the model's form. In the authorized save action, attach it with
`attachArtaFiles()` or `setArtaFile()`. A session-authenticated app can point the module
at its own upload route, pass its CSRF header and use `ArtaFiles::upload()` after applying
its own file validation.

## Files settings

Files tells each key its settings at `GET api/v1/config`: where files are served (`urls.file`, `urls.preview`,
`urls.download`, which may be a separate content host), upload limits and, under `owner`, the plan and settings of the
key's owner. The package keeps them in the site's cache and never asks Files while serving a page:

- `php artisan optimize` runs `artafiles:settings`: it drops the cached settings and fetches them with the service key.
  If Files does not answer or the key lacks the route, the cache stays empty and the command reports why;
- `php artisan optimize:clear` runs `artafiles:settings-clear`;
- the scheduler runs `artafiles:settings --keep` hourly: a failed fetch keeps the settings already cached.

Until settings are cached, addresses are built from `ARTAFILES_URL` as before; Files keeps serving those paths.
Uploads go in one request only up to the smaller of `ARTAFILES_MULTIPART_LIMIT` and Files' `upload.max_multipart_size`,
and chunks are never larger than Files takes.

Read a setting in the app:

```php
use Artaskynet\Files\ArtaFilesSettings;

$settings = app(ArtaFilesSettings::class);
$settings->get('owner.plan.storage_limit');    // null until fetched
$settings->get('previews.image_sizes', []);
$settings->fileUrl($id, size: 512);             // preview address
```

## Pruning

Uploads never attached to a model are deleted after `prune.after_hours` (24) by `artafiles:prune`, which the
package schedules hourly with `onOneServer()`. The Laravel scheduler (`schedule:run`/`schedule:work`) must be running;
with several scheduler servers they need a shared cache store with atomic locks (redis, database, memcached).

The deletion job retries network errors, 429 and 5xx answers. Other refusals from Files (403, 409, …) fail it
at once: they land in `failed_jobs` without retries.

## Tests

```bash
composer install
composer test
```

# artaskynet/files

Upload files to [ARTA SKYnet Files](https://files.artasky.net) from a Laravel backend and attach them to any Eloquent model.

The package:

- uploads a file to Files with the site's service key: up to 50 MB in one multipart request, larger files in chunks;
- creates a share link for every uploaded file in Files (Files deletes files without a link after a day and serves a file
  only through an active link); the site does not store the link;
- stores only the Files file id (as the record's primary key) and its extension in its own `arta_files` table;
- attaches records to any model through the `HasArtaFiles` trait, in named collections (`avatar`, `gallery`, …);
- serializes each record with `url`, built from the Files address, the download path, the id and the extension:
  `https://files.artasky.net/download/{id}.{extension}`;
- registers routes to upload through the backend, list a model's files and delete a file;
- deletes the file in Files when its record is deleted — with the model, on replace/sync or by pruning
  (queued job, after commit);
- prunes uploads never attached to a model.

## Requirements

- PHP 8.1+, Laravel 10–12
- A queue worker (remote deletion runs as a job)
- A service key from the **API keys** page in Files. The key acts as its owner: all files of the site are stored
  in that account and count against its plan. Give the key these routes:
  - `POST api/v1/upload` (upload files)
  - `POST api/v1/upload/save` (create a link)
  - `DELETE api/v1/files/{file_id}` (delete a file)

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
| `ARTAFILES_DOWNLOAD_PATH`   | `download`                  | Path Files serves a file at: `{url}/{path}/{id}.{extension}`.   |
| `ARTAFILES_SERVICE_KEY`     | —                           | Service key (`sk_…`). **Server-side only.**                     |
| `ARTAFILES_TIMEOUT`         | `120`                       | Request timeout, seconds.                                       |
| `ARTAFILES_MULTIPART_LIMIT` | 50 MB                       | Files up to this size go in one request; keep ≤ Files' `FILE_MAX_MULTIPART_SIZE`. |
| `ARTAFILES_CHUNK_SIZE`      | 10 MB                       | Chunk size for larger files.                                    |
| `ARTAFILES_ACCESS`          | `0`                         | `0` — anyone with the link may download, `1` — signed-in Files users only. |
| `ARTAFILES_DELETE_REMOTE`   | `true`                      | Delete the file in Files when its record is deleted.            |
| `ARTAFILES_QUEUE`           | default queue               | Queue for the deletion job.                                     |
| `ARTAFILES_MAX_KB`          | 102400                      | Max size for the upload route, KB.                              |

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

    // Optional: one file of a collection as a relation, for eager loading.
    public function cover(): MorphOne
    {
        return $this->artaFileOne('cover');
    }
}
```

With `Relation::enforceMorphMap()` the model must be in the morph map.

```php
// Upload from the backend and attach.
$post->addArtaFile($request->file('photo'), 'gallery');
$post->addArtaFile(storage_path('app/report.pdf'), 'documents', ['name' => 'Отчёт.pdf']);

// Attach files uploaded earlier through the package route (ids from the request).
// Only unattached files uploaded by the current user are taken.
$post->attachArtaFiles($request->input('files', []), 'gallery');

// Keep exactly these files, in this order; the rest are deleted (in Files too).
$post->syncArtaFiles($request->input('files', []), 'gallery');

// One file per collection: replaces the previous one, null clears it.
$user->setArtaFile($request->input('avatar_id'), 'avatar');

$post->artaFiles;                     // all files
$post->artaFilesIn('gallery')->get(); // one collection
$post->artaFile('cover');             // first file of a collection or null
$post->detachArtaFile($fileId);       // delete one file (in Files too)
ArtaFile::urlFor($id, 'jpg');         // address of a file by id and extension
$post->clearArtaFiles('gallery');
```

Each record serializes as:

```json
{
  "id": "9b3c0e2a-…",
  "extension": "jpg",
  "collection": "gallery",
  "sort": 0,
  "created_at": "…",
  "updated_at": "…",
  "url": "https://files.artasky.net/download/9b3c0e2a-….jpg"
}
```

The extension comes from the file name, or from the MIME type when the name has none.

Deleting the model deletes its files, on the site and in Files (for soft-deleting models, on `forceDelete`).
Files deletes a file together with its link; a file that shares a link with other files is refused (409) and the
job fails after its retries, leaving the file in place. A file already gone (404) counts as deleted.

Without a model, `app(\Artaskynet\Files\ArtaFiles::class)->upload($file, $options)` returns an unattached record.
Errors from Files are thrown as `ArtaFilesException` with the Files error code as the message
(`storage_limit_exceeded`, `file_is_big`, `user_plan_not_found`, …) and `status()`.

## Routes

Under `api/v1/artafiles` with the `api` and `auth:sanctum` middleware (configurable):

| Method   | Path                         | Description |
|----------|------------------------------|-------------|
| `POST`   | `/upload`                    | Multipart field `file` (and optional `name`). Uploads through the backend and returns an unattached record. Send its `id` with the model's form and attach it on the server. |
| `GET`    | `/{type}/{id}?collection=…`  | Files of a model. `type` is the morph map alias, the model must use `HasArtaFiles`, and the user needs the `view` ability on it (no policy means denied). |
| `DELETE` | `/{id}`                      | Deletes a record: an unattached one by its uploader, an attached one with the `update` ability on its model. |

## Pruning

Uploads never attached to a model are deleted after `prune.after_hours` (24) by `artafiles:prune`, which the
package schedules hourly. The Laravel scheduler (`schedule:run`/`schedule:work`) must be running.

## Tests

```bash
composer install
composer test
```

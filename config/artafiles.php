<?php

return [

	// Адрес ARTA SKYnet Files.
	'url' => env('ARTAFILES_URL', 'https://files.artasky.net'),

	// Путь, по которому Files отдаёт файл: {url}/{download_path}/{id}.{расширение}.
	'download_path' => env('ARTAFILES_DOWNLOAD_PATH', 'download'),

	// Сервисный ключ (sk_…) со страницы «API-ключи» в Files, только для сервера. Ключ действует от имени
	// своего владельца: все файлы сайта лежат в его хранилище и занимают его квоту. Ключу нужны маршруты
	// «Загрузка файлов» (POST api/v1/upload), «Создание ссылки» (POST api/v1/upload/save)
	// и «Удаление файла» (DELETE api/v1/files/{file_id}).
	'service_key' => env('ARTAFILES_SERVICE_KEY'),

	'timeout' => (int) env('ARTAFILES_TIMEOUT', 120),

	// Файлы до этого размера уходят одним multipart-запросом, крупнее — чанками.
	// Не больше FILE_MAX_MULTIPART_SIZE на стороне Files (по умолчанию 50 МБ).
	'multipart_limit' => (int) env('ARTAFILES_MULTIPART_LIMIT', 50 * 1024 * 1024),
	'chunk_size' => (int) env('ARTAFILES_CHUNK_SIZE', 10 * 1024 * 1024),

	// Доступ к скачиванию по умолчанию: 0 — всем по ссылке, 1 — только вошедшим в Files.
	'access' => (int) env('ARTAFILES_ACCESS', 0),

	// Таблица и модель записей о файлах. Модель можно заменить наследником ArtaFile
	// (например, чтобы добавить свои трейты сериализации).
	'table' => 'arta_files',
	'model' => \Artaskynet\Files\Models\ArtaFile::class,

	// Удалять файл в Files, когда удаляется запись о нём (задачей в очереди после коммита).
	'delete_remote' => env('ARTAFILES_DELETE_REMOTE', true),
	'queue' => env('ARTAFILES_QUEUE'),

	// Маршруты пакета: загрузка с фронтенда через бекенд, файлы модели, удаление.
	'routes' => [
		'enabled' => true,
		'prefix' => 'api/v1/artafiles',
		'middleware' => ['api', 'auth:sanctum'],
	],

	// Правила для файла, загружаемого через маршрут пакета.
	'validation' => [
		// Максимальный размер в килобайтах.
		'max' => (int) env('ARTAFILES_MAX_KB', 100 * 1024),
		// Допустимые расширения (правило mimes), пустой массив — любые.
		'mimes' => [],
	],

	// Загрузки, так и не привязанные к модели, удаляются командой artafiles:prune
	// (пакет ставит её в расписание раз в час).
	'prune' => [
		'enabled' => true,
		'after_hours' => 24,
	],

];

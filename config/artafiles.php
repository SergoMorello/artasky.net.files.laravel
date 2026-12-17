<?php

return [

	// Адрес ARTA SKYnet Files.
	'url' => env('ARTAFILES_URL', 'https://files.artasky.net'),

	// Что пакет отдаёт как `url` файла: download — скачивание, content — просмотр. Адреса берутся из настроек
	// Files (см. settings), пока их нет — {url}/{download_path}/{id}.{расширение}.
	'download_path' => env('ARTAFILES_DOWNLOAD_PATH', 'download'),

	// Настройки Files (GET /api/v1/config): адреса файлов (в т. ч. отдельный домен контента), лимиты загрузки,
	// настройки владельца ключа. Ключу нужен маршрут «Настройки Files». Пакет держит их в кеше сайта и запрашивает
	// командой artafiles:settings: её запускает `php artisan optimize` и расписание (каждый час, если schedule).
	'settings' => [
		// Хранилище кеша; null — по умолчанию. При нескольких серверах — общее (redis, database).
		'store' => env('ARTAFILES_SETTINGS_STORE'),
		'schedule' => (bool) env('ARTAFILES_SETTINGS_SCHEDULE', true),
		'connect_timeout' => 5,
		'timeout' => 15,
	],

	// Сервисный ключ (sk_…), только для сервера. Для сайта компании — ключ API-клиента (выдаёт администратор
	// Files в /admin/clients): файлы сайта лежат в хранилище клиента и занимают его квоту. Ключ со страницы
	// «API-ключи» пользователя тоже подходит и действует от имени этого пользователя. Ключу нужны маршруты
	// «Загрузка файлов» (POST api/v1/upload), «Создание ссылки» (POST api/v1/upload/save)
	// и «Удаление файла» (DELETE api/v1/files/{file_id}); для сверки групп ещё
	// «Сверка файлов папки» (PUT api/v1/links/{link_id}/files).
	'service_key' => env('ARTAFILES_SERVICE_KEY'),

	'timeout' => (int) env('ARTAFILES_TIMEOUT', 120),
	'connect_timeout' => (int) env('ARTAFILES_CONNECT_TIMEOUT', 10),

	// Паузы перед повторами загрузки при сетевой ошибке, мс: сколько пауз, столько повторов.
	'retry_delays' => [1000, 3000],

	// Файлы до этого размера уходят одним multipart-запросом, крупнее — чанками.
	// Не больше FILE_MAX_MULTIPART_SIZE на стороне Files (по умолчанию 50 МБ).
	'multipart_limit' => (int) env('ARTAFILES_MULTIPART_LIMIT', 50 * 1024 * 1024),
	'chunk_size' => (int) env('ARTAFILES_CHUNK_SIZE', 10 * 1024 * 1024),

	// Доступ к скачиванию по умолчанию: 0 — всем по ссылке, 1 — только вошедшим в Files.
	'access' => (int) env('ARTAFILES_ACCESS', 0),

	// Таблица групп (ключ группы => id папки в Files). Группу файла указывают при загрузке опцией
	// `group`: файл одним запросом ложится в папку группы. Без неё у каждого файла своя ссылка.
	'group_table' => 'arta_file_groups',

	'groups' => [
		// Раз в сутки сверять папки групп с arta_files (artafiles:sync-groups): файлы в папке, которых нет
		// в arta_files, удаляются в Files. Включайте только там, где arta_files полная: сайт с пустой
		// или чужой базой и тем же ключом удалит файлы групп.
		'sync' => (bool) env('ARTAFILES_SYNC_GROUPS', false),
	],

	// Таблица и модель записей о файлах. Модель можно заменить наследником ArtaFile
	// (например, чтобы добавить свои трейты сериализации).
	'table' => 'arta_files',
	'model' => \Artaskynet\Files\Models\ArtaFile::class,

	// Для миграции: [алиас модели => [старое имя => int-константа модели]].
	// Ключ '' соответствует файлам без привязки к модели.
	'legacy_collections' => [],

	// Удалять файл в Files, когда удаляется запись о нём (задачей в очереди после коммита).
	'delete_remote' => env('ARTAFILES_DELETE_REMOTE', true),
	'queue' => env('ARTAFILES_QUEUE'),

	// Маршруты пакета: загрузка с фронтенда через бекенд, файлы модели, удаление.
	'routes' => [
		'enabled' => true,
		'prefix' => 'api/v1/artafiles',
		'middleware' => ['api', 'auth:sanctum', 'throttle:artafiles'],
		// Лимит запросов к маршрутам пакета в минуту на пользователя (лимитер artafiles).
		// Если приложение определит свой RateLimiter::for('artafiles'), используется он.
		'per_minute' => (int) env('ARTAFILES_RATE_LIMIT', 60),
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

<?php

namespace Artaskynet\Files\Http;

use Artaskynet\Files\ArtaFiles;
use Artaskynet\Files\Exceptions\ArtaFilesException;
use Artaskynet\Files\HasArtaFiles;
use Artaskynet\Files\Models\ArtaFile;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;

class ArtaFileController extends Controller
{
	/**
	 * Загрузка с фронтенда: файл уходит в Files через бекенд, ответ — непривязанная запись ArtaFile.
	 * Её id фронтенд передаёт в форму модели, а бекенд привязывает через attachArtaFiles / setArtaFile.
	 */
	public function upload(Request $request, ArtaFiles $files): ArtaFile
	{
		$rules = ['required', 'file', 'max:'.(int) config('artafiles.validation.max')];

		if ($mimes = config('artafiles.validation.mimes')) {
			$rules[] = 'mimes:'.implode(',', $mimes);
		}

		$params = $request->validate([
			'file' => $rules,
			'name' => 'nullable|string|max:255',
		]);

		try {
			return $files->upload($params['file'], array_filter([
				'name' => $params['name'] ?? null,
				'user_id' => Auth::id(),
			], fn ($value) => $value !== null));
		} catch (ArtaFilesException $e) {
			abort($e->status() >= 400 && $e->status() < 500 ? 422 : 502, $e->getMessage());
		}
	}

	/**
	 * Файлы модели: GET {prefix}/{type}/{id}?collection=1. type — алиас из morph map.
	 * Доступ — по политике модели (view); без политики Gate отказывает.
	 */
	public function index(Request $request, string $type, string $id)
	{
		$model = $this->resolveFileable($type, $id);

		Gate::authorize('view', $model);

		$params = Validator::make($request->query(), ['collection' => 'sometimes|required|integer'])->validate();

		return isset($params['collection'])
			? $model->artaFilesIn((int) $params['collection'])->get()
			: $model->artaFiles()->get();
	}

	/**
	 * Удаление: свою непривязанную загрузку — загрузивший; привязанный файл — тот, кому политика
	 * разрешает update модели.
	 */
	public function destroy(string $id): ArtaFile
	{
		$model = ArtaFiles::model();
		return DB::transaction(function () use ($model, $id) {
			/** @var ArtaFile $file */
			$file = $model::query()->lockForUpdate()->find($id) ?? abort(404, 'file_not_found');

			if ($file->isAttached()) {
				$fileable = $file->fileable ?? abort(404, 'file_not_found');
				Gate::authorize('update', $fileable);
			} elseif ($file->user_id === null || (string) $file->user_id !== (string) Auth::id()) {
				abort(403, 'forbidden');
			}

			$file->delete();

			return $file;
		});
	}

	private function resolveFileable(string $type, string $id): Model
	{
		$class = Relation::getMorphedModel($type);

		// Только модели из morph map и только с трейтом: по URL нельзя подставить произвольный класс.
		if (! $class || ! in_array(HasArtaFiles::class, class_uses_recursive($class), true)) {
			abort(404, 'model_not_found');
		}

		return $class::query()->find($id) ?? abort(404, 'model_not_found');
	}
}

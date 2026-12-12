<?php

use Artaskynet\Files\Http\ArtaFileController;
use Illuminate\Support\Facades\Route;

Route::middleware(config('artafiles.routes.middleware', ['api', 'auth:sanctum', 'throttle:artafiles']))
	->prefix(config('artafiles.routes.prefix', 'api/v1/artafiles'))
	->name('artafiles.')
	->group(function () {
		Route::post('/upload', [ArtaFileController::class, 'upload'])->name('upload');
		Route::delete('/{id}', [ArtaFileController::class, 'destroy'])->whereUuid('id')->name('destroy');
		Route::get('/{type}/{id}', [ArtaFileController::class, 'index'])->name('index');
	});

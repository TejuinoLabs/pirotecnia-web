<?php

use App\Http\Controllers\Panel\EffectBuilderController as Builder;
use App\Http\Controllers\Panel\EffectExportController as Exports;
use App\Http\Controllers\Panel\ShowDesignController as Designer;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:web', 'auth.session'])->prefix('panel/show-designer')->name('shows.')->group(function () {
    Route::get('/', [Designer::class, 'index'])->name('index');
    Route::get('/builder', [Builder::class, 'index'])->name('builder');
    Route::get('/designs/{design}/edit', [Designer::class, 'editor'])->whereNumber('design')->name('editor');
    Route::get('/designs/{design}/presentation', [Designer::class, 'editor'])->whereNumber('design')->name('presentation');
    Route::get('/designs/{design}/thumbnail', [Designer::class, 'thumbnail'])->whereNumber('design')->name('thumbnail');
    Route::prefix('api')->group(function () {
        Route::get('/effects/{effect}/exports', [Exports::class, 'listing'])->whereNumber('effect');
        Route::post('/effects/{effect}/exports', [Exports::class, 'store'])->whereNumber('effect')->middleware('throttle:8,1');
        Route::get('/exports/{export}', [Exports::class, 'show']);
        Route::get('/effect-presets', [Builder::class, 'presets']);
        Route::post('/effect-builder', [Builder::class, 'store'])->middleware('throttle:20,1');
        Route::post('/effects/{effect}/versions', [Builder::class, 'version'])->whereNumber('effect')->middleware('throttle:20,1');
        Route::get('/effects/{effect}/versions', [Builder::class, 'versions'])->whereNumber('effect');
        Route::post('/effects/{effect}/duplicate', [Builder::class, 'duplicate'])->whereNumber('effect');
        Route::put('/effects/{effect}/active', [Builder::class, 'active'])->whereNumber('effect');
        Route::put('/effects/{effect}/favorite', [Builder::class, 'favorite'])->whereNumber('effect');
        Route::get('/context', [Designer::class, 'context']);
        Route::get('/designs', [Designer::class, 'listing']);
        Route::post('/designs', [Designer::class, 'store'])->middleware('throttle:30,1');
        Route::get('/designs/{design}', [Designer::class, 'show'])->whereNumber('design');
        Route::put('/designs/{design}', [Designer::class, 'save'])->whereNumber('design')->middleware('throttle:60,1');
        Route::get('/designs/{design}/versions', [Designer::class, 'versions'])->whereNumber('design');
        Route::post('/designs/{design}/versions/{revision}/restore', [Designer::class, 'restore'])->whereNumber(['design', 'revision']);
        Route::get('/starter-effects', [Designer::class, 'starters']);
        Route::post('/starter-effects/{key}', [Designer::class, 'installStarter'])->where('key', '[a-z0-9-]+')->middleware('throttle:60,1');
        Route::get('/effects', [Designer::class, 'effects']);
        Route::post('/effects', [Designer::class, 'upload'])->middleware('throttle:12,1');
        Route::get('/effects/{effect}', [Designer::class, 'effect'])->whereNumber('effect');
        Route::put('/effects/{effect}', [Designer::class, 'updateEffect'])->whereNumber('effect');
        Route::get('/templates', [Designer::class, 'templates']);
        Route::post('/templates', [Designer::class, 'template'])->middleware('throttle:30,1');
    });
    Route::get('/exports/{export}/download', [Exports::class, 'download'])->name('export.download');
    Route::get('/effects/{effect}/{file}', [Designer::class, 'effectFile'])->whereNumber('effect')->where('file', 'source|thumbnail|pcm|image|original|atlas-[0-9]+')->name('effect.file');
});

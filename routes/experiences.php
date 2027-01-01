<?php

use App\Http\Controllers\Website\ExperienceAdminController as Experiences;
use Illuminate\Support\Facades\Route;

Route::get('/experiencias/medios/{asset}', [Experiences::class, 'publicMedia'])->whereUuid('asset')->name('organizer.experiences.media');
Route::get('/experiencias/videos/{asset}', [Experiences::class, 'video'])->whereUuid('asset')->name('organizer.experiences.video');
Route::get('/experiencias/catalogo.pdf', [Experiences::class, 'pdf'])->middleware('throttle:12,1')->name('organizer.experiences.pdf');
Route::middleware(['auth:web', 'auth.session'])->prefix('panel/organizador/experiencias')->name('organizer.experiences.')->group(function () {
    Route::get('/', [Experiences::class, 'index'])->name('index');
    Route::post('/', [Experiences::class, 'create'])->name('create');
    Route::get('/configuracion', [Experiences::class, 'configuration'])->name('configuration');
    Route::post('/configuracion', [Experiences::class, 'saveConfiguration'])->name('configuration.save');
    Route::get('/{package}/editar', [Experiences::class, 'edit'])->whereNumber('package')->name('edit');
    Route::post('/{package}/vincular', [Experiences::class, 'relink'])->whereNumber('package')->name('relink');
    Route::post('/{package}/editar', [Experiences::class, 'save'])->whereNumber('package')->name('save');
    Route::post('/{package}/vista-previa', [Experiences::class, 'livePreview'])->whereNumber('package')->name('preview.live');
    Route::get('/{package}/vista-previa', [Experiences::class, 'preview'])->whereNumber('package')->name('preview');
    Route::post('/{profile}/estado', [Experiences::class, 'state'])->whereNumber('profile')->name('state');
});

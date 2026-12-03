<?php

use App\Http\Controllers\API\IntelligentInventoryController as Capture;
use Illuminate\Support\Facades\Route;

return function (string $auth, string $prefix = '') {
    Route::middleware([$auth, 'throttle:60,1'])->prefix($prefix.'/inventory-captures')->group(function () {
        Route::get('/', [Capture::class, 'index']);
        Route::post('/', [Capture::class, 'store']);
        Route::get('/context', [Capture::class, 'context']);
        Route::post('/incidents/{incident}/resolve', [Capture::class, 'resolveIncident'])->whereNumber('incident');
        Route::post('/{draft}/incidents', [Capture::class, 'incident'])->whereNumber('draft');
        Route::post('/aliases', [Capture::class, 'alias']);
        Route::post('/assets', [Capture::class, 'asset']);
        Route::get('/evidence/{evidence}', [Capture::class, 'evidence'])->whereNumber('evidence');
        Route::get('/{draft}', [Capture::class, 'show'])->whereNumber('draft');
        Route::put('/{draft}', [Capture::class, 'update'])->whereNumber('draft');
        Route::post('/{draft}/process', [Capture::class, 'process'])->middleware('throttle:10,1')->whereNumber('draft');
        Route::post('/{draft}/evidence', [Capture::class, 'upload'])->whereNumber('draft');
        Route::post('/{draft}/confirm', [Capture::class, 'confirm'])->whereNumber('draft');
        Route::post('/{draft}/correction', [Capture::class, 'correction'])->whereNumber('draft');
        Route::post('/{draft}/compensate', [Capture::class, 'compensate'])->whereNumber('draft');
        Route::post('/{draft}/cancel', [Capture::class, 'cancel'])->whereNumber('draft');
    });
};

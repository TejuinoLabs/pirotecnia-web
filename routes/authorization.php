<?php

use App\Http\Controllers\API\AuthorizationController as C;
use Illuminate\Support\Facades\Route;

return function (string $auth, string $prefix = '') {
    Route::middleware([$auth, 'throttle:90,1'])->prefix($prefix.'/authorization')->group(function () {
        Route::get('/role-options', [C::class, 'roleOptions']);
        Route::get('/', [C::class, 'index']);
        Route::post('/users', [C::class, 'user']);
        Route::put('/users/{user}', [C::class, 'user'])->whereNumber('user');
        Route::post('/roles', [C::class, 'role']);
        Route::put('/roles/{role}', [C::class, 'role'])->whereNumber('role');
    });
};

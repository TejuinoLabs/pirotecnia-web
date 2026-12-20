<?php

use App\Http\Controllers\API\AuthorizationController as C;
use Illuminate\Support\Facades\Route;

return function (string $auth, string $prefix = '') {
    Route::middleware([$auth, 'throttle:90,1'])->prefix($prefix.'/authorization')->group(function () {
        Route::post('/context', [C::class, 'context']);
        Route::post('/access/preview', [C::class, 'previewNewAccess']);
        Route::post('/access', [C::class, 'saveNewAccess']);
        Route::post('/users/{user}/access/preview', [C::class, 'previewAccess'])->whereNumber('user');
        Route::put('/users/{user}/access', [C::class, 'saveAccess'])->whereNumber('user');
        Route::get('/users/{user}', [C::class, 'showAccess'])->whereNumber('user');
        Route::post('/users/{user}/revoke-sessions', [C::class, 'revokeSessions'])->whereNumber('user');
        Route::post('/users/{user}/invitations', [C::class, 'invite'])->whereNumber('user');
        Route::delete('/users/{user}/invitations/{invitation}', [C::class, 'revokeInvitation'])->whereNumber('user')->whereUuid('invitation');
        Route::post('/consolidation/preview', [C::class, 'consolidation']);
        Route::post('/users/{user}/assignments', [C::class, 'grantAssignment'])->whereNumber('user');
        Route::post('/users/{user}/activate-scoped', [C::class, 'activateScoped'])->whereNumber('user');
        Route::delete('/users/{user}/assignments/{kind}/{assignment}', [C::class, 'revokeAssignment'])->whereNumber('user')->whereIn('kind', ['role', 'permission'])->whereNumber('assignment');
        Route::get('/role-options', [C::class, 'roleOptions']);
        Route::get('/', [C::class, 'index']);
        Route::post('/users', [C::class, 'user']);
        Route::put('/users/{user}', [C::class, 'user'])->whereNumber('user');
        Route::post('/roles', [C::class, 'role']);
        Route::put('/roles/{role}', [C::class, 'role'])->whereNumber('role');
    });
};

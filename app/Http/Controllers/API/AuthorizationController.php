<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\Role;
use App\Models\User;
use App\Services\Authorization\AuthorizationAdmin;
use App\Services\Authorization\AuthorizationService;
use App\Services\Authorization\PermissionCatalog;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AuthorizationController extends Controller
{
    public function roleOptions(Request $r)
    {
        app(AuthorizationService::class)->authorize($r->user(), 'permissions.assign');

        return ['data' => Role::where('active', true)->where('name', '!=', 'root')->orderBy('name')->get(['id', 'name'])];
    }

    public function me(Request $r)
    {
        return ['data' => app(AuthorizationService::class)->contract($r->user())];
    }

    public function index(Request $r)
    {
        $auth = app(AuthorizationService::class);
        abort_unless($auth->allows($r->user(), 'users.view') || $auth->allows($r->user(), 'roles.view'), 403);
        $r->validate(['q' => ['nullable', 'string', 'max:255'], 'page' => ['nullable', 'integer', 'min:1']]);

        return ['data' => ['permissions' => array_values(PermissionCatalog::all()), 'can_assign' => $auth->allows($r->user(), 'permissions.assign'), 'can_manage_roles' => $auth->allows($r->user(), 'roles.manage'), 'can_create_users' => $auth->allows($r->user(), 'users.create'),
            'can_update_users' => $auth->allows($r->user(), 'users.update'), 'users' => $auth->allows($r->user(), 'users.view') ? User::when($r->filled('q'), fn ($q) => $q->where('name', 'like', '%'.$r->input('q').'%'))->orderBy('name')->paginate(30, ['id', 'name', 'email', 'phone', 'role_id', 'status'])->through(fn ($u) => (array) $u->toArray() + ['role_ids' => $auth->roles($u)->pluck('id')->all(), 'effective_permissions' => $auth->effective($u), 'permissions' => DB::table('inventory_permissions')->where('user_id', $u->id)->pluck('permission')->all(), 'denials' => DB::table('user_permission_denials')->where('user_id', $u->id)->pluck('permission')->all(), 'scopes' => DB::table('authorization_scopes')->where('user_id', $u->id)->get(), 'employee_id' => DB::table('employees')->where('user_id', $u->id)->value('id')]) : null,
            'roles' => Role::orderBy('id')->get()->map(fn ($role) => $role->toArray() + ['permissions' => $role->permissions_configured ? DB::table('role_permissions')->where('role_id', $role->id)->pluck('permission')->all() : PermissionCatalog::defaults($role->name), 'users_count' => User::where('role_id', $role->id)->orWhereIn('id', DB::table('user_role')->where('role_id', $role->id)->select('user_id'))->count()]),
            'employees' => $auth->allows($r->user(), 'users.update') ? DB::table('employees')->orderBy('name')->get(['id', 'name', 'user_id']) : [],
            'locations' => $auth->allows($r->user(), 'permissions.assign') ? DB::table('inventory_locations')->where('active', true)->get(['id', 'name', 'type']) : [],
            'history' => $auth->allows($r->user(), 'audit.view') ? DB::table('inventory_audits')->where('action', 'like', 'authorization_%')->latest('id')->paginate(30) : null]];
    }

    public function user(Request $r, ?int $user = null)
    {
        return ['data' => app(AuthorizationAdmin::class)->user($r->user(), $r->all(), $user)];
    }

    public function role(Request $r, ?int $role = null)
    {
        return ['data' => app(AuthorizationAdmin::class)->role($r->user(), $r->all(), $role)];
    }
}

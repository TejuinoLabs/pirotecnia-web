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
        return response()->json(['data' => app(AuthorizationService::class)->contract($r->user())])->header('Cache-Control', 'private, no-store');
    }

    public function context(Request $r)
    {
        $data = $r->validate(['context' => ['required', 'string', 'max:100'], 'return_to' => ['nullable', 'string', 'max:2048']]);
        $destination = $data['return_to'] ?? '/workspace';
        $parts = parse_url($destination);
        $path = $parts ? rawurldecode($parts['path'] ?? '') : '';
        abort_unless($parts && ! isset($parts['scheme']) && ! isset($parts['host']) && ! preg_match('/[\\\\\x00-\x1f\x7f]/', $path) && preg_match('#^/(?:workspace|mi-cuenta|commercial|cashier|inventory|panel/inventories|panel/events|events/[0-9]+/(?:preparation|technician-sheet))(?:[/?]|$)#D', $path), 422, 'El destino de navegación no es válido.');
        $context = app(\App\Services\Authorization\NavigationContext::class)->select($r->user(), $data['context']);
        if ($r->hasSession()) {
            $r->session()->put('access_context.'.$r->user()->id, $context['id']);
        }

        return $r->expectsJson() ? response()->json(['data' => $context])->header('Cache-Control', 'private, no-store') : redirect($destination);
    }

    public function index(Request $r)
    {
        $auth = app(AuthorizationService::class);
        $actor = $r->user();
        abort_unless($auth->allows($actor, 'users.view') || $auth->allows($actor, 'roles.view'), 403);
        $r->validate(['q' => ['nullable', 'string', 'max:255'], 'page' => ['nullable', 'integer', 'min:1'], 'status' => ['nullable', 'in:active,inactive']]);
        abort_unless(\Illuminate\Support\Facades\Schema::hasTable('access_invitations'), 503, 'Aplica las migraciones de accesos antes de usar este editor. Las cuentas actuales conservan su autorización.');
        $canUpdate = $auth->allows($actor, 'users.update');
        $canLink = $canUpdate && $auth->allows($actor, 'settings.manage') && $auth->allows($actor, 'customers.manage');
        $scoped = $auth->scoped($actor) ? collect(app(\App\Services\Authorization\AssignmentResolver::class)->assignments($actor)) : collect();
        $locations = DB::table('inventory_locations')->where('active', true);
        if (! $auth->allows($actor, 'inventory.view') && ! $auth->allows($actor, 'sales.record_own')) {
            $locations->whereIn('id', $scoped->filter(fn ($e) => in_array($e['assignment']->scope_type, ['warehouse', 'sale_location']))->map(fn ($e) => $e['assignment']->scope_id));
        }
        $events = DB::table('events');
        if (! $auth->allows($actor, 'events.view')) {
            $events->whereIn('id', $scoped->filter(fn ($e) => $e['assignment']->scope_type === 'event')->map(fn ($e) => $e['assignment']->scope_id));
        }
        $accounts = app(\App\Services\Commercial\CommercialAccess::class)->accounts($actor);

        return ['data' => [
            'permissions' => array_values(PermissionCatalog::all()), 'is_root' => $auth->isRoot($actor), 'can_assign' => $auth->allows($actor, 'permissions.assign'),
            'can_manage_roles' => $auth->allows($actor, 'roles.manage'), 'can_create_users' => $canUpdate && $auth->allows($actor, 'users.create'),
            'can_update_users' => $canUpdate, 'can_link_customers' => $canLink,
            'users' => $auth->allows($actor, 'users.view') ? User::when($r->filled('q'), fn ($q) => $q->where(fn ($q) => $q->where('name', 'like', '%'.$r->input('q').'%')->orWhere('email', 'like', '%'.$r->input('q').'%')->orWhere('phone', 'like', '%'.$r->input('q').'%')))->when($r->filled('status'), fn ($q) => $q->where('status', $r->input('status')))->orderBy('name')->orderBy('id')->paginate(30)->through(fn ($u) => app(\App\Services\Authorization\UserAccessView::class)->person($u, $actor)) : null,
            'roles' => Role::orderBy('id')->get()->map(fn ($role) => $role->toArray() + [
                'permissions' => $role->permissions_configured ? DB::table('role_permissions')->where('role_id', $role->id)->pluck('permission')->all() : PermissionCatalog::defaults($role->name),
                'grant_permissions' => app(\App\Services\Authorization\AssignmentResolver::class)->rolePermissions($role), 'revision' => app(AuthorizationAdmin::class)->roleRevision($role),
                'users_count' => User::where(fn ($q) => $q->where('role_id', $role->id)->orWhereIn('id', DB::table('user_role')->where('role_id', $role->id)->select('user_id'))->orWhereIn('id', DB::table('authorization_role_assignments')->where('role_id', $role->id)->whereNull('revoked_at')->select('user_id')))->count()]),
            'employees' => $canUpdate ? DB::table('employees')->orderBy('name')->get(['id', 'name', 'user_id', 'email', 'phone']) : [],
            'customers' => $canLink ? DB::table('clients')->where('active', true)->orderBy('name')->get(['id', 'name', 'email', 'phone']) : [],
            'locations' => $canUpdate ? $locations->get(['id', 'name', 'type']) : [],
            'events' => $canUpdate ? $events->orderByDesc('id')->limit(100)->get(['id', 'client_name']) : [],
            'accounts' => $canUpdate ? $accounts->orderBy('name')->get(['id', 'name']) : [],
            'history' => $auth->allows($actor, 'audit.view') ? DB::table('inventory_audits')->where('action', 'like', 'authorization_%')->latest('id')->paginate(30) : null,
        ]];
    }

    public function showAccess(Request $r, User $user)
    {
        app(AuthorizationService::class)->authorize($r->user(), 'users.view');
        $data = app(\App\Services\Authorization\UserAccessView::class)->person($user, $r->user());
        $data['invitations'] = DB::table('access_invitations')->where('user_id', $user->id)->latest()->limit(10)->get(['id', 'expires_at', 'accepted_at', 'revoked_at']);

        return ['data' => $data];
    }

    public function previewNewAccess(Request $r, \App\Services\Authorization\UserAccessEditor $editor)
    {
        return ['data' => $editor->preview($r->user(), null, $r->all())];
    }

    public function saveNewAccess(Request $r, \App\Services\Authorization\UserAccessEditor $editor)
    {
        return ['data' => $editor->save($r->user(), null, $r->all())];
    }

    public function previewAccess(Request $r, User $user, \App\Services\Authorization\UserAccessEditor $editor)
    {
        return ['data' => $editor->preview($r->user(), $user, $r->all())];
    }

    public function saveAccess(Request $r, User $user, \App\Services\Authorization\UserAccessEditor $editor)
    {
        return ['data' => $editor->save($r->user(), $user, $r->all())];
    }

    public function revokeSessions(Request $r, User $user)
    {
        $reason = $r->validate(['reason' => ['required', 'string', 'min:5', 'max:1000']])['reason'];

        return ['data' => DB::transaction(function () use ($r, $user, $reason) {
            DB::table('roles')->orderBy('id')->lockForUpdate()->get();
            $user = User::whereKey($user->id)->lockForUpdate()->firstOrFail();
            app(AuthorizationAdmin::class)->assertCanManage($r->user(), $user);
            $result = app(\App\Services\Authorization\SessionRevocation::class)->revoke($user);
            app(\App\Services\Inventory\AuditService::class)->record($r->user()->id, 'authorization_sessions_revoked', 'user', $user->id, $result + ['reason' => $reason]);

            return $result;
        }, 3)];
    }

    public function invite(Request $r, User $user, \App\Services\Authorization\AccessInvitations $invitations)
    {
        return ['data' => $invitations->issue($r->user(), $user, $r->all())];
    }

    public function revokeInvitation(Request $r, User $user, string $invitation, \App\Services\Authorization\AccessInvitations $invitations)
    {
        $reason = $r->validate(['reason' => ['required', 'string', 'min:5', 'max:1000']])['reason'];
        $invitations->revoke($r->user(), $user, $invitation, $reason);

        return ['data' => ['revoked' => true]];
    }

    public function consolidation(Request $r, \App\Services\Authorization\AccountConsolidationPreview $preview)
    {
        return ['data' => $preview->inspect($r->user(), $r->all())];
    }

    public function user(Request $r, ?int $user = null)
    {
        return ['data' => app(AuthorizationAdmin::class)->user($r->user(), $r->all(), $user)];
    }

    public function role(Request $r, ?int $role = null)
    {
        return ['data' => app(AuthorizationAdmin::class)->role($r->user(), $r->all(), $role)];
    }

    public function grantAssignment(Request $r, User $user, \App\Services\Authorization\AssignmentAdministration $assignments)
    {
        return ['data' => $assignments->grant($r->user(), $user, $r->all())];
    }

    public function activateScoped(Request $r, User $user, \App\Services\Authorization\AssignmentAdministration $assignments)
    {
        $reason = $r->validate(['reason' => ['required', 'string', 'min:5', 'max:1000']])['reason'];

        return ['data' => $assignments->activate($r->user(), $user, $reason)];
    }

    public function revokeAssignment(Request $r, User $user, string $kind, int $assignment, \App\Services\Authorization\AssignmentAdministration $assignments)
    {
        $reason = $r->validate(['reason' => ['required', 'string', 'min:5', 'max:1000']])['reason'];

        return ['data' => $assignments->revoke($r->user(), $user, $kind, $assignment, $reason)];
    }
}

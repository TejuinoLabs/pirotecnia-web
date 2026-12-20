<?php

namespace App\Services\Authorization;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Session/navigation projection only. Domain policies remain the authority. */
class NavigationContext
{
    public function contexts(User $user): array
    {
        $auth = app(AuthorizationService::class);
        $global = $auth->effective($user);
        $contexts = [];
        if ($global) {
            $contexts['global'] = ['id' => 'global', 'label' => 'Panel interno', 'scope_type' => 'global', 'scope_id' => null, 'permissions' => $global, 'capabilities' => []];
        }
        if ($auth->scoped($user)) {
            foreach (app(AssignmentResolver::class)->assignments($user) as $entry) {
                $grant = $entry['assignment'];
                $permissions = $auth->filterPermissions($user, $entry['permissions']);
                if ($grant->scope_type === 'global') {
                    if ($permissions) {
                        $contexts['global'] ??= ['id' => 'global', 'label' => 'Panel interno', 'scope_type' => 'global', 'scope_id' => null, 'permissions' => $global, 'capabilities' => []];
                        $contexts['global']['capabilities'][] = ['permissions' => $permissions, 'limits' => json_decode($grant->limits ?? '{}', true), 'expires_at' => $grant->expires_at, 'scope_type' => $grant->scope_type, 'scope_id' => $grant->scope_id];
                    }

                    continue;
                }
                if (! $permissions) {
                    continue;
                }
                $table = match ($grant->scope_type) {
                    'warehouse', 'sale_location' => 'inventory_locations', 'event' => 'events', 'commercial_account' => 'commercial_accounts', default => null,
                };
                $resource = $table ? DB::table($table)->find($grant->scope_id) : null;
                if (! $resource || (isset($resource->active) && ! $resource->active)) {
                    continue;
                }
                $key = $grant->scope_type.':'.$grant->scope_id;
                $label = $grant->scope_type === 'event' ? 'Evento #'.$grant->scope_id : $resource->name;
                $contexts[$key] ??= ['id' => $key, 'label' => $label, 'scope_type' => $grant->scope_type, 'scope_id' => (int) $grant->scope_id, 'permissions' => [], 'capabilities' => []];
                $contexts[$key]['permissions'] = array_values(array_unique([...$contexts[$key]['permissions'], ...$permissions]));
                // Keep whole grants: display must not imply that limits can be summed.
                $contexts[$key]['capabilities'][] = ['permissions' => $permissions, 'limits' => json_decode($grant->limits ?? '{}', true), 'expires_at' => $grant->expires_at, 'scope_type' => $grant->scope_type, 'scope_id' => $grant->scope_id];
            }
        }
        if (in_array('inventory.view', $global, true)) {
            $scope = app(\App\Services\AuthorizationScopes\WarehouseScope::class);
            $locations = DB::table('inventory_locations')->where('active', true)->whereIn('type', ['warehouse', 'stand'])
                ->when($scope->restricted($user, false), fn ($q) => $q->whereIn('id', $scope->ids($user, false)))->get(['id', 'name']);
            foreach ($locations as $location) {
                $key = 'warehouse:'.$location->id;
                $contexts[$key] ??= ['id' => $key, 'label' => $location->name, 'scope_type' => 'warehouse', 'scope_id' => (int) $location->id, 'permissions' => $global, 'capabilities' => []];
            }
        }
        if (in_array('sales.record_own', $global, true)) {
            foreach (app(\App\Services\Cashier\CashierService::class)->locations($user, false)->get(['id', 'name']) as $location) {
                $key = 'sale_location:'.$location->id;
                $contexts[$key] ??= ['id' => $key, 'label' => 'Venta · '.$location->name, 'scope_type' => 'sale_location', 'scope_id' => (int) $location->id, 'permissions' => $global, 'capabilities' => []];
            }
        }
        $accounts = DB::table('commercial_accounts as a')->join('commercial_members as m', 'm.account_id', '=', 'a.id')->where('m.user_id', $user->id)->where('m.active', true)->where('a.active', true)->get(['a.id', 'a.name']);
        foreach ($accounts as $account) {
            $key = 'commercial_account:'.$account->id;
            $contexts[$key] ??= ['id' => $key, 'label' => $account->name, 'scope_type' => 'commercial_account', 'scope_id' => (int) $account->id, 'permissions' => [], 'capabilities' => []];
        }
        $contexts['personal'] = ['id' => 'personal', 'label' => 'Mi cuenta personal', 'scope_type' => 'personal', 'scope_id' => null, 'permissions' => [], 'capabilities' => []];
        foreach ($contexts as &$context) {
            // Existing flat surfaces are not made contextual implicitly (phases 4/5).
            $permissions = $context['scope_type'] === 'personal' ? [] : ($context['scope_type'] === 'commercial_account' ? [] : $global);
            $context['modules'] = $context['scope_type'] === 'personal' ? [] : ($context['scope_type'] === 'commercial_account' ? [config('authorization.navigation.commercial')] : $auth->modules($user, $permissions));
            if ($context['scope_type'] === 'commercial_account' && ! $accounts->contains(fn ($account) => (int) $account->id === $context['scope_id'])) {
                $context['modules'] = [];
            }
            if (in_array($context['scope_type'], ['warehouse', 'event'], true)) {
                $unbounded = [];
                foreach ($context['capabilities'] as $capability) {
                    if (empty($capability['limits']) || $capability['limits'] === '{}') {
                        $unbounded = array_merge($unbounded, $capability['permissions']);
                    }
                }
                $eventModules = array_filter($auth->modules($user, array_values(array_unique($unbounded))), fn ($module) => in_array($module['id'], ['event-operations', 'events', 'assigned', 'earnings', 'cashier'], true));
                $context['modules'] = array_values(collect([...$context['modules'], ...$eventModules])->unique('id')->all());
            }
            $moduleIds = match ($context['scope_type']) {
                'warehouse' => ['event-operations', 'events', 'assigned', 'earnings', 'inventory', 'capture', 'adjustments', 'equipment'],
                'sale_location' => ['cashier'], 'event' => ['event-operations', 'events', 'assigned', 'earnings'], default => null,
            };
            if ($moduleIds !== null) {
                $context['modules'] = array_values(array_filter($context['modules'], fn ($module) => in_array($module['id'], $moduleIds, true)));
            }
            if ($context['scope_type'] === 'sale_location' && array_intersect(['sales.view_own', 'sales.record_own', 'sales.cancel.approve', 'finance.cash.view'], array_merge([], ...array_column(array_filter($context['capabilities'], fn ($capability) => empty($capability['limits'])), 'permissions')))) $context['modules'][] = config('authorization.navigation.cashier');
            $context['spaces'] = $this->spaces($context['modules'], $context['scope_type']);
        }

        unset($context);

        // One internal menu, while scopes remain separate grants and optional module filters.
        $scopedModules = [];
        $contextual = [];
        $scopedCapabilities = [];
        foreach ($contexts as $context) {
            if (! in_array($context['scope_type'], ['event', 'warehouse', 'sale_location'], true)) {
                continue;
            }
            foreach ($context['modules'] as $module) {
                if (in_array($module['id'], ['event-operations', 'events', 'assigned', 'earnings', 'cashier'], true)) {
                    $scopedModules[] = $module;
                }
            }
            foreach ($context['capabilities'] as $capability) {
                $scopedCapabilities[] = $capability + ['scope_type' => $context['scope_type'], 'scope_id' => $context['scope_id']];
                if (! in_array($context['scope_type'], ['event', 'warehouse'], true) || ! empty($capability['limits'])) {
                    continue;
                }
                foreach ($capability['permissions'] as $permission) {
                    if (str_starts_with($permission, 'events.') || str_starts_with($permission, 'mobile.') || $permission === 'inventory.return') {
                        $contextual[] = $permission;
                    }
                }
            }
        }
        if ($scopedCapabilities || $scopedModules) {
            $contexts['global'] ??= ['id' => 'global', 'label' => 'Panel interno', 'scope_type' => 'global', 'scope_id' => null, 'permissions' => $global, 'capabilities' => [], 'modules' => []];
        }
        if (isset($contexts['global'])) {
            // Membership alone belongs to the external account, not staff management.
            $internalModules = array_filter($contexts['global']['modules'], fn ($module) => $module['id'] !== 'commercial' || in_array('commercial.view_all', $global, true));
            $contexts['global']['modules'] = collect([...$internalModules, ...$scopedModules])->unique('id')->sortBy('order')->values()->all();
            $contexts['global']['contextual_permissions'] = array_values(array_unique($contextual));
            $contexts['global']['capabilities'] = [...$contexts['global']['capabilities'], ...$scopedCapabilities];
            $contexts['global']['spaces'] = $this->spaces($contexts['global']['modules'], 'global');
        }

        return array_values(isset($contexts['global']) ? ['global' => $contexts['global']] + $contexts : $contexts);
    }

    public function spaces(array $modules, string $scope): array
    {
        if ($scope === 'personal') {
            return [['id' => 'personal', 'label' => 'Mi cuenta personal', 'module_ids' => [], 'web_path' => '/mi-cuenta', 'mobile_path' => '/profile']];
        }

        return $modules ? [['id' => 'internal', 'label' => 'Panel interno', 'module_ids' => array_column($modules, 'id')]] : [];
    }

    /** Presentation destinations only. Resource contexts remain in the wire contract. */
    public function workspaces(User $user, array $contexts): array
    {
        $result = [];
        if (collect($contexts)->contains('id', 'global')) {
            $result[] = ['id' => 'global', 'label' => 'Panel interno', 'kind' => 'internal', 'web_path' => '/workspace', 'mobile_path' => '/workspace'];
        }
        $customer = DB::table('website_profiles')->where('user_id', $user->id)->where('public_registration', true)->exists()
            || DB::table('website_customer_links')->where('user_id', $user->id)->exists()
            || app(AuthorizationService::class)->roles($user)->contains(fn ($role) => in_array($role->canonical_key ?? $role->name, ['customer', 'website_customer'], true));
        if ($customer) {
            $result[] = ['id' => 'personal', 'label' => 'Mi cuenta de cliente', 'kind' => 'personal', 'web_path' => '/mi-cuenta', 'mobile_path' => '/profile'];
        }
        foreach ($contexts as $context) {
            if ($context['scope_type'] === 'commercial_account' && $context['modules']) {
                $result[] = ['id' => $context['id'], 'label' => $context['label'], 'kind' => 'commercial_account', 'web_path' => '/commercial', 'mobile_path' => '/commercial-accounts'];
            }
        }

        return $result;
    }

    public function internalContext(array $contexts): ?array
    {
        return collect($contexts)->firstWhere('id', 'global');
    }

    public function key(User $user): ?string
    {
        return request()->header('X-Access-Context') ?? (request()->hasSession() ? request()->session()->get('access_context.'.$user->id) : null);
    }

    public function selected(User $user, array $contexts, ?Request $request = null): array
    {
        $request ??= request();
        $requested = $request->header('X-Access-Context');
        $requested ??= $request->hasSession() ? $request->session()->get('access_context.'.$user->id) : null;

        $selected = collect($contexts)->firstWhere('id', $requested) ?? $contexts[0];
        if ($request->hasSession()) {
            $sessionKey = 'access_context.'.$user->id;
            $stored = $request->session()->get($sessionKey);
            if ($stored && ! collect($contexts)->contains('id', $stored)) {
                // A revoked context must not strand ordinary links after profile refresh.
                $request->session()->put($sessionKey, $contexts[0]['id']);
            }
        }

        return $selected;
    }

    public function select(User $user, string $key): array
    {
        $context = collect($this->contexts($user))->firstWhere('id', $key);
        abort_unless($context, 403, 'Este contexto ya no está autorizado.');

        return $context;
    }

    public function guard(User $user, Request $request): void
    {
        if ($request->header('X-Access-User')) {
            abort_unless((string) $user->id === $request->header('X-Access-User'), 401, 'La sesión pertenece a otra persona. Vuelve al espacio de trabajo.');
        }
        // Old installed clients keep the original contract. New contexts only narrow access.
        $key = $request->header('X-Access-Context') ?? ($request->hasSession() ? $request->session()->get('access_context.'.$user->id) : null);
        if (! $key || $request->is('api/me/authorization', '*/me/authorization', 'workspace', 'workspace/access', 'workspace/context', 'api/authorization/context', '*/authorization/context')) {
            return;
        }
        $context = $this->select($user, $key);
        if ($request->header('X-Access-Revision') && ! $request->isMethod('GET')) {
            abort_unless(hash_equals(app(AuthorizationService::class)->contract($user)['revision'], $request->header('X-Access-Revision')), 403, 'Tus accesos cambiaron. Actualiza antes de sincronizar.');
        }
        if ($context['scope_type'] === 'personal') {
            $controller = class_basename($request->route()?->getControllerClass() ?? '');
            abort_unless($request->is('mi-cuenta', 'mi-cuenta/*', 'logout', 'login', 'api/logout', 'api/user', 'api/profile', 'api/update-profile', 'api/change-password', '*/profile', '*/update-profile', '*/change-password', '*/logout') || ($controller === 'ConsignmentController' && $request->isMethod('GET')) || in_array($controller, ['WebsiteCustomerController', 'WebsitePlatformController', 'WebsiteIdentityController']), 403, 'Cambia al espacio operativo para abrir este módulo.');
        }
        if ($context['scope_type'] === 'commercial_account') {
            $controller = class_basename($request->route()?->getControllerClass() ?? '');
            abort_unless(in_array($controller, ['ConsignmentController', 'CommercialController', 'WebsiteCustomerController', 'WebsitePlatformController']) || $request->is('commercial', 'commercial/*', 'logout', 'api/logout'), 403, 'Este módulo no pertenece a la cuenta comercial seleccionada.');
        }
    }
}

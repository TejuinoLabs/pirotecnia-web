<?php

namespace App\Services\Panel;

use App\Models\User;
use App\Services\Authorization\AuthorizationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

/** One web presentation projection; no permission cache, grants or domain writes. */
class PanelNavigation
{
    public function build(User $user, Request $request): array
    {
        $auth = app(AuthorizationService::class);
        $permissions = $auth->effective($user);
        $contexts = app(\App\Services\Authorization\NavigationContext::class)->contexts($user);
        $activeContext = app(\App\Services\Authorization\NavigationContext::class)->selected($user, $contexts, $request);
        if (in_array($activeContext['scope_type'], ['personal', 'commercial_account'], true)) {
            $permissions = [];
        }

        $navigation = app(\App\Services\Authorization\NavigationContext::class);
        $workspaces = $navigation->workspaces($user, $contexts);
        $internal = ! in_array($activeContext['scope_type'], ['personal', 'commercial_account'], true);
        $menuContext = $internal ? ($navigation->internalContext($contexts) ?? $activeContext) : $activeContext;
        $modules = collect($menuContext['modules'])->keyBy('id');
        $operationPage = $request->is('panel/events/operations', 'panel/events/preparations', 'events/*/preparation', 'events/*/technician-sheet');
        $localModule = $operationPage || $request->is('panel/events', 'inventory', 'inventory/*', 'panel/inventories', 'cashier', 'cashier/*');
        $scopeType = $request->is('cashier', 'cashier/*') ? 'sale_location' : 'warehouse';
        $scopeOptions = collect($contexts)->where('scope_type', $scopeType)->values();
        $resourceActive = in_array($activeContext['scope_type'], ['warehouse', 'sale_location', 'event'], true);
        if ($resourceActive && ! $scopeOptions->contains('id', $activeContext['id'])) {
            $scopeOptions->push($activeContext);
        }
        $scopeFilter = $internal && $localModule && $navigation->internalContext($contexts) && ($resourceActive || ($operationPage && $scopeOptions->count() > 1))
            ? ['label' => $scopeType === 'sale_location' ? 'Sucursal' : 'Almacén', 'options' => $scopeOptions->all(), 'selected' => $resourceActive ? $activeContext['id'] : 'global', 'return_to' => $request->getRequestUri()]
            : null;
        $knownPaths = collect(Route::getRoutes())->filter(fn ($route) => in_array('GET', $route->methods(), true))->map(fn ($route) => '/'.ltrim($route->uri(), '/'))->all();
        $project = function (array $definitions) use ($permissions, $modules, $knownPaths) {
            $groups = [];
            foreach ($definitions as $id => $group) {
                $items = [];
                foreach ($group['items'] as $definition) {
                    $base = [];
                    if (isset($definition['module'])) {
                        $base = $modules->get($definition['module']);
                        if (! $base) {
                            continue;
                        }
                    }
                    if (array_diff($definition['all'] ?? [], $permissions)) {
                        continue;
                    }
                    if (isset($definition['any']) && ! array_intersect($definition['any'], $permissions)) {
                        continue;
                    }
                    $route = $definition['route'] ?? null;
                    if ($route && ! Route::has($route)) {
                        continue;
                    }
                    $path = $definition['path'] ?? $base['web_path'] ?? null;
                    if (! $route && (! $path || ! in_array($path, $knownPaths, true))) {
                        continue;
                    }
                    $href = $route ? route($route, $definition['query'] ?? []) : url($path);
                    $items[] = ['id' => $definition['id'], 'label' => $definition['label'] ?? $base['title'], 'icon' => $definition['icon'] ?? $base['icon'], 'href' => $href, 'path' => parse_url($href, PHP_URL_PATH), 'query' => $definition['query'] ?? [], 'aliases' => $definition['aliases'] ?? [], 'description' => $definition['description'] ?? '', 'advanced' => $definition['advanced'] ?? false, 'active' => false];
                }
                if ($items) {
                    $groups[] = ['id' => $id, 'label' => $group['label'], 'icon' => $group['icon'], 'direct' => $group['direct'] ?? false, 'items' => $items, 'active' => false];
                }
            }

            return $groups;
        };
        $groups = $project(config('panel-navigation.groups'));
        $current = '/'.ltrim($request->path(), '/');
        $best = -1;
        $selected = null;
        foreach ($groups as $g => $group) {
            foreach ($group['items'] as $i => $item) {
                foreach ([$item['path'], ...$item['aliases']] as $path) {
                    if ($current !== $path && ! str_starts_with($current, $path.'/')) {
                        continue;
                    }
                    if ($path === $item['path'] && array_filter($item['query'], fn ($value, $key) => $request->query($key) !== $value, ARRAY_FILTER_USE_BOTH)) {
                        continue;
                    }
                    $score = strlen($path) + ($item['query'] ? 1000 : 0);
                    if ($score > $best) {
                        $best = $score;
                        $selected = [$g, $i];
                    }
                }
            }
        }
        $activeGroup = '';
        if ($selected) {
            [$g, $i] = $selected;
            $groups[$g]['active'] = $groups[$g]['items'][$i]['active'] = true;
            $activeGroup = $groups[$g]['id'];
        }
        $settings = in_array('settings.manage', $permissions, true) ? $project(config('panel-navigation.settings')) : [];

        return ['contexts' => $contexts, 'workspaces' => $workspaces, 'menu_context' => $menuContext, 'scope_filter' => $scopeFilter, 'active_context' => $activeContext, 'groups' => $groups, 'settings' => $settings, 'active_group' => $activeGroup];
    }
}

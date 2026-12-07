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
        $modules = collect($auth->modules($user, $permissions))->keyBy('id');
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

        return ['groups' => $groups, 'settings' => $settings, 'active_group' => $activeGroup];
    }
}

<?php

namespace App\Services\Website;

use App\Models\User;
use App\Models\WebsiteContent;
use App\Models\WebsiteEventRequest;
use App\Services\Authorization\AuthorizationService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class WebsiteManager
{
    public const GROUPS = [
        'content' => ['label' => 'Contenido web', 'icon' => 'edit_note', 'sections' => ['hero', 'general', 'services', 'faqs', 'community']],
        'portfolio' => ['label' => 'Portafolio', 'icon' => 'photo_library', 'sections' => ['gallery', 'events', 'testimonials']],
        'commercial' => ['label' => 'Comercial', 'icon' => 'storefront', 'sections' => []],
        'company' => ['label' => 'Información empresarial', 'icon' => 'business', 'sections' => ['contact', 'departments', 'hours', 'locations', 'directions', 'social', 'collaborators']],
        'trust' => ['label' => 'Legalidad y confianza', 'icon' => 'verified_user', 'sections' => ['claims', 'legal']],
        'configuration' => ['label' => 'Configuración', 'icon' => 'tune', 'sections' => ['seo']],
    ];

    public function navigation(User $user): array
    {
        $auth = app(AuthorizationService::class);
        $groups = [];
        foreach (self::GROUPS as $key => $group) {
            $links = [];
            if ($auth->allows($user, 'settings.manage')) {
                foreach ($group['sections'] as $section) {
                    $links[] = ['label' => PublicWebsiteService::SECTIONS[$section], 'url' => route('settings.website.index', ['section' => $section]), 'section' => $section];
                }
            }
            if ($key === 'portfolio' && ($auth->allows($user, 'settings.manage') || $auth->allows($user, 'website.media.manage'))) {
                $links[] = ['label' => 'Biblioteca multimedia', 'url' => route('settings.website.library'), 'section' => 'library'];
            }
            if ($key === 'portfolio' && $auth->allows($user, 'website.portfolio.manage')) {
                $links[] = ['label' => 'Eventos realizados', 'url' => route('organizer.admin.index', ['tab' => 'portfolio']), 'section' => null];
            }
            if ($key === 'commercial') {
                foreach (['website.packages.manage' => ['Paquetes públicos', 'organizer.admin.index', ['tab' => 'packages']], 'website.products.manage' => ['Productos comerciales', 'settings.website.products', []], 'website.requests.view' => ['Solicitudes de cotización', 'organizer.admin.index', []], 'website.organizer.configure' => ['Organizador de eventos', 'organizer.admin.index', ['tab' => 'configuration']]] as $permission => [$label,$route,$args]) {
                    if ($auth->allows($user, $permission)) {
                        $links[] = ['label' => $label, 'url' => route($route, $args), 'section' => null];
                    }
                }
            }
            if ($key === 'configuration' && $auth->allows($user, 'settings.manage')) {
                foreach (['availability' => 'Disponibilidad', 'configuration' => 'Portal y preferencias', 'analytics' => 'Estadísticas'] as $tab => $label) {
                    $links[] = ['label' => $label, 'url' => route('website.platform', ['tab' => $tab]), 'section' => null];
                }
            }
            if ($links) {
                $groups[$key] = $group + ['links' => $links];
            }
        }

        return $groups;
    }

    public function overview(User $actor): array
    {
        app(AuthorizationService::class)->authorize($actor, 'settings.manage');
        $records = WebsiteContent::with('publishedVersion')->get();
        $website = app(PublicWebsiteService::class);
        $counts = ['published' => $records->filter(fn ($r) => $website->publishedRecord($r) !== null)->count(), 'draft' => $records->where('status', 'draft')->count(), 'review' => $records->where('status', 'review')->count(), 'scheduled' => $records->where('status', 'scheduled')->count()];
        $activity = DB::table('inventory_audits as a')->leftJoin('users as u', 'u.id', '=', 'a.actor_id')->join('website_contents as c', 'c.id', '=', 'a.entity_id')->where('a.entity_type', 'website_content')->orderByDesc('a.id')->limit(8)->get(['a.action', 'a.created_at', 'c.id', 'c.title', 'c.section', 'c.status', 'u.name as actor_name']);
        $pending = Schema::hasTable('website_event_requests') ? WebsiteEventRequest::whereIn('status', ['received', 'reviewing', 'information_pending', 'quotation_in_progress', 'negotiating'])->count() : null;

        return compact('counts', 'activity', 'pending') + ['domain' => config('public-website.canonical_url'), 'maintenance' => app()->isDownForMaintenance(), 'pendingContents' => $records->whereIn('status', ['review', 'scheduled'])->take(5)];
    }

    public function reorder(User $actor, array $input): void
    {
        app(AuthorizationService::class)->authorize($actor, 'settings.manage');
        $v = validator($input, ['section' => 'required|in:'.implode(',', array_diff(array_keys(PublicWebsiteService::SECTIONS), PublicWebsiteService::SINGLETONS)), 'items' => 'required|array|min:1|max:50', 'items.*.id' => 'required|integer|distinct', 'items.*.revision' => 'required|integer|min:1'])->validate();
        DB::transaction(function () use ($actor, $v) {
            $rows = WebsiteContent::where('section', $v['section'])->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            abort_unless($rows->count() === count($v['items']) && $rows->keys()->sort()->values()->all() === collect(array_column($v['items'], 'id'))->map(fn ($id) => (int) $id)->sort()->values()->all(), 422, 'Abre la colección completa y sin filtros antes de ordenar.');
            foreach ($v['items'] as $i => $item) {
                $r = $rows[$item['id']];
                abort_unless($r->revision === (int) $item['revision'], 409, 'Otro editor modificó esta colección.');
                app(WebsiteContentService::class)->save($actor, $r->only(['id', 'revision', 'section', 'title', 'body', 'publication_evidence']) + ['payload' => array_replace($r->payload ?? [], ['sort_order' => $i * 10]), 'action' => 'draft']);
            }
        });
    }
}

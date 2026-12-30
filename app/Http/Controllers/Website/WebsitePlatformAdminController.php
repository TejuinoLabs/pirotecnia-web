<?php

namespace App\Http\Controllers\Website;

use App\Http\Controllers\Controller;
use App\Models\WebsiteEventRequest;
use App\Services\Authorization\AuthorizationService;
use App\Services\Inventory\AuditService;
use App\Services\Website\CorporateWebsiteSeed;
use App\Services\Website\WebsitePlatformService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class WebsitePlatformAdminController extends Controller
{
    public function index(Request $request)
    {
        $tab = $request->validate(['tab' => ['nullable', Rule::in(['requests', 'availability', 'access', 'analytics', 'configuration', 'actions', 'community', 'catalog'])], 'q' => ['nullable', 'string', 'max:120'], 'status' => ['nullable', Rule::in(array_keys(WebsitePlatformService::STATUSES))]])['tab'] ?? 'requests';
        app(AuthorizationService::class)->authorize($request->user(), in_array($tab, ['requests', 'actions'], true) ? 'events.manage' : 'settings.manage');
        $data = ['tab' => $tab];
        if ($tab === 'catalog') {
            $data['catalogProducts'] = \App\Models\Product::whereNull('catalog_parent_id')->when($request->filled('q'), fn ($q) => $q->where('name', 'like', '%'.$request->query('q').'%'))->orderBy('name')->paginate(20)->withQueryString();
            $data['catalogEntries'] = DB::table('public_catalog_entries')->whereIn('product_id', $data['catalogProducts']->pluck('id'))->get()->keyBy('product_id');
            $data['catalogProduct'] = $request->filled('edit') ? \App\Models\Product::findOrFail($request->integer('edit')) : null;
            $data['catalogEntry'] = $data['catalogProduct'] ? DB::table('public_catalog_entries')->where('product_id', $data['catalogProduct']->id)->first() : null;
        }
        if ($tab === 'configuration') {
            $data['mailReady'] = app(\App\Services\Website\WebsiteMail::class)->deliverable();
            $data['families'] = DB::table('product_families')->orderBy('name')->get(['id', 'name']);
            $data['settings'] = app(\App\Services\Website\WebsiteSettings::class)->read();
        }
        if ($tab === 'actions') {
            $data['customerActions'] = \App\Models\WebsiteCustomerAction::latest('id')->paginate(15);
            $data['selectedAction'] = $request->filled('edit') ? \App\Models\WebsiteCustomerAction::findOrFail($request->integer('edit')) : null;
            $data['selectedActionIntegrity'] = $data['selectedAction'] ? app(\App\Services\Security\EncryptedRecordReader::class)->read($data['selectedAction'], ['payload']) : null;
        }
        if ($tab === 'community') {
            $data['recognitions'] = DB::table('website_recognitions as r')->join('clients as c', 'c.id', '=', 'r.client_id')->select('r.*', 'c.name')->orderByDesc('r.id')->paginate(15);
            $data['levels'] = app(\App\Services\Website\WebsiteSettings::class)->read()['configuration']['recognition_levels'];
        }
        if ($tab === 'requests') {
            $data['requests'] = WebsiteEventRequest::when($request->filled('status'), fn ($q) => $q->where('status', $request->input('status')))->latest('id')->paginate(15)->withQueryString();
            $data['selected'] = $request->filled('edit') ? WebsiteEventRequest::findOrFail($request->integer('edit')) : null;
            $reader = app(\App\Services\Security\EncryptedRecordReader::class);
            $data['requestIntegrity'] = $data['requests']->getCollection()->mapWithKeys(fn ($record) => [$record->id => $reader->read($record, ['contact', 'details'])])->all();
            $data['selectedIntegrity'] = $data['selected'] ? ($data['requestIntegrity'][$data['selected']->id] ?? $reader->read($data['selected'], ['contact', 'details'])) : null;
        }
        if ($tab === 'availability') {
            $data['availability'] = DB::table('website_availability')->where('date', '>=', now(config('public-website.timezone'))->toDateString())->orderBy('date')->paginate(30);
        }
        if (in_array($tab, ['access', 'requests', 'community'], true)) {
            $q = trim((string) $request->query('q', ''));
            $data['clients'] = DB::table('clients')->when($q !== '', fn ($builder) => $builder->where('name', 'like', '%'.$q.'%'))->orderBy('name')->limit(50)->get(['id', 'name']);
            $data['events'] = DB::table('events')->when($q !== '', fn ($builder) => $builder->where('client_name', 'like', '%'.$q.'%'))->orderByDesc('event_date')->limit(50)->get(['id', 'client_name', 'event_date']);
        }
        if ($tab === 'requests' && $data['selected']) {
            foreach (['clients' => ['clients', 'client_id'], 'events' => ['events', 'event_id']] as $key => [$table, $field]) {
                $id = $data['selected']->$field;
                if ($id && ! $data[$key]->contains('id', $id)) {
                    $data[$key]->prepend(DB::table($table)->where('id', $id)->first());
                }
            }
        }
        if ($tab === 'access') {
            app(AuthorizationService::class)->authorize($request->user(), 'users.update');
            app(AuthorizationService::class)->authorize($request->user(), 'events.manage');
            $data['users'] = DB::table('users')->when($request->filled('q'), fn ($q) => $q->where('name', 'like', '%'.$request->query('q').'%'))->orderBy('name')->limit(50)->get(['id', 'name']);
            $data['links'] = DB::table('website_customer_links as l')->join('users as u', 'u.id', '=', 'l.user_id')->join('clients as c', 'c.id', '=', 'l.client_id')->select('l.user_id', 'u.name as user_name', 'c.name as client_name')->orderBy('l.id')->paginate(15, ['*'], 'links_page');
            $data['eventLinks'] = DB::table('website_event_access as a')->join('clients as c', 'c.id', '=', 'a.client_id')->join('events as e', 'e.id', '=', 'a.event_id')->select('a.client_id', 'a.event_id', 'c.name', 'e.event_date')->orderBy('a.id')->paginate(15, ['*'], 'event_links_page');
        }
        if ($tab === 'analytics') {
            $data['funnel'] = [
                'Solicitudes recibidas' => DB::table('website_event_requests')->count(),
                'Propuestas publicadas' => DB::table('website_quotation_publications')->count(),
                'Propuestas aceptadas' => DB::table('website_quotation_publications')->whereNotNull('accepted_at')->count(),
                'Eventos confirmados o finalizados' => DB::table('website_event_requests as r')->join('events as e', 'e.id', '=', 'r.event_id')->whereIn('e.status', ['confirmed', 'closed', 'completed'])->distinct()->count('e.id'),
                'Evaluaciones recibidas' => DB::table('website_customer_actions')->where('type', 'evaluation')->count(),
            ];
            $data['metrics'] = DB::table('website_daily_metrics')->where('date', '>=', now(config('public-website.timezone'))->subDays(29)->toDateString())->select('metric')->selectRaw('SUM(count) as total')->groupBy('metric')->orderBy('metric')->get();
        }

        if ($tab === 'requests') {
            $data['staff'] = \App\Models\User::where('status', 'active')->orderBy('name')->get()->filter(fn ($user) => app(AuthorizationService::class)->allows($user, 'events.manage'));
            $data['media'] = $data['selected'] ? DB::table('website_request_media')->where('request_id', $data['selected']->id)->get(['id', 'name']) : collect();
        }

        return response()->view('panel.website.platform', $data)->header('Cache-Control', 'private, no-store');
    }

    public function review(Request $request, int $id, WebsitePlatformService $service)
    {
        $service->review($request->user(), $id, $request->all());

        return back()->with('status', 'Solicitud actualizada. No se modificaron las operaciones del evento.');
    }

    public function customerAccess(Request $request, WebsitePlatformService $service)
    {
        $service->setCustomerAccess($request->user(), $request->all());

        return back()->with('status', 'Acceso de la cuenta actualizado.');
    }

    public function eventAccess(Request $request, WebsitePlatformService $service)
    {
        $service->setEventAccess($request->user(), $request->all());

        return back()->with('status', 'Acceso al evento actualizado.');
    }

    public function availability(Request $request)
    {
        app(AuthorizationService::class)->authorize($request->user(), 'settings.manage');
        $data = $request->validate(['date' => ['required', 'date_format:Y-m-d', 'after_or_equal:'.now(config('public-website.timezone'))->toDateString()], 'status' => ['required', Rule::in([...array_keys(WebsitePlatformService::AVAILABILITY), 'remove'])]]);
        DB::transaction(function () use ($request, $data) {
            $old = DB::table('website_availability')->where('date', $data['date'])->lockForUpdate()->first();
            if ($data['status'] === 'remove') {
                DB::table('website_availability')->where('date', $data['date'])->delete();
            } else {
                DB::table('website_availability')->upsert([['date' => $data['date'], 'status' => $data['status'], 'reviewed_by' => $request->user()->id, 'reviewed_at' => now()]], ['date'], ['status', 'reviewed_by', 'reviewed_at']);
            }
            $entityId = $old?->id ?? DB::table('website_availability')->where('date', $data['date'])->value('id') ?? 0;
            app(AuditService::class)->record($request->user()->id, 'website.availability.review', 'website_availability', (int) $entityId, $data, (array) $old);
        });

        return back()->with('status', 'Disponibilidad pública revisada. No se crearon reservas.');
    }

    public function quotation(Request $request, int $id, \App\Services\Website\WebsiteCustomerActions $actions)
    {
        $actions->publishQuotation($request->user(), $id, $request->all());

        return back()->with('status', 'Propuesta existente publicada para su revisión por el cliente.');
    }

    public function reviewAction(Request $request, int $id, \App\Services\Website\WebsiteCustomerActions $actions)
    {
        $actions->review($request->user(), $id, $request->all());

        return back()->with('status', 'Solicitud del cliente revisada.');
    }

    public function recognition(Request $request, \App\Services\Website\WebsiteCommunity $community)
    {
        $community->grant($request->user(), $request->all());

        return back()->with('status', 'Reconocimiento autorizado y registrado.');
    }

    public function revokeRecognition(Request $request, int $id, \App\Services\Website\WebsiteCommunity $community)
    {
        $community->revoke($request->user(), $id);

        return back()->with('status', 'Reconocimiento retirado; su historial se conserva.');
    }

    public function media(Request $request, int $id)
    {
        app(AuthorizationService::class)->authorize($request->user(), 'events.manage');
        $row = DB::table('website_request_media')->where('id', $id)->first();
        abort_unless($row && str_starts_with($row->path, 'website-request-media/'), 404);

        return response(\Illuminate\Support\Facades\Storage::disk('local')->get($row->path))->withHeaders(['Content-Type' => $row->mime, 'Cache-Control' => 'private, no-store', 'X-Robots-Tag' => 'noindex, nofollow', 'X-Content-Type-Options' => 'nosniff']);
    }

    public function catalogPublication(Request $request, int $product, \App\Services\PublicCatalog\PublicCatalogService $catalog)
    {
        $catalog->approveProduct($request->user(), $product, $request->all());

        return back()->with('status', 'Publicación revisada. No se modificaron precios ni existencias.');
    }

    public function configuration(Request $request, \App\Services\Website\WebsiteSettings $settings)
    {
        $input = $request->all();
        if ($request->has('recognition_levels_text')) {
            $input['recognition_levels'] = array_values(array_filter(array_map('trim', preg_split('/\R/', (string) $request->input('recognition_levels_text')))));
        }
        if ($request->boolean('visibility_submitted')) {
            $input['hidden_family_ids'] = $input['hidden_family_ids'] ?? [];
        }
        $settings->save($request->user(), $input);

        return back()->with('status', 'Configuración guardada.');
    }

    public function seed(Request $request, CorporateWebsiteSeed $seed)
    {
        $count = $seed->run($request->user());

        return back()->with('status', $count.' borradores corporativos preparados. Los registros existentes se conservaron.');
    }
}

<?php

namespace App\Http\Controllers\Website;

use App\Http\Controllers\Controller;
use App\Models\WebsiteCustomerAction;
use App\Services\Website\WebsiteCustomerActions;
use App\Services\Website\WebsiteCustomerRead;
use App\Services\Website\WebsitePlatformService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;

class WebsiteCustomerController extends Controller
{
    public const SECTIONS = ['home' => 'Inicio', 'profile' => 'Mi perfil', 'orders' => 'Mis pedidos', 'events' => 'Mis eventos', 'requests' => 'Mis solicitudes', 'quotations' => 'Mis cotizaciones', 'contracts' => 'Mis contratos', 'statement' => 'Estado de cuenta', 'benefits' => 'Beneficios', 'community' => 'Comunidad San Rafael', 'notifications' => 'Notificaciones'];

    public function index(Request $request, WebsitePlatformService $platform, WebsiteCustomerRead $read)
    {
        $section = $request->validate(['section' => ['nullable', Rule::in(array_keys(self::SECTIONS))]])['section'] ?? 'home';
        $client = $platform->clientId($request->user());
        $data = ['section' => $section, 'sections' => self::SECTIONS, 'client' => $client, 'personalCatalogs' => app(\App\Services\PublicCatalog\RequestCatalogAccess::class)->accountRequests($request->user())];
        if (in_array($section, ['home', 'requests', 'quotations'], true)) {
            $data['requests'] = $read->requests($request->user())->when($section === 'quotations', fn ($q) => $q->whereIn('id', DB::table('website_quotation_publications')->select('request_id')))->latest('id')->paginate(10);
            $data['actions'] = WebsiteCustomerAction::where('user_id', $request->user()->id)->latest('id')->limit(20)->get();
        }
        if (in_array($section, ['home', 'events', 'contracts'], true)) {
            $data['events'] = $platform->eventQuery($request->user())->when($section === 'contracts', fn ($q) => $q->whereNotIn('status', ['draft', 'quote', 'quotation']))->orderByDesc('event_date')->paginate(15, ['id', 'event_date', 'status'], 'events_page');
        }
        if ($section === 'orders') {
            $data['orders'] = $read->orders($request->user());
        }
        if ($section === 'statement') {
            $data['accounts'] = DB::table('commercial_accounts')->where('client_id', $client ?? 0)->orderBy('name')->get(['id', 'name', 'mode']);
        }
        if ($section === 'community') {
            $data['announcements'] = app(\App\Services\Website\PublicWebsiteService::class)->published()['entries']['community'];
        }
        if (in_array($section, ['benefits', 'community'], true)) {
            $data['recognitions'] = app(\App\Services\Website\WebsiteCommunity::class)->own($request->user());
        }
        if ($section === 'profile') {
            $data['types'] = DB::table('client_types')->orderBy('id')->get(['id', 'name']);
            $data['profile'] = DB::table('website_profiles')->where('user_id', $request->user()->id)->first();
        }
        if ($section === 'notifications') {
            $data['notifications'] = $request->user()->notifications()->where('type', 'like', 'website_%')->latest()->paginate(20);
        }

        return response()->view('public-site.customer-dashboard', $data)->withHeaders(['Cache-Control' => 'private, no-store', 'X-Robots-Tag' => 'noindex, nofollow', 'Referrer-Policy' => 'no-referrer']);
    }

    public function requestDetail(Request $request, int $id, WebsiteCustomerRead $read, WebsiteCustomerActions $actions)
    {
        $record = $read->requests($request->user())->findOrFail($id);
        $quotation = $actions->quotation($record);

        return response()->view('public-site.customer-request', compact('record', 'quotation'))->withHeaders(['Cache-Control' => 'private, no-store', 'X-Robots-Tag' => 'noindex, nofollow']);
    }

    public function accept(Request $request, int $id, WebsiteCustomerRead $read, WebsiteCustomerActions $actions)
    {
        $record = $read->requests($request->user())->findOrFail($id);
        $actions->accept($record, $request->user(), $request->all());

        return back()->with('status', 'Aceptación registrada. El evento no se confirma ni se cobra automáticamente.');
    }

    public function action(Request $request, string $type, WebsiteCustomerActions $actions)
    {
        $actions->submit($request->user(), $type, $request->all());

        return back()->with('status', 'Solicitud registrada para revisión autorizada.');
    }

    public function statement(Request $request, int $account, WebsiteCustomerRead $read)
    {
        $page = $request->validate(['page' => ['nullable', 'integer', 'min:1']])['page'] ?? 1;
        $statement = $read->account($request->user(), $account, (int) $page);

        return response()->view('public-site.customer-statement', compact('statement'))->withHeaders(['Cache-Control' => 'private, no-store', 'X-Robots-Tag' => 'noindex, nofollow']);
    }

    public function profile(Request $request)
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:180'], 'phone' => ['required', 'string', 'max:25'], 'push' => ['required', 'boolean'], 'marketing_notifications' => ['required', 'boolean'], 'client_type_id' => ['prohibited'], 'role_id' => ['prohibited']]);
        abort_unless(strlen(\App\Services\Cashier\PosCustomerService::phoneKey($data['phone'])) >= 10, 422, 'Escribe un teléfono válido.');
        DB::transaction(function () use ($request, $data) {
            $request->user()->forceFill(collect($data)->only(['name', 'phone'])->all())->save();
            DB::table('website_profiles')->updateOrInsert(['user_id' => $request->user()->id], ['preferences' => json_encode(collect($data)->only(['push', 'marketing_notifications'])->all()), 'updated_at' => now()]);
        });

        return back()->with('status', 'Perfil y preferencias actualizados. Tu clasificación comercial no cambió.');
    }

    public function readNotification(Request $request, string $id)
    {
        $request->user()->notifications()->where('type', 'like', 'website_%')->whereKey($id)->firstOrFail()->markAsRead();

        return back()->with('status', 'Notificación marcada como leída.');
    }

    public function sessions(Request $request)
    {
        $request->validate(['password' => ['required', 'string']]);
        abort_unless(Hash::check($request->input('password'), $request->user()->password), 422, 'La contraseña no coincide.');
        Auth::logoutOtherDevices($request->input('password'));
        DB::table('sessions')->where('user_id', $request->user()->id)->where('id', '!=', $request->session()->getId())->delete();

        return back()->with('status', 'Las otras sesiones se cerraron.');
    }
}

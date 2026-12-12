<?php

namespace App\Http\Controllers\Website;

use App\Http\Controllers\Controller;
use App\Models\WebsiteEventRequest;
use App\Services\Website\WebsiteVerification;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class GuestEventController extends Controller
{
    private function privatePage(string $view, array $data = [])
    {
        return response()->view($view, $data)->withHeaders(['Cache-Control' => 'private, no-store', 'Referrer-Policy' => 'no-referrer', 'X-Robots-Tag' => 'noindex, nofollow, noarchive']);
    }

    public function index(Request $request)
    {
        return $this->privatePage('public-site.guest-verify', ['challenge' => $request->session()->get('website_guest_challenge')]);
    }

    public function send(Request $request, WebsiteVerification $verification)
    {
        $data = $request->validate(['reference' => ['required', 'string', 'max:40'], 'email' => ['required', 'email:rfc', 'max:255']]);
        $id = $verification->issue('guest_tracking', $data['email'], $data['reference']);
        $request->session()->put('website_guest_challenge', $id);

        return redirect()->route('website.guest')->with('status', 'Si los datos corresponden a una solicitud, recibirás un código temporal. Revisa tu correo y espera un minuto antes de solicitar otro.');
    }

    public function verify(Request $request, WebsiteVerification $verification)
    {
        $request->validate(['code' => ['required', 'string', 'max:12']]);
        $id = $request->session()->get('website_guest_challenge');
        $result = is_string($id) ? $verification->consume($id, $request->input('code'), 'guest_tracking') : null;
        if (! $result) {
            return back()->withErrors(['code' => 'El código no es válido, venció o agotó sus intentos. Solicita uno nuevo.']);
        }
        $record = WebsiteEventRequest::findOrFail($result->request_id);
        $request->session()->regenerate();
        $request->session()->forget('website_guest_challenge');
        $request->session()->put('website_guest_access', ['request_id' => $record->id, 'email_hash' => $verification->identity($record->contact['email']), 'expires' => now()->addMinutes(30)->timestamp]);

        return redirect()->route('website.guest.show');
    }

    public function scoped(Request $request): WebsiteEventRequest
    {
        $scope = $request->session()->get('website_guest_access');
        abort_unless(is_array($scope) && ($scope['expires'] ?? 0) > now()->timestamp, 403, 'Verifica nuevamente tu acceso.');
        $record = WebsiteEventRequest::findOrFail($scope['request_id']);
        abort_unless(hash_equals($scope['email_hash'], app(WebsiteVerification::class)->identity($record->contact['email'] ?? '')), 403);

        return $record;
    }

    public function show(Request $request)
    {
        $record = $this->scoped($request);
        $quotation = app(\App\Services\Website\WebsiteCustomerActions::class)->quotation($record);

        return $this->privatePage('public-site.guest-event', compact('record', 'quotation'));
    }

    public function contract(Request $request)
    {
        $record = $this->scoped($request);
        abort_unless($record->event_id && $record->client_id && DB::table('clients')->where('id', $record->client_id)->where('active', true)->exists() && DB::table('website_event_access')->where('client_id', $record->client_id)->where('event_id', $record->event_id)->exists(), 404);
        abort_if(DB::table('events')->where('id', $record->event_id)->whereIn('status', ['draft', 'quote', 'quotation'])->exists(), 404);

        return app(\App\Http\Controllers\Panel\EventController::class)->contractResponse($record->event_id);
    }

    public function accept(Request $request)
    {
        app(\App\Services\Website\WebsiteCustomerActions::class)->accept($this->scoped($request), null, $request->all());

        return back()->with('status', 'Aceptación registrada. El evento aún requiere confirmación independiente.');
    }

    public function logout(Request $request)
    {
        $request->session()->forget(['website_guest_access', 'website_guest_challenge']);
        $request->session()->regenerate();

        return redirect()->route('website.guest');
    }
}

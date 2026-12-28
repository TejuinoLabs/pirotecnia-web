<?php

namespace App\Http\Controllers\PublicCatalog;

use App\Http\Controllers\Controller;
use App\Services\PublicCatalog\RequestAttention;
use App\Services\PublicCatalog\RequestCollaboration;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

class CollaborationController extends Controller
{
    public function staffPage(Request $r, int $id, RequestCollaboration $service)
    {
        $request = DB::table('public_catalog_requests')->find($id);
        abort_unless($request, 404);
        $service->authorizeStaff($r->user(), $request);

        return response()->view('panel.public-requests.collaboration', ['requestId' => $id])->header('Cache-Control', 'private, no-store');
    }

    public function attention(Request $r, RequestAttention $service)
    {
        return response()->json(['data' => $service->summary($r->user())])->header('Cache-Control', 'private, no-store');
    }

    public function readNotification(Request $r, string $notification)
    {
        app(\App\Services\Inventory\InventoryAccess::class)->authorize($r->user(), 'sales.record_own');
        $n = $r->user()->notifications()->whereKey($notification)->where('type', 'public_catalog_request')->firstOrFail();
        $n->markAsRead();

        return ['data' => ['read' => true]];
    }

    public function staff(Request $r, int $id, RequestCollaboration $service)
    {
        return response()->json(['data' => $r->isMethod('GET') ? $service->state($id, $r->user(), $this->historyCursor($r)) : $service->mutate($id, $r->all(), $r->user())])->header('Cache-Control', 'private, no-store');
    }

    public function challenge(Request $r, string $token, RequestCollaboration $service)
    {
        abort_unless($service->available(), 503, 'La colaboración no está habilitada.');
        $request = $service->requestFromToken($token);
        $customer = ['email' => $service->verificationEmail($request)];
        abort_unless(filter_var($customer['email'] ?? '', FILTER_VALIDATE_EMAIL), 422, 'Esta solicitud no tiene correo registrado para enviar un código. Puedes continuar con tu enlace privado.');
        $code = (string) random_int(100000, 999999);
        $id = (string) Str::uuid();
        DB::transaction(function () use ($r, $request, $code, $id) {
            DB::table('public_catalog_requests')->where('id', $request->id)->lockForUpdate()->first();
            abort_if(DB::table('public_request_access_challenges')->where('request_id', $request->id)->where('created_at', '>', now()->subMinute())->exists(), 429, 'Espera un minuto antes de solicitar otro código.');
            DB::table('public_request_access_challenges')->insert(['id' => $id, 'request_id' => $request->id, 'session_hash' => hash('sha256', $r->session()->getId()), 'code_hash' => Hash::make($code), 'expires_at' => now()->addMinutes(10), 'created_at' => now(), 'updated_at' => now()]);
        });
        Mail::to($customer['email'])->send(new \App\Mail\PublicRequestAccessCode($code));

        return ['data' => ['challenge_id' => $id, 'message' => 'Enviamos un código al correo registrado.']];
    }

    public function verify(Request $r, string $token, RequestCollaboration $service)
    {
        $data = $r->validate(['challenge_id' => ['required', 'uuid'], 'code' => ['required', 'string', 'regex:/^[0-9]{6}$/D']], ['code.regex' => 'Escribe los seis números del código.']);
        abort_unless($service->available(), 503, 'La colaboración no está habilitada.');
        $request = $service->requestFromToken($token);
        $valid = DB::transaction(function () use ($r, $request, $data) {
            $challenge = DB::table('public_request_access_challenges')->where('id', $data['challenge_id'])->where('request_id', $request->id)->where('session_hash', hash('sha256', $r->session()->getId()))->lockForUpdate()->first();
            if (! $challenge || $challenge->used_at || $challenge->attempts >= 5 || now()->gte($challenge->expires_at)) {
                return false;
            }
            DB::table('public_request_access_challenges')->where('id', $challenge->id)->increment('attempts');
            if (! Hash::check($data['code'], $challenge->code_hash)) {
                return false;
            }
            DB::table('public_request_access_challenges')->where('id', $challenge->id)->update(['used_at' => now()]);

            return true;
        });
        abort_unless($valid, 422, 'El código no es válido o caducó. Solicita otro código.');
        $r->session()->put('request_access.'.$request->uuid, now()->addMinutes((int) config('public_requests.access_minutes'))->timestamp);

        return ['data' => ['verified' => true]];
    }

    public function staffEvents(Request $r, int $id, RequestCollaboration $service)
    {
        $request = DB::table('public_catalog_requests')->find($id);
        abort_unless($request && $service->available(), 404);
        $service->authorizeStaff($r->user(), $request);

        return $this->events($r, $request);
    }

    public function customerEvents(Request $r, string $token, RequestCollaboration $service)
    {
        abort_unless($service->available(), 503);
        $request = $service->requestFromToken($token);

        return $this->events($r, $request);
    }

    private function events(Request $r, object $request)
    {
        $revision = DB::table('public_request_collaborations')->where('request_id', $request->id)->value('revision') ?? 0;
        $deliveryVersion = \Illuminate\Support\Facades\Schema::hasTable('public_request_shipment_events') ? (int) DB::table('public_request_shipment_events')->where('request_id', $request->id)->max('id') : 0;
        $version = $request->revision.'-'.$revision.($deliveryVersion ? '-d'.$deliveryVersion : '');
        $changed = ! hash_equals((string) $r->header('Last-Event-ID', ''), $version);

        return response()->stream(function () use ($version, $changed) {
            echo "retry: 2500\n";
            if ($changed) {
                echo 'id: '.$version."\nevent: revision\ndata: ".json_encode(['version' => $version])."\n\n";
            } else {
                echo ": conexión activa\n\n";
            }
        }, 200, ['Content-Type' => 'text/event-stream', 'Cache-Control' => 'private, no-store', 'X-Accel-Buffering' => 'no']);
    }

    public function draft(Request $r, string $token, RequestCollaboration $service, \App\Services\PublicCatalog\CustomerRequestDraft $drafts)
    {
        abort_unless($service->available(), 503);
        $request = $service->requestFromToken($token);
        if ($r->isMethod('DELETE')) {
            $data = $r->validate(['version' => ['required', 'integer', 'min:0'], 'draft_token' => ['required', 'string', 'size:64']]);
            $drafts->cancel($request, (int) $data['version'], $data['draft_token']);

            return response()->json(['data' => ['cancelled' => true]])->header('Cache-Control', 'private, no-store');
        }

        return response()->json(['data' => $r->isMethod('GET') ? $drafts->read($request) : $drafts->save($request, $r->all())])->header('Cache-Control', 'private, no-store')->header('Referrer-Policy', 'no-referrer');
    }

    public function customerRead(Request $r, string $token, RequestCollaboration $service)
    {
        abort_unless($service->available(), 503);
        $request = $service->requestFromToken($token);
        $data = $r->validate(['revision' => ['required', 'integer', 'min:0']]);
        $service->markCustomerRead($request->id, $data['revision']);

        return ['data' => ['read' => true]];
    }

    private function historyCursor(Request $r): ?int
    {
        $data = $r->validate(['before_revision' => ['sometimes', 'integer', 'min:1']]);

        return isset($data['before_revision']) ? (int) $data['before_revision'] : null;
    }

    public function customer(Request $r, string $token, RequestCollaboration $service)
    {
        abort_unless($service->available(), 503, 'La colaboración no está habilitada.');
        $request = $service->requestFromToken($token);

        return response()->json(['data' => $r->isMethod('GET') ? $service->state($request->id, null, $this->historyCursor($r)) : $service->mutate($request->id, $r->all())])->header('Cache-Control', 'private, no-store')->header('Referrer-Policy', 'no-referrer');
    }
}

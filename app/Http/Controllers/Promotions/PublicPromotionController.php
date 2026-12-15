<?php

namespace App\Http\Controllers\Promotions;

use App\Http\Controllers\Controller;
use App\Services\Promotions\CustomerIdentityResolver;
use App\Services\Promotions\PromotionEligibilityService;
use App\Services\Website\WebsiteVerification;
use Illuminate\Http\Request;

class PublicPromotionController extends Controller
{
    private function validateInput(Request $r, array $rules): array
    {
        return \Illuminate\Support\Facades\Validator::make($r->all(), $rules)->setCustomMessages(\App\Support\SpanishValidation::messages())->setAttributeNames(\App\Support\SpanishValidation::attributes() + ['conditions' => 'condiciones', 'configuration' => 'configuración', 'discount_display' => 'valor del descuento', 'minimum_display' => 'subtotal mínimo', 'maximum_display' => 'descuento máximo', 'margin_display' => 'margen mínimo', 'classification' => 'clasificación', 'group_key' => 'grupo', 'code' => 'código', 'quantity' => 'cantidad', 'channel' => 'canal'])->validate();
    }

    public function index(Request $r)
    {
        $identity = app(CustomerIdentityResolver::class)->current($r);

        return response()->view('public-site.promotions.index', ['identityVerified' => (bool) $identity, 'challenge' => $r->session()->has('promotion_challenge')])->header('Cache-Control', 'private, no-store');
    }

    public function send(Request $r, WebsiteVerification $verification)
    {
        $d = $this->validateInput($r, ['email' => ['required', 'email:rfc', 'max:255']]);
        $r->session()->put('promotion_challenge', ['id' => $verification->issue('promotion_identity', $d['email']), 'email' => mb_strtolower(trim($d['email']))]);

        return back()->with('status', 'Si el envío está disponible, recibirás un código temporal. No necesitas crear una cuenta.');
    }

    public function verify(Request $r, WebsiteVerification $verification)
    {
        $this->validateInput($r, ['code' => ['required', 'regex:/^[0-9]{6}$/D']]);
        $challenge = $r->session()->get('promotion_challenge');
        $row = is_array($challenge) ? $verification->consume($challenge['id'], $r->input('code'), 'promotion_identity') : null;
        abort_unless($row && hash_equals($row->identity_hash, $verification->identity('promotion_identity|'.$challenge['email'].'|')), 422, 'Código inválido o vencido. Solicita uno nuevo.');
        $identity = app(CustomerIdentityResolver::class)->verifiedEmail($challenge['email']);
        $r->session()->forget('promotion_challenge');
        if (! $identity) {
            return back()->withErrors(['email' => 'Tu identidad necesita revisión antes de confirmar beneficios. Puedes continuar con tu solicitud habitual.']);
        }
        $r->session()->regenerate();
        $r->session()->put('promotion_identity', ['id' => $identity->id, 'expires' => now()->addHours(8)->timestamp]);

        return redirect('/promociones')->with('status', 'Correo verificado. Consulta los beneficios de tu carrito.');
    }

    public function estimate(Request $r, PromotionEligibilityService $engine)
    {
        $d = $this->validateInput($r, ['request_token' => ['nullable', 'string', 'max:2048'], 'items' => ['present', 'array', 'max:50'], 'items.*.presentation_id' => ['required', 'integer'], 'items.*.quantity' => ['required', 'integer', 'between:1,999999'], 'code' => ['nullable', 'string', 'max:40']]);
        $catalogRequest = ! empty($d['request_token']) ? app(\App\Services\PublicCatalog\RequestCollaboration::class)->requestFromToken($d['request_token']) : null;
        $items = $d['items'] ? app(\App\Services\PublicCatalog\PublicCatalogService::class)->quoteCollaborationItems($d['items'], $catalogRequest) : [];
        $identity = app(CustomerIdentityResolver::class)->current($r);
        $result = $engine->evaluate($engine->lines($items), $identity, 'online', $d['code'] ?? null);

        $engine->recordEvaluation($result, 'online', 'estimate');

        $codeFeedback = $engine->codeFeedback($result, $d['code'] ?? null);
        if (($codeFeedback['status'] ?? null) === 'rejected') {
            $codeFeedback['message'] = 'El código no es válido o no cumple las condiciones de este carrito.';
        }

        return response()->json($engine->publicResult($result) + ['code_feedback' => $codeFeedback, 'identity_verified' => (bool) $identity, 'message' => $identity ? 'Beneficio estimado; se verifica nuevamente al confirmar la venta.' : 'Las ofertas públicas están disponibles. Verifica tu correo para consultar beneficios personales.'])->header('Cache-Control', 'private, no-store');
    }
}

<?php

namespace App\Http\Controllers\Promotions;

use App\Http\Controllers\Controller;
use App\Services\Promotions\CustomerIdentityResolver;
use App\Services\Promotions\CustomerSegmentEvaluator;
use App\Services\Promotions\PromotionConfiguration;
use App\Services\Promotions\PromotionEligibilityService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class PromotionAdminController extends Controller
{
    private function validateInput(Request $r, array $rules): array
    {
        return \Illuminate\Support\Facades\Validator::make($r->all(), $rules)->setCustomMessages(\App\Support\SpanishValidation::messages())->setAttributeNames(\App\Support\SpanishValidation::attributes() + ['conditions' => 'condiciones', 'configuration' => 'configuración', 'discount_display' => 'valor del descuento', 'minimum_display' => 'subtotal mínimo', 'maximum_display' => 'descuento máximo', 'margin_display' => 'margen mínimo', 'classification' => 'clasificación', 'group_key' => 'grupo', 'code' => 'código', 'quantity' => 'cantidad', 'channel' => 'canal'])->validate();
    }

    public function index(Request $r, PromotionConfiguration $config)
    {
        $config->authorize($r->user());
        abort_unless(app(CustomerIdentityResolver::class)->available(), 503, 'Falta instalar la migración de promociones.');
        $selected = $r->integer('edit') ? DB::table('promotions')->find($r->integer('edit')) : null;
        $configuration = $selected ? json_decode($selected->configuration, true) : ['title' => '', 'description' => '', 'internal_description' => '', 'channels' => ['online', 'pos'], 'product_ids' => [], 'segment_ids' => [], 'account_requirement' => 'any', 'discount_type' => 'percent', 'discount_value' => 1000, 'minimum_subtotal_cents' => 0, 'minimum_margin_bps' => 0, 'stacking' => 'exclusive', 'automatic' => true, 'with_manual_discount' => false, 'placements' => ['section', 'cart']];
        if ($r->boolean('duplicate') && $selected) {
            $selected = clone $selected;
            $selected->id = null;
            $selected->version = 0;
            $selected->publication_state = 'draft';
            $selected->name .= ' (copia)';
        }
        $promotions = DB::table('promotions')->orderByDesc('id')->paginate(15)->withQueryString();
        $products = DB::table('products')->where('active', true)->when($r->filled('q'), fn ($q) => $q->where('name', 'like', '%'.$r->string('q').'%'))->orderBy('name')->paginate(25, ['*'], 'products_page')->withQueryString();
        $classification = DB::table('promotion_items')->whereIn('product_id', $products->pluck('id'))->get()->keyBy('product_id');
        $eligible = app(PromotionEligibilityService::class)->eligibleProducts($products->pluck('id')->all());
        $segments = DB::table('promotion_segments')->get();
        $clients = DB::table('clients')->when($r->filled('customer_q'), fn ($q) => $q->where('name', 'like', '%'.$r->string('customer_q').'%'))->orderBy('name')->limit(100)->get(['id', 'name']);
        $redemptions = DB::table('promotion_redemptions as r')->join('promotions as p', 'p.id', '=', 'r.promotion_id')->orderByDesc('r.id')->select('r.*', 'p.name')->paginate(20, ['*'], 'history_page')->withQueryString();
        $totals = DB::table('promotion_redemptions')->where('status', 'confirmed')->selectRaw('COUNT(*) as uses, COALESCE(SUM(discount_cents),0) as discounts, COALESCE(SUM(CASE WHEN margin_known = 1 THEN estimated_margin_cents ELSE 0 END),0) as margin, SUM(CASE WHEN margin_known = 0 THEN 1 ELSE 0 END) as unknown_margins')->first();
        $audiences = DB::table('promotion_redemptions')->where('status', 'confirmed')->groupBy('account_status', 'first_purchase')->selectRaw('account_status,first_purchase,COUNT(*) as uses')->get();
        $diagnostics = DB::table('promotion_evaluations as e')->join('promotions as p', 'p.id', '=', 'e.promotion_id')->where('e.created_at', '>=', now()->subDays(30))->groupBy('p.name', 'e.stage', 'e.passed', 'e.reason')->selectRaw('p.name,e.stage,e.passed,e.reason,COUNT(*) as evaluations')->orderBy('p.name')->limit(100)->get();
        $versions = $selected ? DB::table('promotion_versions')->where('promotion_id', $selected->id)->orderByDesc('version')->limit(30)->get() : collect();
        $overlaps = [];
        if ($selected) {
            foreach (DB::table('promotions')->where('id', '!=', $selected->id)->where('publication_state', 'active')->get() as $other) {
                $c = json_decode($other->configuration, true);
                if (key_exists('product_ids',$configuration)) {
                    if (array_intersect($c['product_ids'], $configuration['product_ids']) && array_intersect($c['channels'], $configuration['channels']) && (! $selected->starts_at || ! $other->ends_at || $selected->starts_at < $other->ends_at) && (! $other->starts_at || ! $selected->ends_at || $other->starts_at < $selected->ends_at)) {
                        $overlaps[] = $other->name;
                    }
                }
                
            }
        }

        return view('panel.promotions.index', compact('selected', 'configuration', 'promotions', 'products', 'classification', 'eligible', 'segments', 'clients', 'redemptions', 'totals', 'versions', 'overlaps', 'config', 'audiences', 'diagnostics'));
    }

    public function save(Request $r, PromotionConfiguration $config)
    {
        $config->authorize($r->user());
        $this->validateInput($r, ['conditions' => ['nullable', 'json']]);
        $input = $r->all();
        if (empty(array_filter($input['configuration']['hours'] ?? []))) {
            unset($input['configuration']['hours']);
        }
        if ($r->boolean('display_units')) {
            $values = $this->validateInput($r, ['discount_display' => ['required', 'regex:/^\d{1,9}(?:\.\d{1,2})?$/D'], 'minimum_display' => ['required', 'regex:/^\d{1,9}(?:\.\d{1,2})?$/D'], 'maximum_display' => ['nullable', 'regex:/^\d{1,9}(?:\.\d{1,2})?$/D'], 'margin_display' => ['required', 'numeric', 'between:0,100']]);
            $input['configuration']['discount_value'] = \App\Services\Commercial\Fixed::parse($values['discount_display']);
            $input['configuration']['minimum_subtotal_cents'] = \App\Services\Commercial\Fixed::parse($values['minimum_display']);
            $input['configuration']['maximum_discount_cents'] = isset($values['maximum_display']) ? \App\Services\Commercial\Fixed::parse($values['maximum_display']) : null;
            $input['configuration']['minimum_margin_bps'] = \App\Services\Commercial\Fixed::parse((string) $values['margin_display']);
        }

        $input['configuration']['conditions'] = $r->filled('conditions') ? json_decode($r->input('conditions'), true, 512, JSON_THROW_ON_ERROR) : null;
        $p = $config->save($r->user(), $input, $r->integer('id') ?: null);

        return redirect('/panel/promociones?edit='.$p->id)->with('status', 'Promoción guardada.');
    }

    public function classify(Request $r, PromotionConfiguration $config)
    {
        $config->authorize($r->user());
        $d = $r;
        $product = DB::table('products')->find($d['product_id']);

        DB::transaction(function () use ($r, $d) {
            DB::table('products')->where('id', $d['product_id'])->lockForUpdate()->firstOrFail();
            

            DB::table('promotion_runtime')->updateOrInsert(['key' => 'history_ready'], ['value' => '0', 'updated_at' => now()]);
            DB::table('promotion_runtime')->insertOrIgnore(['key' => 'history_generation', 'value' => '0']);
            $generation = DB::table('promotion_runtime')->where('key', 'history_generation')->lockForUpdate()->value('value');
            DB::table('promotion_runtime')->where('key', 'history_generation')->update(['value' => (string) ((int) $generation + 1), 'updated_at' => now()]);
        });
        app(PromotionEligibilityService::class)->forget();
        \App\Jobs\Promotions\ReindexPromotionHistory::dispatch()->afterCommit();

        return back()->with('status', 'Clasificación guardada. La actualización del historial quedó programada. Los beneficios personales se confirmarán cuando termine.');
    }

    public function segment(Request $r, PromotionConfiguration $config)
    {
        $config->authorize($r->user());
        $d = $this->validateInput($r, ['name' => ['required', 'string', 'max:180'], 'conditions' => ['required', 'json']]);
        $conditions = app(CustomerSegmentEvaluator::class)->validate(json_decode($d['conditions'], true, 512, JSON_THROW_ON_ERROR));
        DB::table('promotion_segments')->insert(['name' => $d['name'], 'conditions' => json_encode($conditions), 'created_at' => now(), 'updated_at' => now()]);

        return back()->with('status', 'Segmento creado. Se evalúa con datos actuales.');
    }

    public function membership(Request $r, PromotionConfiguration $config)
    {
        $config->authorize($r->user());
        $d = $this->validateInput($r, ['client_id' => ['required', 'integer', 'exists:clients,id'], 'group_key' => ['required', 'string', 'max:100'], 'action' => ['required', 'in:add,remove']]);
        $key = ['client_id' => $d['client_id'], 'group_key' => $d['group_key']];
        if ($d['action'] === 'add') {
            DB::table('promotion_group_members')->insertOrIgnore($key);
        } else {
            DB::table('promotion_group_members')->where($key)->delete();
        }
        app(\App\Services\Inventory\AuditService::class)->record($r->user()->id, 'promotion_group_updated', 'client', $d['client_id'], ['group' => $d['group_key'], 'action' => $d['action']]);

        return back()->with('status', 'Grupo actualizado.');
    }

    public function simulate(Request $r, PromotionConfiguration $config)
    {
        $config->authorize($r->user());
        $d = $this->validateInput($r, ['promotion_id' => ['required', 'integer', 'exists:promotions,id'], 'client_id' => ['nullable', 'integer', 'exists:clients,id'], 'product_id' => ['required', 'integer', 'exists:products,id'], 'quantity' => ['required', 'integer', 'between:1,999999'], 'code' => ['nullable', 'string', 'max:40'], 'channel' => ['required', 'in:online,pos']]);
        $p = \App\Models\Product::findOrFail($d['product_id']);
        $presentation = DB::table('product_presentations')->where('inventory_product_id', $p->id)->where('is_active', true)->first();
        $type = $d['channel'] === 'online' ? app(\App\Services\Cashier\PosPriceService::class)->defaultClientTypeId() : (! empty($d['client_id']) ? DB::table('clients')->where('id', $d['client_id'])->value('client_type_id') : null);
        $offer = app(\App\Services\Cashier\PosPriceService::class)->offer($p, $presentation?->id, 'unit', $type);
        abort_if($offer['requires_price'] ?? false, 422, 'Registra un precio para esta presentación antes de simular el descuento.');
        $lines = app(PromotionEligibilityService::class)->lines([['product_id' => $p->id, 'presentation_id' => $presentation?->id, 'quantity' => (string) $d['quantity'], 'unit_price' => $offer['unit_price']]]);
        $identity = app(CustomerIdentityResolver::class)->forClient($d['client_id'] ?? null);
        $result = app(PromotionEligibilityService::class)->evaluate($lines, $identity, $d['channel'], $d['code'] ?? null, only: DB::table('promotions')->find($d['promotion_id']));

        app(PromotionEligibilityService::class)->recordEvaluation($result, $d['channel'], 'simulation');

        return response()->json($result)->header('Cache-Control', 'private, no-store');
    }
}

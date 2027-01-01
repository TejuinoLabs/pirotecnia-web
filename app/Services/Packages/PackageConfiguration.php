<?php

namespace App\Services\Packages;

use App\Models\Package;
use App\Services\Commercial\Fixed;
use App\Services\Inventory\InventoryData as Data;
use App\Services\Inventory\PackageRequirementService;
use App\Services\Mobile\MobileContract;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

/** Whole-version configuration; references and commercial options never reserve stock. */
final class PackageConfiguration
{
    public function normalize(array $input): array
    {
        $v = Validator::make($input, [
            'kind' => 'required|in:standard,specific,configurable,custom', 'commercial' => 'required|array:name,summary,description,category,price,price_mode,duration,terms,public_visible,sort_order',
            'commercial.name' => 'required|string|max:255', 'commercial.summary' => 'nullable|string|max:1000', 'commercial.description' => 'nullable|string|max:10000', 'commercial.category' => 'nullable|string|max:100',
            'commercial.price' => 'nullable|string|regex:/^\d{1,8}(?:\.\d{1,2})?$/D', 'commercial.price_mode' => 'required|in:fixed,from,quote,hidden', 'commercial.duration' => 'nullable|string|max:100', 'commercial.terms' => 'nullable|string|max:5000', 'commercial.public_visible' => 'required|boolean', 'commercial.sort_order' => 'required|integer|between:0,100000',
            'internal_notes' => 'nullable|string|max:10000', 'requirements' => 'present|array|max:150', 'requirements.*' => 'array:key,type,label,description,quantity,unit,product_id,presentation_id,profile_id,category_id,constraints,references,notes,option_key,kit_template_id,allow_substitution',
            'requirements.*.key' => 'required|uuid|distinct', 'requirements.*.type' => 'required|in:specific_product,generic,custom,material,equipment,profile,specification',
            'requirements.*.label' => 'required|string|max:255', 'requirements.*.description' => 'nullable|string|max:5000', 'requirements.*.quantity' => 'nullable|numeric|gt:0|decimal:0,3|max:99999999999.999', 'requirements.*.unit' => 'nullable|string|max:100',
            'requirements.*.product_id' => 'nullable|integer|exists:products,id', 'requirements.*.presentation_id' => 'nullable|integer|exists:product_presentations,id', 'requirements.*.profile_id' => 'nullable|integer|exists:product_profiles,id', 'requirements.*.category_id' => 'nullable|integer|exists:categories,id',
            'requirements.*.notes' => 'nullable|string|max:3000', 'requirements.*.option_key' => 'nullable|uuid', 'requirements.*.kit_template_id' => 'nullable|integer|exists:event_kit_templates,id', 'requirements.*.allow_substitution' => 'sometimes|boolean',
            'requirements.*.references' => 'sometimes|array|max:15', 'requirements.*.references.*' => 'array:product_id,presentation_id,quantity', 'requirements.*.references.*.product_id' => 'required|integer|exists:products,id', 'requirements.*.references.*.presentation_id' => 'nullable|integer|exists:product_presentations,id', 'requirements.*.references.*.quantity' => 'nullable|numeric|gt:0|decimal:0,3|max:99999999999.999',
            'requirements.*.constraints' => 'sometimes|array|max:30', 'requirements.*.constraints.*' => 'array:attribute_code,operator,value,is_hard_constraint,weight', 'requirements.*.constraints.*.attribute_code' => 'required|string|max:100', 'requirements.*.constraints.*.operator' => 'required|in:=,!=,>,>=,<,<=,between,in,not_in,contains', 'requirements.*.constraints.*.value' => 'present', 'requirements.*.constraints.*.is_hard_constraint' => 'required|boolean', 'requirements.*.constraints.*.weight' => 'nullable|numeric|min:0|max:100000',
            'options' => 'present|array|max:60', 'options.*' => 'array:key,kind,group,name,description,price_delta,required,active', 'options.*.key' => 'required|uuid|distinct', 'options.*.kind' => 'required|in:variant,addon', 'options.*.group' => 'required|string|max:80', 'options.*.name' => 'required|string|max:255', 'options.*.description' => 'nullable|string|max:2000', 'options.*.price_delta' => 'required|string|regex:/^-?\d{1,8}(?:\.\d{1,2})?$/D', 'options.*.required' => 'required|boolean', 'options.*.active' => 'required|boolean',
        ])->validate();
        $v['commercial']['price_cents'] = isset($v['commercial']['price']) ? Fixed::parse($v['commercial']['price']) : null;
        unset($v['commercial']['price']);
        abort_if($v['kind'] !== 'configurable' && count($v['options']) > 0, 422, 'Las variantes y complementos corresponden a un paquete configurable.');
        foreach ($v['options'] as &$o) {
            $o['price_delta_cents'] = Fixed::parse($o['price_delta'], signed: true);
            unset($o['price_delta']);
        }unset($o);
        $optionKeys = array_column($v['options'], 'key');
        foreach ($v['requirements'] as &$r) {
            $specific = in_array($r['type'], ['specific_product', 'material', 'equipment']);
            abort_if($specific && empty($r['product_id']), 422, 'Selecciona el producto del requerimiento específico.');
            abort_if($r['type'] === 'equipment' && ! DB::table('products')->where('id', $r['product_id'])->where('is_returnable', true)->exists(), 422, 'Elige un producto marcado como equipo retornable en el inventario central.');
            abort_if($specific && ! isset($r['quantity']), 422, 'Indica la cantidad del producto específico.');
            abort_if(in_array($r['type'], ['generic', 'custom']) && ! empty($r['product_id']), 422, 'Un genérico usa productos de referencia, no un producto obligatorio.');
            abort_if($r['type'] === 'profile' && empty($r['profile_id']), 422, 'Conserva el perfil de la regla heredada o conviértela explícitamente.');
            abort_if($r['type'] === 'specification' && empty($r['category_id']), 422, 'Conserva la categoría de la regla heredada o conviértela explícitamente.');
            abort_if(isset($r['quantity']) && ! filled($r['unit'] ?? null), 422, 'Indica la unidad comercial de la cantidad.');
            abort_if(! empty($r['option_key']) && ! in_array($r['option_key'], $optionKeys), 422, 'La opción del requerimiento no pertenece a esta versión.');
            $r['quantity'] = isset($r['quantity']) ? MobileContract::quantity(MobileContract::milli($r['quantity'])) : null;
            if (! empty($r['presentation_id'])) {
                abort_unless(DB::table('product_presentations')->where('id', $r['presentation_id'])->where('inventory_product_id', $r['product_id'] ?? 0)->exists(), 422, 'La presentación no pertenece al producto.');
            }
            foreach ($r['references'] ?? [] as $ref) {
                if (! empty($ref['presentation_id'])) {
                    abort_unless(DB::table('product_presentations')->where('id', $ref['presentation_id'])->where('inventory_product_id', $ref['product_id'])->exists(), 422, 'La presentación de referencia no pertenece al producto.');
                }
            }
        }unset($r);

        return $v;
    }

    public function editable(array $content): array
    {
        $content['commercial']['price'] = isset($content['commercial']['price_cents']) ? Fixed::money($content['commercial']['price_cents']) : null;
        unset($content['commercial']['price_cents']);
        foreach ($content['options'] as &$o) {
            $o['price_delta'] = Fixed::money($o['price_delta_cents']);
            unset($o['price_delta_cents']);
        }unset($o);

        return $content;
    }

    public function adopt(Package $p): array
    {
        $profile = DB::table('website_commercial_profiles')->where('package_id', $p->id)->first();
        $rows = DB::table('package_requirements')->where('package_id', $p->id)->where('active', true)->orderBy('sort_order')->get();
        $definitions = [];
        $covered = [];
        foreach ($rows as $r) {
            $meta = Data::json($r->metadata);
            $product = $r->product_id ? DB::table('products')->find($r->product_id) : null;
            $definitions[] = ['key' => (string) Str::uuid(), 'type' => $r->requirement_type, 'label' => $r->label ?? $product?->name ?? ($r->profile_id ? DB::table('product_profiles')->where('id', $r->profile_id)->value('name') : null) ?? 'Requerimiento #'.$r->id, 'description' => $r->description ?? null, 'quantity' => (string) $r->quantity, 'unit' => $r->commercial_unit ?? $product?->unit ?? 'unidad administrativa', 'product_id' => $r->product_id, 'presentation_id' => $r->presentation_id ?? null, 'profile_id' => $r->profile_id, 'category_id' => $r->category_id, 'constraints' => app(PackageRequirementService::class)->constraints('package_requirement', $r->id), 'references' => $meta['references'] ?? [], 'notes' => $meta['notes'] ?? null, 'allow_substitution' => (bool) $r->allow_substitution];
            if ($r->product_id) {
                $covered[] = $r->product_id;
            }
        }
        foreach ($p->materials as $product) {
            if (in_array($product->id, $covered)) {
                continue;
            }$definitions[] = ['key' => (string) Str::uuid(), 'type' => 'specific_product', 'label' => $product->display_name, 'quantity' => (string) $product->pivot->quantity, 'unit' => $product->unit, 'product_id' => $product->id, 'references' => [], 'allow_substitution' => false];
        }
        foreach ($p->equipments as $e) {
            $product = DB::table('products')->where('legacy_equipment_id', $e->id)->first();
            if (! $product || in_array($product->id, $covered)) {
                continue;
            }$definitions[] = ['key' => (string) Str::uuid(), 'type' => 'equipment', 'label' => $e->name, 'quantity' => (string) $e->pivot->quantity, 'unit' => $product->unit, 'product_id' => $product->id, 'references' => [], 'allow_substitution' => false];
        }

        return ['kind' => $p->package_kind ?? 'standard', 'commercial' => ['name' => $profile?->name ?? $p->name, 'summary' => $profile?->summary ?? null, 'description' => $profile?->description ?? $p->description, 'category' => $profile?->visual_category ?? null, 'price_cents' => $profile?->price_cents ?? Fixed::parse((string) $p->price), 'price_mode' => $profile?->price_mode ?? 'fixed', 'duration' => $p->duration, 'terms' => $profile?->commercial_terms ?? null, 'public_visible' => $profile?->status === 'published', 'sort_order' => $profile?->sort_order ?? 0], 'requirements' => $definitions, 'options' => [], 'internal_notes' => '', 'provenance' => 'configuration_observed_at_adoption'];
    }
}

<?php

namespace App\Services\Packages;

use App\Models\EventPackage;
use App\Models\Package;
use App\Models\PackageVersion;
use App\Models\User;
use App\Services\Commercial\Fixed;
use App\Services\Inventory\AuditService;
use App\Services\Inventory\InventoryData as Data;
use Illuminate\Support\Facades\DB;

/** Commercial snapshots at the existing event-package boundary; no stock or price propagation. */
final class PackageContracts
{
    public function selection(array $content, array $keys): array
    {
        abort_unless(count($keys) === count(array_unique($keys)), 422, 'No repitas una opción.');
        $options = collect($content['options']);
        $chosen = $options->whereIn('key', $keys);
        abort_unless($chosen->count() === count($keys) && ! $chosen->contains(fn ($o) => ! $o['active']), 422, 'Una opción no está disponible en esta versión.');
        foreach ($options->where('kind', 'variant')->groupBy('group') as $group) {
            $selected = $chosen->whereIn('key', $group->pluck('key'))->count();
            abort_if($selected > 1 || ($group->contains(fn ($o) => $o['required']) && $selected !== 1), 422, 'Selecciona una variante por grupo obligatorio.');
        }
        foreach ($options->where('kind', 'addon')->where('required', true) as $o) {
            abort_unless(in_array($o['key'], $keys), 422, 'Selecciona los complementos obligatorios.');
        }
        $base = $content['commercial']['price_cents'] ?? null;
        $amount = $base === null ? null : $base + (int) $chosen->sum('price_delta_cents');
        abort_if($amount !== null && ($amount < 0 || $amount > 9999999999), 422, 'El importe configurado está fuera de rango.');

        return ['selected_options' => $chosen->map(fn ($o) => collect($o)->only(['key', 'kind', 'group', 'name', 'description', 'price_delta_cents'])->all())->values()->all(), 'amount_cents' => $amount];
    }

    public function pin(EventPackage $pivot): void
    {
        if (! app(PackageEditions::class)->available() || $pivot->contract_snapshot) {
            return;
        }
        \App\Models\Event::whereKey($pivot->event_id)->lockForUpdate()->firstOrFail();
        $p = Package::whereKey($pivot->package_id)->lockForUpdate()->firstOrFail();
        $versionId = $pivot->package_version_id ?? $p->current_version_id;
        if (! $versionId) {
            return;
        } // Existing unversioned packages retain their original contract.
        abort_if(DB::table('event_package')->where('event_id', $pivot->event_id)->where('package_id', $p->id)->exists(), 409, 'El servicio ya está contratado. Conserva su vínculo histórico.');
        abort_if(in_array($p->status, ['draft', 'inactive', 'archived']), 422, 'El paquete no admite nuevas contrataciones.');
        $v = PackageVersion::whereKey($versionId)->where('package_id', $p->id)->where('status', 'published')->firstOrFail();
        \Illuminate\Support\Facades\Validator::make(['quantity' => $pivot->quantity ?? 1], ['quantity' => 'required|integer|between:1,10000'])->validate();
        $keys = $pivot->selected_options ?? [];
        abort_unless(is_array($keys), 422, 'Selecciona opciones válidas.');
        $selection = $this->selection($v->content, $keys);
        $attributes = $pivot->getAttributes();
        $agreed = array_key_exists('price', $attributes) ? Fixed::parse((string) $attributes['price']) : $selection['amount_cents'];
        abort_unless($agreed !== null, 422, 'Esta configuración requiere una cotización individual y precio pactado explícito.');
        abort_if($agreed < 0 || $agreed > 9999999999, 422, 'El precio pactado está fuera de rango.');
        $pivot->price = Fixed::money($agreed);
        $pivot->package_version_id = $v->id;
        $pivot->contract_snapshot = ['provenance' => 'contracted_version', 'package_id' => $p->id, 'version_id' => $v->id, 'version_number' => $v->number, 'commercial' => $v->content['commercial'], 'selected_options' => $selection['selected_options'], 'agreed_unit_price_cents' => $agreed, 'contracted_at' => now()->toIso8601String()];
    }

    public function preserveLegacyObservations(Package $p, User $actor, bool $acknowledged): void
    {
        $query = DB::table('event_package')->where('package_id', $p->id)->whereNull('contract_snapshot');
        if (! (clone $query)->exists()) {
            return;
        }
        abort_unless($acknowledged, 422, 'Hay contratos antiguos sin versión. Revisa y acepta conservar su información disponible como observación previa al versionado; no se acredita como contrato original.');
        abort_if((clone $query)->select('event_id')->groupBy('event_id')->havingRaw('COUNT(*) > 1')->exists(), 409, 'Hay vínculos antiguos duplicados. Regularízalos con respaldo antes de versionar este paquete.');
        foreach ((clone $query)->lockForUpdate()->get() as $row) {
            $snapshot = ['provenance' => 'pre_version_observation', 'observed_at' => now()->toIso8601String(), 'package_id' => $p->id, 'version_id' => null, 'version_number' => null, 'commercial' => ['name' => $p->name, 'description' => $p->description, 'duration' => $p->duration, 'price_cents' => Fixed::parse((string) $p->price)], 'agreed_unit_price_cents' => Fixed::parse((string) $row->price), 'selected_options' => []];
            DB::table('event_package')->where('package_id', $p->id)->where('event_id', $row->event_id)->whereNull('contract_snapshot')->update(['contract_snapshot' => json_encode($snapshot, JSON_THROW_ON_ERROR)]);
        }
        app(AuditService::class)->record($actor->id, 'package_legacy_observations_preserved', 'package', $p->id, ['provenance' => 'pre_version_observation']);
    }

    public function forEvent(int $event, bool $financial = false): array
    {
        if (! app(PackageEditions::class)->available()) {
            return [];
        }

        return DB::table('event_package as e')->join('packages as p', 'p.id', '=', 'e.package_id')->where('e.event_id', $event)->get(['e.*', 'p.name'])->map(function ($r) use ($financial) {
            $snapshot = Data::json($r->contract_snapshot);
            $c = $snapshot['commercial'] ?? [];

            return ['id' => $r->package_id, 'version_id' => $r->package_version_id, 'version' => $snapshot['version_number'] ?? null, 'name' => $c['name'] ?? $r->name, 'description' => $c['description'] ?? null, 'duration' => $c['duration'] ?? null, 'quantity' => \App\Services\Mobile\MobileContract::quantity(\App\Services\Mobile\MobileContract::milli($r->quantity)), 'selected_options' => collect($snapshot['selected_options'] ?? [])->map(fn ($o) => $financial ? $o : collect($o)->except(['price_delta_cents'])->all())->all(), 'provenance' => $snapshot['provenance'] ?? 'historical_information_unavailable'] + ($financial ? ['agreed_unit_price' => Fixed::money($snapshot['agreed_unit_price_cents'] ?? Fixed::parse((string) $r->price))] : []);
        })->all();
    }
}

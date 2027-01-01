<?php

namespace App\Services\Packages;

use App\Models\Event;
use App\Models\Package;
use App\Models\User;
use App\Services\Inventory\AuditService;
use App\Services\Inventory\IdempotencyService;
use App\Services\Inventory\InventoryAccess;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/** Append an explicitly reviewed service; never replace prior contracts or recalculate event finance. */
final class EventPackageContracting
{
    public function show(User $actor, int $id): array
    {
        app(InventoryAccess::class)->authorizeEvent($actor, 'events.manage', $id);
        app(InventoryAccess::class)->authorizeEvent($actor, 'events.contract.view', $id);
        $event = Event::findOrFail($id);
        $packages = Package::with('currentVersion')->whereNotNull('current_version_id')->where('status', 'active')->orderBy('name')->get();

        return ['contracts' => app(PackageContracts::class)->forEvent($id, true), 'revision' => $this->revision($id),
            'offers' => $packages->map(fn ($p) => ['id' => $p->id, 'version_id' => $p->current_version_id, 'kind' => $p->package_kind, 'commercial' => $p->currentVersion->content['commercial'], 'options' => $p->currentVersion->content['options']])->all(),
            'can_agree_price' => app(InventoryAccess::class)->allowsEvent($actor, 'events.prices.update', $id),
            'can_contract' => ! in_array($event->status, ['cancelled', 'canceled', 'completed', 'closed', 'rejected'])];
    }

    public function attach(User $actor, int $id, array $input): array
    {
        app(InventoryAccess::class)->authorizeEvent($actor, 'events.manage', $id);
        app(InventoryAccess::class)->authorizeEvent($actor, 'events.contract.view', $id);
        $v = Validator::make($input, ['request_id' => 'required|uuid', 'revision' => 'required|string|size:64', 'package_id' => 'required|integer|exists:packages,id', 'version_id' => 'required|integer|exists:package_versions,id', 'quantity' => 'required|integer|between:1,10000', 'selected_options' => 'present|array|max:60', 'selected_options.*' => 'uuid|distinct', 'agreed_price' => 'nullable|string|regex:/^\d{1,8}(?:\.\d{1,2})?$/D', 'reason' => 'required|string|max:2000'])->validate();
        if (isset($v['agreed_price'])) {
            app(InventoryAccess::class)->authorizeEvent($actor, 'events.prices.update', $id);
        }

        return app(IdempotencyService::class)->run($actor->id, $v['request_id'], 'event-package-contract:'.$id, $v, function () use ($actor, $id, $v) {
            $event = Event::whereKey($id)->lockForUpdate()->firstOrFail();
            abort_if(in_array($event->status, ['cancelled', 'canceled', 'completed', 'closed', 'rejected']), 409, 'El evento ya no admite contrataciones.');
            abort_unless(hash_equals($this->revision($id), $v['revision']), 409, 'La contratación cambió. Actualiza y revisa los servicios.');
            $p = Package::whereKey($v['package_id'])->lockForUpdate()->firstOrFail();
            abort_unless((int) $p->current_version_id === $v['version_id'], 409, 'Se publicó otra versión del paquete. Revisa su configuración.');
            abort_if($event->packages()->where('packages.id', $p->id)->exists(), 409, 'El paquete ya está contratado. Sus condiciones históricas se conservan.');
            $pivot = ['quantity' => $v['quantity'], 'package_version_id' => $v['version_id'], 'selected_options' => $v['selected_options']];
            if (isset($v['agreed_price'])) {
                $pivot['price'] = $v['agreed_price'];
            }
            $event->packages()->attach($p->id, $pivot);
            app(AuditService::class)->record($actor->id, 'event_package_contracted', 'event', $id, ['package_id' => $p->id, 'version_id' => $v['version_id'], 'quantity' => $v['quantity'], 'reason' => $v['reason']]);

            return $this->show($actor, $id);
        }, conflictStatus: 409);
    }

    private function revision(int $id): string
    {
        return hash('sha256', json_encode(DB::table('event_package')->where('event_id', $id)->orderBy('package_id')->get()->toArray(), JSON_THROW_ON_ERROR));
    }
}

<?php

namespace App\Services\Inventory;

use App\Models\Product;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Ramsey\Uuid\Uuid;

/** Persistent, transition-based inbox alerts. No external mail/push is sent here. */
class InventoryAlertService
{
    public function stock(int $product, int $location, int $actor, bool $defer = true): void
    {
        if ($defer && app(InventoryTransaction::class)->active()) {
            app(InventoryTransaction::class)->alert(['kind' => 'stock', 'product' => $product, 'location' => $location, 'actor' => $actor]);

            return;
        }
        $p = Product::findOrFail($product);
        $context = app(InventoryAvailabilityService::class)->context($location, null, null, [$product], false);
        $stock = app(InventoryAvailabilityService::class)->stock($p, $location, demandProjection: [], context: $context);
        $minimum = $stock['minimum_stock'];
        $status = $stock['needs_reconciliation'] ? 'pending_reconciliation' : (! $stock['physical_stock_known'] ? 'unknown' : ($stock['available_stock'] <= 0 ? 'exhausted' : ($stock['available_stock'] <= $minimum ? 'low' : 'healthy')));
        $this->persist('stock:'.$product.':'.$location, 'stock', $status === 'healthy' ? 'info' : (in_array($status, ['low', 'unknown', 'pending_reconciliation'], true) ? 'warning' : 'critical'), $status !== 'healthy', $status.':'.($stock['needs_reconciliation'] ? $stock['pending_sale_stock'].':'.$stock['pending_commercial_stock'] : ''), ['product_id' => $product, 'location_id' => $location, 'product_name' => $p->display_name, 'status' => $status, 'stock' => $stock], $actor);
    }

    public function event(int $event, bool $defer = true): void
    {
        if ($defer && app(InventoryTransaction::class)->active()) {
            app(InventoryTransaction::class)->alert(['kind' => 'event', 'event' => $event]);

            return;
        }
        $supply = app(InventorySupplyService::class)->event($event, false);
        $active = $supply['missing'] > 0 && ! in_array($supply['status'], ['none', 'delivered'], true);
        $fingerprint = $supply['status'].':'.$supply['reserved'].':'.$supply['delivered'].':'.$supply['missing'];
        $this->persist('event:'.$event, 'event_supply', $active ? 'warning' : 'info', $active, $fingerprint, ['event_id' => $event, 'supply' => $supply]);
        $due = $active && \Carbon\CarbonImmutable::parse($supply['event_date'], config('mobile.event_timezone'))->lte(now(config('mobile.event_timezone'))->addDays(app(InventorySupplyService::class)->policy()->alert_days));
        $this->persist('upcoming:'.$event, 'event_upcoming', 'critical', $due, $due ? $fingerprint : 'resolved', ['event_id' => $event, 'supply' => $supply]);
    }

    private function persist(string $key, string $kind, string $severity, bool $active, string $fingerprint, array $details, ?int $actor = null): void
    {
        $old = DB::table('inventory_alert_states')->where('key', $key)->first();
        $hash = hash('sha256', $fingerprint);
        $changed = ! $old || $old->fingerprint !== $hash || ((bool) $old->active) !== $active;
        $revision = ($old->revision ?? 0) + ($changed ? 1 : 0);
        DB::table('inventory_alert_states')->updateOrInsert(['key' => $key], InventoryData::encode(['kind' => $kind, 'product_id' => $details['product_id'] ?? null, 'location_id' => $details['location_id'] ?? null, 'event_id' => $details['event_id'] ?? null, 'severity' => $severity, 'active' => $active, 'revision' => $revision, 'fingerprint' => $hash, 'details' => $details, 'created_at' => $old->created_at ?? now(), 'updated_at' => now()]));
        if (! $changed || (! $active && (! $old || ! $old->active)) || ($kind === 'event_upcoming' && ! $active)) {
            return;
        }
        foreach (User::where('status', 'active')->get() as $user) {
            if (! $this->recipient($user, $details)) {
                continue;
            }
            $id = Uuid::uuid5(Uuid::NAMESPACE_URL, 'inventory:'.$key.':'.$revision.':'.$user->id)->toString();
            $title = match ($kind) {
                'stock' => ($details['status'] ?? '') === 'unknown' ? 'Inventario sin registrar' : (($details['status'] ?? '') === 'pending_reconciliation' ? 'Inventario por conciliar' : ($active ? 'Alerta de existencias' : 'Existencias recuperadas')),'inconsistency' => 'Inconsistencia de inventario','event_upcoming' => 'Evento próximo con faltantes',default => $active ? 'Evento pendiente de abastecimiento' : 'Abastecimiento del evento actualizado'
            };
            $body = $kind === 'inconsistency' ? 'El saldo físico, el Kardex o las reservas requieren reconciliación.' : ($kind === 'stock' ? $details['product_name'].': '.match ($details['status'] ?? '') {
                'unknown' => 'falta verificar el inventario físico; no se declara agotado.', 'pending_reconciliation' => 'hay mercancía entregada pendiente de conciliación física.', default => $details['stock']['available_stock'].' disponibles.'
            } : 'Evento #'.$details['event_id'].' · '.$details['supply']['event_date'].'. '.$details['supply']['label'].'. Reservadas: '.$details['supply']['reserved'].'. Faltantes: '.$details['supply']['missing'].'.');
            DB::table('notifications')->insertOrIgnore(['id' => $id, 'type' => 'inventory_supply', 'notifiable_type' => $user->getMorphClass(), 'notifiable_id' => $user->id, 'data' => json_encode(['title' => $title, 'body' => $body, 'event_id' => $details['event_id'] ?? null, 'product_id' => $details['product_id'] ?? null, 'location_id' => $details['location_id'] ?? null, 'inventory_alert_key' => $key], JSON_THROW_ON_ERROR), 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    private function recipient(User $user, array $details): bool
    {
        $access = app(InventoryAccess::class);
        if (isset($details['event_id'])) {
            $scope = app(\App\Services\AuthorizationScopes\WarehouseScope::class);
            if ($access->allows($user, 'events.view')) {
                if (! $scope->restricted($user)) {
                    return true;
                }
                $ids = $scope->ids($user);
                if (in_array($details['supply']['location_id'] ?? null, $ids, true)) {
                    return true;
                }
                foreach ($details['supply']['requirements'] ?? [] as $r) {
                    foreach ($r['allocations'] as $a) {
                        if (in_array((int) $a->warehouse_location_id, $ids, true)) {
                            return true;
                        }
                    }
                }
            }

            return $access->allows($user, 'events.view_assigned') && DB::table('employee_event')->join('employees', 'employees.id', '=', 'employee_id')->where('event_id', $details['event_id'])->where('employees.user_id', $user->id)->where('employees.status', 'active')->exists();
        }
        if (! $access->allows($user, 'inventory.view')) {
            return false;
        }
        $scope = app(\App\Services\AuthorizationScopes\WarehouseScope::class);

        return ! $scope->restricted($user) || in_array($details['location_id'], $scope->ids($user), true);
    }

    public function scan(int $actor): array
    {
        return app(InventoryTransaction::class)->run(function () use ($actor) {
            $user = User::findOrFail($actor);
            app(InventoryAccess::class)->authorize($user, 'inventory.view');
            $scope = app(\App\Services\AuthorizationScopes\WarehouseScope::class);
            $restricted = $scope->restricted($user);
            $scopeIds = $scope->ids($user);
            foreach (DB::table('inventory_locations')->where('active', true)->whereIn('type', ['warehouse', 'stand'])->when($restricted, fn ($q) => $q->whereIn('id', $scopeIds))->get() as $location) {
                foreach (Product::where('active', true)->where('tracks_inventory', true)->pluck('id') as $product) {
                    $this->stock($product, $location->id, $actor);
                }
            }
            foreach (DB::table('events')->where('inventory_automation', true)->whereNotIn('status', ['closed', 'cancelled'])->when($restricted, fn ($q) => $q->whereIn('inventory_location_id', $scopeIds))->pluck('id') as $event) {
                $this->event($event);
            }
            $health = app(InventoryNeedsService::class)->reconcile(User::findOrFail($actor), null);
            $activeKeys = [];
            foreach ($health['issues'] as $issue) {
                $key = 'inconsistency:'.$issue['product_id'].':'.$issue['location_id'];
                $activeKeys[] = $key;
                $this->persist($key, 'inconsistency', 'critical', true, json_encode($issue), $issue, $actor);
            }
            foreach (DB::table('inventory_alert_states')->where('kind', 'inconsistency')->where('active', true)->whereNotIn('key', $activeKeys)->when($restricted, fn ($q) => $q->whereIn('location_id', $scopeIds))->get() as $old) {
                $this->persist($old->key, 'inconsistency', 'info', false, 'resolved', InventoryData::json($old->details), $actor);
            }
            app(InventoryTransaction::class)->flushStock();
            app(InventoryTransaction::class)->flushAlerts();

            return ['active_alerts' => DB::table('inventory_alert_states')->where('active', true)->when($restricted, fn ($q) => $q->where(fn ($q) => $q->whereIn('location_id', $scopeIds)->orWhereIn('event_id', DB::table('events')->whereIn('inventory_location_id', $scopeIds)->select('id'))))->count()];
        });
    }
}

<?php

namespace App\Services\Inventory;

use Illuminate\Support\Facades\DB;

/** One DB lock orders cross-product reservation changes; no process-local mutex. */
class InventoryTransaction
{
    private int $depth = 0;

    private array $dirty = [];

    private array $alerts = [];

    public function run(callable $callback, int $attempts = 3): mixed
    {
        return DB::transaction(function () use ($callback) {
            $root = $this->depth === 0;
            if ($root) {
                // SQLite ignores FOR UPDATE; acquire its write lock before any stock reads.
                if (DB::connection()->getDriverName() === 'sqlite') {
                    DB::table('inventory_supply_control')->where('id', 1)->update(['id' => 1]);
                }
                DB::table('inventory_supply_control')->where('id', 1)->lockForUpdate()->firstOrFail();
                $this->dirty = [];
                $this->alerts = [];
            }
            $saved = $this->dirty;
            $savedAlerts = $this->alerts;
            $this->depth++;
            try {
                $result = $callback();
                if ($root) {
                    // Flush before commit, after dispatch/return/allocation statuses are final.
                    $this->flushStock();
                    $this->flushAlerts();

                }

                return $result;
            } catch (\Throwable $e) {
                $this->dirty = $saved;
                $this->alerts = $savedAlerts;
                throw $e;
            } finally {
                $this->depth--;
                if ($root) {
                    $this->dirty = [];
                    $this->alerts = [];
                }
            }
        }, $attempts);
    }

    public function active(): bool
    {
        return $this->depth > 0;
    }

    public function alert(array $alert): void
    {
        $key = $alert['kind'] === 'event' ? 'event:'.$alert['event'] : 'stock:'.$alert['product'].':'.$alert['location'];
        $this->alerts[$key] = $alert;
    }

    public function flushAlerts(): void
    {
        $alerts = $this->alerts;
        $this->alerts = [];
        foreach ($alerts as $alert) {
            if ($alert['kind'] === 'event') {
                app(InventoryAlertService::class)->event($alert['event'], false);
            } else {
                app(InventoryAlertService::class)->stock($alert['product'], $alert['location'], $alert['actor'], false);
            }
        }
    }

    public function flushStock(): void
    {
        while ($this->dirty) {
            $batch = $this->dirty;
            $this->dirty = [];
            app(InventorySupplyService::class)->refresh($batch);
        }
    }

    public function stock(int $product, int $location, int $actor): void
    {
        $this->dirty[$product.':'.$location] = ['product_id' => $product, 'location_id' => $location, 'actor_id' => $actor];
    }
}

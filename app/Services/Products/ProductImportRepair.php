<?php

namespace App\Services\Products;

use App\Models\User;
use App\Services\Inventory\AuditService;
use App\Services\Inventory\InventoryAccess;
use App\Services\Inventory\InventoryData;
use App\Services\Inventory\InventoryTransaction;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class ProductImportRepair
{
    private ?array $referenceColumns = null;

    public function diagnose(string $file): array
    {
        $parsed = app(ProductCsvFormat::class)->parse($file);
        $conflicts = $parsed['errors'];
        $groups = [];
        $products = [];
        $meta = [];
        $relations = $this->relations();
        foreach ($parsed['items'] as $i) {
            $m = DB::table('product_csv_variants')->where('reference', $i['ref'])->first();
            $p = $m ? DB::table('products')->where('id', $m->product_id)->first() : null;
            if (! $m || ! $p || $m->handle !== $i['handle'] || ($p->sku && $p->sku !== $i['ref'])) {
                $conflicts[] = ['ref' => $i['ref'], 'message' => 'No coincide exactamente REF, Handle e identidad del producto importado.'];

                continue;
            }
            $products[$p->id] = (array) $p;
            $meta[$m->id] = (array) $m;
            $uses = [];
            foreach ($relations as [$table,$column]) {
                $n = DB::table($table)->where($column, $p->id)->count();
                if ($n) {
                    $uses[$table.'.'.$column] = $n;
                }
            }
            $groups[$i['handle']]['handle'] = $i['handle'];
            $groups[$i['handle']]['name'] = $i['base_name'];
            $groups[$i['handle']]['items'][] = $i;
            $groups[$i['handle']]['presentations'][] = ['old_product_id' => $p->id, 'reference' => $i['ref'], 'price' => $p->sale_price, 'cost' => $p->purchase_cost, 'barcode' => $m->barcode, 'unit' => $p->unit, 'image_url' => $p->image_url, 'balances' => DB::table('inventory_balances')->where('product_id', $p->id)->get()->toArray(), 'relations' => $uses];
        }
        foreach ($groups as &$g) {
            $existing = app(ProductCatalogGrouping::class)->ready() ? DB::table('products')->where('catalog_handle', $g['handle'])->value('id') : null;
            $g['target_product_id'] = $existing ?? min(array_column($g['presentations'], 'old_product_id'));
            $g['redundant_catalog_ids'] = array_values(array_filter(array_column($g['presentations'], 'old_product_id'), fn ($id) => $id !== $g['target_product_id']));
            $g['inventory_policy'] = 'independent_preserved';
            foreach ($g['presentations'] as $v) {
                $p = $products[$v['old_product_id']];
                if (($p['catalog_parent_id'] ?? null) && $p['catalog_parent_id'] != $g['target_product_id']) {
                    $conflicts[] = ['ref' => $v['reference'], 'message' => 'Principal ya asignado a otro grupo.'];
                }$existingPresentation = DB::table('product_presentations')->where('sku', $v['reference'])->first();
                if ($existingPresentation && ((int) $existingPresentation->product_id !== (int) $g['target_product_id'] || (int) ($existingPresentation->inventory_product_id ?? 0) !== $v['old_product_id'])) {
                    $conflicts[] = ['ref' => $v['reference'], 'message' => 'La REF pertenece a otra presentación.'];
                }
            }
        }unset($g);
        ksort($products);
        ksort($meta);
        $operational = $this->operationalState(array_keys($products));
        foreach ($groups as &$group) {
            $root = $products[$group['target_product_id']] ?? [];
            $group['pending_catalog_ids'] = [];
            $group['needs_changes'] = empty($root['catalog_handle']);
            foreach ($group['presentations'] as $v) {
                $row = $products[$v['old_product_id']];
                $m = collect($meta)->firstWhere('product_id', $v['old_product_id']);
                if (empty($m['presentation_id'])) {
                    $group['needs_changes'] = true;
                }if ($v['old_product_id'] !== $group['target_product_id'] && (($row['catalog_parent_id'] ?? null) != $group['target_product_id'] || empty($row['catalog_archived_at']))) {
                    $group['pending_catalog_ids'][] = $v['old_product_id'];
                    $group['needs_changes'] = true;
                }
            }
        }unset($group);
        $state = ['products' => $products, 'metadata' => $meta, 'presentations' => Schema::hasColumn('product_presentations', 'inventory_product_id') ? DB::table('product_presentations')->whereIn('inventory_product_id', array_keys($products))->orderBy('id')->get()->toArray() : [], 'operations' => $operational];

        return ['version' => 1, 'file_hash' => hash_file('sha256', $file), 'expected_hash' => hash('sha256', json_encode(['file_hash' => hash_file('sha256', $file), 'state' => $state], JSON_THROW_ON_ERROR)), 'source_rows' => $parsed['source_rows'], 'main_products' => count($groups), 'presentations' => count($products), 'pending_groups' => count(array_filter($groups, fn ($g) => $g['needs_changes'])), 'redundant_catalog_records' => array_sum(array_map(fn ($g) => count($g['pending_catalog_ids']), $groups)), 'conflicts' => $conflicts, 'groups' => array_values($groups), 'state' => $state];
    }

    public function apply(string $file, User $actor, string $expected, string $backup, string $reason): array
    {
        app(InventoryAccess::class)->authorize($actor, 'products.manage');
        app(InventoryAccess::class)->authorize($actor, 'system.setup');
        InventoryData::assert(trim($reason) !== '', 'Se requiere motivo.');
        InventoryData::assert(app(ProductCatalogGrouping::class)->ready(), 'Aplica primero la migración de consolidación.');
        $manifest = $this->verifyBackup($backup);

        return app(InventoryTransaction::class)->run(function () use ($file, $actor, $expected, $manifest, $reason) {
            $refs = array_column(app(ProductCsvFormat::class)->parse($file)['items'], 'ref');
            $ids = DB::table('product_csv_variants')->whereIn('reference', $refs)->orderBy('product_id')->lockForUpdate()->get()->pluck('product_id');
            DB::table('products')->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get();
            $plan = $this->diagnose($file);
            InventoryData::assert(! $plan['conflicts'], 'Hay conflictos que requieren revisión manual.');
            $done = DB::table('product_catalog_repairs')->where('file_hash', $plan['file_hash'])->whereNull('reverted_at')->where('after_hash', $plan['expected_hash'])->first();
            if ($done) {
                return InventoryData::json($done->result) + ['replayed' => true];
            }
            if ($plan['pending_groups'] === 0) {
                return ['repair_id' => null, 'replayed' => true, 'already_consolidated' => true, 'main_products' => $plan['main_products'], 'presentations' => $plan['presentations'], 'archived_catalog_entries' => 0, 'operations_unchanged' => true, 'after_hash' => $plan['expected_hash']];
            }
            InventoryData::assert(hash_equals($expected, $plan['expected_hash']), 'Los datos cambiaron desde el diagnóstico. Genera otro dry-run.', 'CATALOG_REPAIR_STALE');
            InventoryData::assert(($manifest['file_hash'] ?? null) === $plan['file_hash'], 'El respaldo no corresponde al archivo CSV revisado.');
            InventoryData::assert(($manifest['plan_hash'] ?? null) === $expected, 'El respaldo no corresponde al diagnóstico revisado.');
            DB::table('products')->whereIn('id', array_keys($plan['state']['products']))->orderBy('id')->lockForUpdate()->get();
            $id = (string) Str::uuid();
            $before = $plan['state'];
            DB::table('product_catalog_repairs')->insert(['id' => $id, 'actor_id' => $actor->id, 'file_hash' => $plan['file_hash'], 'before_hash' => $expected, 'after_hash' => $expected, 'backup_hash' => $manifest['sha256'], 'reason' => $reason, 'before_state' => json_encode($before, JSON_THROW_ON_ERROR), 'result' => '{}', 'created_at' => now(), 'updated_at' => now()]);
            $map = [];
            foreach ($plan['groups'] as $g) {
                if (! $g['needs_changes']) {
                    continue;
                }
                $ids = [];
                foreach ($g['presentations'] as $p) {
                    $ids[$p['reference']] = $p['old_product_id'];
                }$map += app(ProductCatalogGrouping::class)->attach($g['items'], $ids, $id);
            }
            $after = $this->diagnose($file);
            InventoryData::assert($before['operations'] === $after['state']['operations'], 'Cambió el historial operativo durante la reparación.');
            $result = ['repair_id' => $id, 'main_products' => $plan['main_products'], 'presentations' => $plan['presentations'], 'archived_catalog_entries' => $plan['redundant_catalog_records'], 'mapping' => $map, 'operations_unchanged' => true, 'after_hash' => $after['expected_hash']];
            DB::table('product_catalog_repairs')->where('id', $id)->update(['after_hash' => $after['expected_hash'], 'result' => json_encode($result, JSON_THROW_ON_ERROR), 'updated_at' => now()]);
            app(AuditService::class)->record($actor->id, 'catalog_import_repaired', 'product_catalog_repair', 0, ['repair_id' => $id, 'file_hash' => $plan['file_hash'], 'before_hash' => $expected, 'after_hash' => $after['expected_hash']]);

            return $result;
        });
    }

    public function revert(string $id, string $file, User $actor, string $expected, string $reason): array
    {
        app(InventoryAccess::class)->authorize($actor, 'system.setup');
        app(InventoryAccess::class)->authorize($actor, 'products.manage');
        InventoryData::assert(trim($reason) !== '', 'Se requiere motivo.');

        return app(InventoryTransaction::class)->run(function () use ($id, $file, $actor, $expected, $reason) {
            $run = DB::table('product_catalog_repairs')->where('id', $id)->lockForUpdate()->first();
            abort_unless($run, 404);
            if ($run->reverted_at) {
                return ['repair_id' => $id, 'reverted' => true, 'replayed' => true];
            }$now = $this->diagnose($file);
            InventoryData::assert($now['expected_hash'] === $expected && $run->after_hash === $expected, 'El catálogo cambió desde la reparación; requiere revisión manual.');
            $before = InventoryData::json($run->before_state);
            foreach ($before['products'] as $p) {
                DB::table('products')->where('id', $p['id'])->update(['catalog_parent_id' => $p['catalog_parent_id'] ?? null, 'catalog_handle' => $p['catalog_handle'] ?? null, 'catalog_name' => $p['catalog_name'] ?? null, 'catalog_archived_at' => $p['catalog_archived_at'] ?? null]);
            }
            // Keep created presentations and the permanent mapping as tombstones; never delete referenced IDs.
            DB::table('product_catalog_mappings')->where('repair_id', $id)->update(['active' => false, 'updated_at' => now()]);
            foreach ($before['metadata'] as $m) {
                DB::table('product_csv_variants')->where('id', $m['id'])->update(['presentation_id' => $m['presentation_id'] ?? null]);
            }DB::table('product_presentations')->whereIn('inventory_product_id', array_keys($before['products']))->update(['is_active' => false, 'updated_at' => now()]);
            foreach ($before['presentations'] as $p) {
                DB::table('product_presentations')->where('id', $p['id'])->update((array) $p);
            }
            DB::table('product_catalog_repairs')->where('id', $id)->update(['reverted_at' => now(), 'updated_at' => now()]);
            app(AuditService::class)->record($actor->id, 'catalog_import_reverted', 'product_catalog_repair', 0, ['repair_id' => $id, 'reason' => $reason]);

            return ['repair_id' => $id, 'reverted' => true];
        });
    }

    public function verifyBackup(string $file): array
    {
        return app(ProductCatalogBackup::class)->verify($file);
    }

    private function relations(): array
    {
        if ($this->referenceColumns !== null) {
            return $this->referenceColumns;
        }
        $relations = [];
        foreach (Schema::getTables(Schema::getCurrentSchemaName()) as $table) {
            $name = $table['name'];
            foreach (Schema::getColumnListing($name) as $col) {
                if (preg_match('/(^|_)product_id$/', $col) && ! in_array($name, ['products', 'product_csv_variants', 'product_presentations', 'product_catalog_mappings'])) {
                    $relations[] = [$name, $col];
                }
            }
        }

        return $this->referenceColumns = $relations;
    }

    private function operationalState(array $ids): array
    {
        $state = [];
        foreach ($this->relations() as [$table,$col]) {
            $rows = DB::table($table)->whereIn($col, $ids)->get()->map(fn ($r) => (array) $r)->all();
            usort($rows, fn ($a, $b) => json_encode($a) <=> json_encode($b));
            $state[$table.'.'.$col] = ['count' => count($rows), 'hash' => hash('sha256', json_encode($rows, JSON_THROW_ON_ERROR))];
        }foreach (['sales', 'cashier_receipts', 'commercial_accounts', 'commercial_operations', 'commercial_lines', 'commercial_applications', 'commercial_ledger', 'commercial_cuts'] as $table) {
            if (Schema::hasTable($table)) {
                $rows = DB::table($table)->orderBy('id')->get();
                $state[$table] = ['count' => $rows->count(), 'hash' => hash('sha256', json_encode($rows, JSON_THROW_ON_ERROR))];
            }
        }

        return $state;
    }
}

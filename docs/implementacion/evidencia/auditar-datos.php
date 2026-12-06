<?php

/** Read-only, anonymized evidence. Run from repo root: php .../auditar-datos.php > report.json */
require dirname(__DIR__, 3).'/vendor/autoload.php';
$app = require dirname(__DIR__, 3).'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

$db = DB::connection();
if ($db->getDriverName() !== 'mysql') {
    throw new RuntimeException('Este colector requiere MySQL para imponer transacción READ ONLY.');
}
$db->statement('SET TRANSACTION READ ONLY');
$db->beginTransaction();
try {
    $all = array_column(Schema::getTables($db->getDatabaseName()), 'name');
    sort($all);
    $names = array_values(array_filter($all, fn ($t) => preg_match('/^(products$|productables$|product_|packages$|package_|inventories$|equipment_|effects$|colors$|attribute_definitions$|price_|client|categor|inventory_|pos_|sale|operational_sale|cashier_|commercial_|event|requirement_|mobile_|users$|roles$|user_role$|role_permissions$|user_permission|authorization_|equipments$|payment|purchase|employee)/', $t)));
    $schema = [];
    $samples = [];
    $tokens = [];
    $token = function ($table, $id) use (&$tokens) {
        if ($id === null) {
            return null;
        }
        $tokens[$table] ??= [];
        return $tokens[$table][(string) $id] ??= $table.':anon-'.(count($tokens[$table]) + 1);
    };
    // Free text, names, dates, addresses, codes, attachments and JSON payloads are never sampled.
    // Numeric values are classified before output; exact prices, money and physical quantities are never exported.
    $flags = ['active','is_active','is_sellable','tracks_inventory','tracks_individual_assets','requires_document_review','equivalence_verified','inventory_automation','can_report','can_receive','enabled','permissions_configured'];
    $states = ['status','type','mode','method','inventory_mode','price_tier','kind','movement_type','logistics_status'];
    $metrics = ['sale_price','price','price_package','price_wholesale_package','price_distributor','quantity','amount_cents','multiplier_to_base'];
    $knownRefs = ['client_id'=>'clients','catalog_parent_id'=>'products','inventory_product_id'=>'products','product_presentetion_id'=>'product_presentations','presentation_id'=>'product_presentations','warehouse_location_id'=>'inventory_locations','location_id'=>'inventory_locations','from_location_id'=>'inventory_locations','to_location_id'=>'inventory_locations','created_by'=>'users','received_by'=>'users','owner_id'=>'users','principal_id'=>'users','user_id'=>'users','role_id'=>'roles','product_id'=>'products','client_type_id'=>'client_types','price_list_id'=>'price_lists','sale_id'=>'sales','account_id'=>'commercial_accounts','event_id'=>'events','employee_id'=>'employees'];
    foreach ($names as $table) {
        $columns = Schema::getColumns($table);
        $keys = Schema::getForeignKeys($table);
        $refs = $knownRefs;
        foreach ($keys as $key) {
            if (count($key['columns']) === 1) {
                $refs[$key['columns'][0]] = $key['foreign_table'];
            }
        }
        $columnNames = array_column($columns, 'name');
        $schema[$table] = [
            'rows' => DB::table($table)->count(),
            'columns' => array_map(fn ($c) => ['name'=>$c['name'],'type'=>$c['type'],'nullable'=>$c['nullable']], $columns),
            'foreign_keys' => array_map(fn ($k) => array_intersect_key($k, array_flip(['columns','foreign_table','foreign_columns','on_update','on_delete'])), $keys),
            'indexes' => array_map(fn ($k) => array_intersect_key($k, array_flip(['columns','unique','primary'])), Schema::getIndexes($table)),
        ];
        $selected = array_values(array_intersect($columnNames, array_unique(array_merge(['id'], array_keys($refs), $flags, $states, $metrics))));
        if (! $selected) {
            continue;
        }
        $query = DB::table($table)->select($selected)->limit(3);
        if (in_array('id', $columnNames)) {
            $query->orderBy('id');
        } else {
            $query->orderBy($selected[0]);
        }
        $samples[$table] = $query->get()->map(function ($row) use ($table, $token, $refs, $flags, $states, $metrics) {
            $out = [];
            foreach ((array) $row as $col => $value) {
                if ($col === 'id') {
                    $out['anonymous_id'] = $token($table, $value);
                } elseif (isset($refs[$col])) {
                    $out[$col] = $token($refs[$col], $value);
                } elseif (in_array($col, $flags)) {
                    $out[$col] = $value === null ? null : (bool) $value;
                } elseif (in_array($col, $metrics)) {
                    $out[$col.'_state'] = $value === null ? 'null' : ((float) $value > 0 ? 'positive' : ((float) $value < 0 ? 'negative' : 'zero'));
                } elseif (in_array($col, $states)) {
                    // Enum-like values only: mask unexpected user-supplied text.
                    $out[$col] = $value === null ? null : (preg_match('/^[a-z_]{1,35}$/D', (string) $value) ? $value : '[redacted]');
                }
            }
            return $out;
        })->all();
    }
    $integrity = [];
    foreach ($schema as $table => $info) {
        foreach ($info['foreign_keys'] as $fk) {
            if (count($fk['columns']) !== 1 || count($fk['foreign_columns']) !== 1) {
                continue;
            }
            $col = $fk['columns'][0];
            $ref = $fk['foreign_table'];
            $refCol = $fk['foreign_columns'][0];
            $integrity[$table.'.'.$col.' -> '.$ref.'.'.$refCol] = DB::table($table.' as source')->leftJoin($ref.' as target', 'source.'.$col, '=', 'target.'.$refCol)->whereNotNull('source.'.$col)->whereNull('target.'.$refCol)->count();
        }
    }
    $applied = DB::table('migrations')->pluck('migration')->all();
    $pending = [];
    foreach (glob(dirname(__DIR__, 3).'/database/migrations/*.php') as $path) {
        $name = basename($path, '.php');
        if (! in_array($name, $applied)) {
            $pending[] = $name;
        }
    }
    $probes = [];
    $actor = \App\Models\User::query()->select(['id', 'role_id', 'status'])->whereIn('role_id', DB::table('roles')->whereIn('name', ['root', 'admin'])->select('id'))->where('status', 'active')->first();
    if ($actor) {
        auth()->setUser($actor);
        $checks = [
            'cashier_context_read' => fn () => app(\App\Services\Cashier\CashierService::class)->context($actor, ['q'=>'']),
            'search_families_read' => fn () => app(\App\Services\Products\ProductSearchCatalog::class)->families($actor),
            'search_terms_read' => fn () => app(\App\Services\Products\ProductSearchCatalog::class)->show($actor, (int) DB::table('products')->whereNull('catalog_parent_id')->value('id')),
            'draft_service_resolution' => fn () => app(\App\Services\Cashier\PosDraftService::class),
        ];
        foreach ($checks as $name => $check) {
            try {
                $check();
                $probes[$name] = ['result'=>'ok'];
            } catch (Throwable $error) {
                $probes[$name] = ['result'=>'error','class'=>$error::class,'sqlstate'=>$error instanceof \Illuminate\Database\QueryException ? $error->getCode() : null];
            }
        }
    }
    $expected = ['product_families','product_family_product','product_search_misses','pos_drafts','pos_draft_items','pos_regularization_issues'];
    $report = [
        'audit_date'=>'2026-12-06','environment'=>'local configured MySQL; no credentials or host exported',
        'read_only'=>true,'sampling'=>'first 3 rows per table; anonymous reference tokens shared only within this report; no free text or exact amounts',
        'read_only_probes'=>$probes,'expected_tables_absent'=>array_values(array_diff($expected, $all)),
        'client_types'=>DB::table('client_types')->orderBy('id')->get(['id','name'])->all(),
        'role_catalog'=>DB::table('roles')->orderBy('id')->get(['id','name'])->all(),
        'table_inventory'=>$all,'schema'=>$schema,'representative_samples'=>$samples,
        'declared_fk_orphan_counts'=>$integrity,'pending_migrations'=>$pending,
    ];
    echo json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR).PHP_EOL;
} finally {
    $db->rollBack();
}

<?php

require getcwd().'/vendor/autoload.php';
$app = require getcwd().'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

if (! $app->environment('local') || DB::connection()->getDriverName() !== 'mysql') {
    throw new RuntimeException('Solo MySQL local.');
}
DB::statement('SET TRANSACTION READ ONLY');
DB::beginTransaction();
try {
    $types = DB::table('client_types')->orderBy('id')->get(['id', 'name', 'price_list_id']);
    $references = [];
    $foreignKeys = [];
    foreach (Schema::getTables(DB::connection()->getDatabaseName()) as $t) {
        $table = $t['name'];
        $columns = array_column(Schema::getColumns($table), 'name');
        if (in_array('client_type_id', $columns, true)) {
            $counts = DB::table($table)->whereNotNull('client_type_id')->groupBy('client_type_id')->selectRaw('client_type_id,COUNT(*) as count')->pluck('count', 'client_type_id');
            $references[$table] = $counts->all();
        }
        foreach (Schema::getForeignKeys($table) as $fk) {
            if ($fk['foreign_table'] === 'client_types') {
                $foreignKeys[] = ['table' => $table, 'constraint' => $fk['name'], 'columns' => $fk['columns'], 'on_delete' => $fk['on_delete']];
            }
        }
    }
    $modes = Schema::hasColumn('commercial_operations', 'client_type_id') ? DB::table('commercial_operations')->whereIn('client_type_id', [2, 5])->groupBy('client_type_id', 'mode')->selectRaw('client_type_id, mode, COUNT(*) as count')->get() : [];
    echo json_encode(['date' => '2026-12-06', 'environment' => 'local', 'read_only' => true, 'types' => $types, 'direct_references' => $references, 'foreign_keys' => $foreignKeys, 'commercial_modes_for_types_2_and_5' => $modes, 'policy' => 'RN-001: real database types, no remapping or deletion; commercial modes independent', 'limitations' => ['Counts cover typed columns and declared foreign keys, not arbitrary historical text or JSON snapshots.', 'Empty counts never authorize deletion or migration.'], 'writes' => 0], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE).PHP_EOL;
} finally {
    DB::rollBack();
}

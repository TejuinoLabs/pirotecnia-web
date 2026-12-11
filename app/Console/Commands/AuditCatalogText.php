<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class AuditCatalogText extends Command
{
    protected $signature = 'catalog:audit-text';

    protected $description = 'Detecta texto dañado en catálogo y solicitudes sin modificar información histórica.';

    public function handle(): int
    {
        $this->info('Solo lectura. Los caracteres de reemplazo no permiten reconstruir el texto original.');
        $total = 0;
        foreach (['products' => ['name', 'catalog_name', 'description'], 'product_presentations' => ['name'], 'product_csv_variants' => ['base_name', 'options'], 'public_catalog_requests' => ['items']] as $table => $fields) {
            foreach (DB::table($table)->select(['id', ...$fields])->orderBy('id')->cursor() as $row) {
                foreach ($fields as $field) {
                    $value = (string) ($row->$field ?? '');
                    if (! mb_check_encoding($value, 'UTF-8') || str_contains($value, "\u{FFFD}") || preg_match('/Ã[\x{0080}-\x{00BF}]|Â[\x{0080}-\x{00BF}]/u', $value)) {
                        $this->line($table.' #'.$row->id.' · '.$field.' · requiere cotejo con fuente original');
                        $total++;
                    }
                }
            }
        }
        $this->line('Campos señalados para revisión: '.$total);

        return self::SUCCESS;
    }
}

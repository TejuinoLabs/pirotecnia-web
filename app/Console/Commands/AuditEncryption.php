<?php

namespace App\Console\Commands;

use App\Services\Security\EncryptionDiagnostics;
use Illuminate\Console\Command;

class AuditEncryption extends Command
{
    protected $signature = 'security:encryption-audit {--additional : Incluye las columnas cifradas conocidas de pagos, credenciales y POS} {--json : Salida estructurada sin valores sensibles}';

    protected $description = 'Diagnóstico de cifrado de solo lectura: configuración segura y conteos de registros autenticables';

    public function handle(EncryptionDiagnostics $diagnostics): int
    {
        $config = $diagnostics->configuration();
        $columns = $diagnostics->inspect((bool) $this->option('additional'));
        $failed = array_sum(array_column($columns, 'unreadable'));
        if ($this->option('json')) {
            $this->line(json_encode(['configuration' => $config, 'columns' => $columns, 'unreadable_fields' => $failed], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        } else {
            $this->table(['Configuración', 'Estado'], collect($config)->map(fn ($v, $k) => [$k, is_bool($v) ? ($v ? 'sí' : 'no') : ($v ?? 'no comprobado')])->all());
            $this->table(['Tabla', 'Columna', 'Revisados', 'Legibles', 'No autenticables', 'MAC inválido', 'Otros fallos', 'Sobre válido sin autenticar'], array_map('array_values', $columns));
            if ($failed) {
                $this->error('Hay datos que no se autentican con las claves configuradas. No se modificó ningún registro. Se requiere investigar la clave de origen o la integridad de su copia.');
            }
        }

        return $failed || ! $config['key_length_valid'] || ! $config['round_trip_ok'] ? self::FAILURE : self::SUCCESS;
    }
}

<?php

namespace App\Console\Commands;

use App\Services\Cashier\PosCustomerService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class AuditPosImprovements extends Command
{
    protected $signature = 'pos:audit-improvements';

    protected $description = 'Diagnóstico de solo lectura para carritos heredados, teléfonos duplicados y valoración pendiente.';

    public function handle(): int
    {
        $this->info('Diagnóstico de solo lectura; no reasigna carritos ni modifica teléfonos.');
        $legacy = DB::table('pos_drafts')->when(Schema::hasColumn('pos_drafts', 'device_id'), fn ($q) => $q->whereNull('device_id'))->whereIn('status', ['open', 'suspended', 'payment_pending'])->selectRaw('status, COUNT(*) as total')->groupBy('status')->get();
        $this->table(['Estado de borrador', 'Cantidad sin dispositivo'], $legacy->map(fn ($r) => [$r->status, $r->total])->all());
        $duplicates = DB::table('clients')->get(['phone'])->groupBy(fn ($r) => PosCustomerService::phoneKey($r->phone))->filter(fn ($group, $key) => $key !== '' && $group->count() > 1);
        $this->line('Grupos de teléfonos duplicados por revisar: '.$duplicates->count());
        if (Schema::hasColumn('commercial_operations', 'pricing_status')) {
            $this->line('Entregas pendientes de valoración: '.DB::table('commercial_operations')->where('type', 'delivery')->whereNotNull('confirmed_at')->where('pricing_status', '!=', 'valued')->count());
        }

        return self::SUCCESS;
    }
}

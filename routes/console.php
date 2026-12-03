<?php

\Illuminate\Support\Facades\Artisan::command('admin:prune-media', function () {
    $this->info('Archivos huérfanos eliminados: '.app(\App\Services\Admin\AdminMediaService::class)->prune());
})->purpose('Elimina medios administrativos sin referencia con más de 24 horas')->daily();

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote')->everyMinute();

Artisan::command('mobile:prune-attachments', function () {
    $count = 0;
    \Illuminate\Support\Facades\DB::table('mobile_attachments')->where('expires_at', '<=', now())->orderBy('id')->chunkById(100, function ($files) use (&$count) {
        foreach ($files as $file) {
            if (\Illuminate\Support\Facades\Storage::disk('local')->exists($file->path)) {
                if (\Illuminate\Support\Facades\Storage::disk('local')->delete($file->path)) {
                    $count++;
                }
            }
        }
    });
    $this->info('Adjuntos vencidos eliminados: '.$count.'. Se conservan sus metadatos de auditoría.');
})->purpose('Eliminar archivos móviles vencidos conservando referencias y tombstones')->daily()->withoutOverlapping();

Artisan::command('mobile:upgrade-protocol {event : ID del evento} {--apply : Aplicar el plan revisado} {--actor= : ID del administrador} {--expected-version= : Versión revisada del protocolo} {--reason= : Motivo de auditoría}', function () {
    $service = app(\App\Services\Mobile\MobileProtocolUpgradeService::class);
    $event = (int) $this->argument('event');
    if (! $this->option('apply')) {
        $this->line(json_encode($service->plan($event), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

        return;
    }
    if (! $this->option('actor') || $this->option('expected-version') === null || ! trim($this->option('reason') ?? '')) {
        $this->error('Aplicar requiere --actor, --expected-version y --reason.');

        return 1;
    }
    $result = $service->apply($event, \App\Models\User::findOrFail((int) $this->option('actor')), (int) $this->option('expected-version'), $this->option('reason'));
    $this->line(json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
})->purpose('Revisar o actualizar explícitamente el protocolo sin perder registros existentes');

Artisan::command('inventory:prune-captures', function () {
    $days = max(1, (int) config('intelligent_inventory.draft_retention_days'));
    $count = 0;
    DB::table('inventory_capture_drafts')->whereIn('status', ['draft', 'processing', 'needs_information', 'pending_confirmation', 'processing_error', 'cancelled', 'rejected'])->where('updated_at', '<', now()->subDays($days))->orderBy('id')->chunkById(100, function ($rows) use (&$count, $days) {
        foreach ($rows as $row) {
            DB::transaction(function () use ($row, &$count, $days) {
                $draft = DB::table('inventory_capture_drafts')->where('id', $row->id)->lockForUpdate()->first();
                if (! in_array($draft->status, ['draft', 'processing', 'needs_information', 'pending_confirmation', 'processing_error', 'cancelled', 'rejected'], true) || $draft->updated_at >= now()->subDays($days)->toDateTimeString()) return;
                foreach (DB::table('inventory_capture_evidence')->where('draft_id', $draft->id)->get() as $file) {
                    Storage::disk('local')->delete($file->path);
                    // Keep hashes and references as tombstones; confirmed evidence is never pruned.
                    DB::table('inventory_capture_evidence')->where('id', $file->id)->update(['transcription' => null]);
                }
                DB::table('inventory_capture_drafts')->where('id', $draft->id)->update(['status' => 'cancelled', 'conversation' => '[]', 'proposal' => null, 'interpretation' => null, 'updated_at' => now()]);
                $count++;
            });
        }
    });
    $this->info('Borradores vencidos depurados: '.$count);
})->daily()->withoutOverlapping();

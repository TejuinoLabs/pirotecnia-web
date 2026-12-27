<?php

\Illuminate\Support\Facades\Artisan::command('admin:prune-media', function () {
    $this->info('Archivos huérfanos eliminados: '.app(\App\Services\Admin\AdminMediaService::class)->prune());
})->purpose('Elimina medios administrativos sin referencia con más de 24 horas')->daily();

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

Artisan::command('event-operations:maintain {--actor=}', function () {
    $actor = $this->option('actor') ? \App\Models\User::findOrFail((int) $this->option('actor')) : app(\App\Services\Authorization\AuthorizationService::class)->usersWithPermission('inventory.return')->orderBy('users.id')->get()->first(fn ($user) => ! app(\App\Services\AuthorizationScopes\WarehouseScope::class)->restricted($user));
    if (! $actor) {
        $this->error('Configura una cuenta operativa activa con alcance global o indica --actor.');

        return 1;
    }
    $this->line(json_encode(app(\App\Services\Inventory\EventOperationReminderService::class)->scan($actor), JSON_THROW_ON_ERROR));
    if (! app(\App\Services\AuthorizationScopes\WarehouseScope::class)->restricted($actor)) {
        $day = now(config('event_operations.timezone'))->subDay()->toDateString();
        $result = app(\App\Services\Inventory\EventOperationCutService::class)->freeze($actor, ['request_id' => (string) \Ramsey\Uuid\Uuid::uuid5(\Ramsey\Uuid\Uuid::NAMESPACE_URL, 'event-cut:'.$actor->id.':'.$day), 'day' => $day]);
        $this->info('Corte histórico conservado: '.$result['cut']['id']);
    }
})->purpose('Actualizar pendientes por etapa, vencer propuestas y conservar el corte anterior')->everyFifteenMinutes()->withoutOverlapping();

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
    DB::table('inventory_capture_drafts')->where('context', 'inventory')->whereIn('status', ['draft', 'processing', 'needs_information', 'pending_confirmation', 'processing_error', 'cancelled', 'rejected'])->where('updated_at', '<', now()->subDays($days))->orderBy('id')->chunkById(100, function ($rows) use (&$count, $days) {
        foreach ($rows as $row) {
            DB::transaction(function () use ($row, &$count, $days) {
                $draft = DB::table('inventory_capture_drafts')->where('id', $row->id)->lockForUpdate()->first();
                if (! in_array($draft->status, ['draft', 'processing', 'needs_information', 'pending_confirmation', 'processing_error', 'cancelled', 'rejected'], true) || $draft->updated_at >= now()->subDays($days)->toDateTimeString()) {
                    return;
                }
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

Artisan::command('authorization:audit', function () {
    $schema = \Illuminate\Support\Facades\Schema::class;
    $roleColumns = ['id', 'name'];
    foreach (['active', 'permissions_configured'] as $column) {
        if ($schema::hasColumn('roles', $column)) {
            $roleColumns[] = $column;
        }
    }
    $hasPivot = $schema::hasTable('user_role');
    $without = DB::table('users')->whereNull('role_id');
    if ($hasPivot) {
        $without->whereNotIn('id', DB::table('user_role')->select('user_id'));
    }
    $result = [
        'active_users' => $schema::hasColumn('users', 'status') ? DB::table('users')->where('status', 'active')->count() : DB::table('users')->count(),
        'without_roles' => $without->pluck('id')->all(),
        'roles' => DB::table('roles')->orderBy('id')->get($roleColumns)->all(),
        'duplicate_role_links' => $hasPivot ? DB::table('user_role')->selectRaw('user_id,role_id,COUNT(*) as links')->groupBy('user_id', 'role_id')->havingRaw('COUNT(*) > 1')->get()->all() : [],
        'unknown_grants' => $schema::hasTable('inventory_permissions') ? DB::table('inventory_permissions')->whereNotIn('permission', array_keys(\App\Services\Authorization\PermissionCatalog::all()))->get(['user_id', 'permission'])->all() : [],
        'legacy_public_event_documents' => count(Storage::disk('public')->files('pdf')),
    ];
    $this->line(json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
})->purpose('Audita compatibilidad sin modificar datos ni mostrar credenciales');

Artisan::command('authorization:quarantine-event-pdfs {--apply}', function () {
    $public = Storage::disk('public');
    $private = Storage::disk('local');
    $count = 0;
    foreach ($public->files('pdf') as $path) {
        if (! preg_match('~^pdf/event_[0-9]+\.pdf$~D', $path)) {
            continue;
        }
        $count++;
        if (! $this->option('apply')) {
            continue;
        }
        $bytes = $public->get($path);
        $hash = hash('sha256', $bytes);
        $destination = 'quarantined-event-pdfs/'.basename($path).'.'.$hash;
        if (! $private->put($destination, $bytes) || hash('sha256', $private->get($destination)) !== $hash) {
            throw new \RuntimeException('No se pudo verificar la copia privada. No se elimina el original.');
        }
        if (hash('sha256', $public->get($path)) !== $hash) {
            throw new \RuntimeException('El documento cambió durante la copia. Se conserva el original.');
        }
        if (! $public->delete($path)) {
            throw new \RuntimeException('No se pudo retirar el original público.');
        }
    }
    $this->info(($this->option('apply') ? 'Documentos retirados con copia privada: ' : 'Simulación, documentos públicos detectados: ').$count);
})->purpose('Simula o retira PDFs de eventos heredados conservando copia privada verificada');

Artisan::command('inventory:alerts {--actor=}', function () {
    $actor = $this->option('actor') ? \App\Models\User::findOrFail((int) $this->option('actor')) : \App\Models\User::where('status', 'active')->whereHas('role', fn ($q) => $q->whereIn('name', ['root', 'admin']))->first();
    if (! $actor) {
        $this->error('Se requiere una cuenta administrativa activa para registrar las alertas.');

        return 1;
    }
    app(\App\Services\Inventory\InventoryAccess::class)->authorize($actor, 'inventory.view');
    $this->line(json_encode(app(\App\Services\Inventory\InventoryAlertService::class)->scan($actor->id), JSON_UNESCAPED_UNICODE));
})->purpose('Actualizar alertas persistidas de existencias y eventos sin enviar comunicaciones externas')->hourly()->withoutOverlapping();

Artisan::command('inventory:reconcile {--actor=} {--location=}', function () {
    if (! $this->option('actor')) {
        $this->error('Indica --actor para aplicar sus permisos y alcance.');

        return 1;
    }
    $actor = \App\Models\User::findOrFail((int) $this->option('actor'));
    $this->line(json_encode(app(\App\Services\Inventory\InventoryNeedsService::class)->reconcile($actor, $this->option('location') ? (int) $this->option('location') : null), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
})->purpose('Comparar saldos y Kardex sin modificar ni borrar existencias');

Artisan::command('inventory:adopt-events {--actor=} {--apply}', function () {
    if (! $this->option('actor')) {
        $this->error('Indica --actor con permiso de gestión de eventos.');

        return 1;
    }
    $actor = \App\Models\User::findOrFail((int) $this->option('actor'));
    app(\App\Services\Inventory\InventoryAccess::class)->authorize($actor, 'events.manage');
    $rows = \App\Models\Event::where('inventory_automation', false)->whereNotIn('status', ['cancelled', 'closed', 'draft', 'quote', 'quotation'])->where('event_date', '>=', now(config('mobile.event_timezone'))->startOfDay())->orderBy('event_date')->orderBy('created_at')->get();
    $result = [];
    foreach ($rows as $event) {
        $item = ['event_id' => $event->id, 'date' => $event->event_date];
        if ($this->option('apply')) {
            $item['supply'] = app(\App\Services\Inventory\InventorySupplyService::class)->synchronize($event, $actor->id);
        }$result[] = $item;
    }
    $this->line(json_encode(['applied' => (bool) $this->option('apply'), 'events' => $result], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
})->purpose('Revisar eventos futuros anteriores y activar explícitamente sus reservas sin inventar stock');

Artisan::command('inventory:repair-import {--file=} {--dry-run} {--report=} {--apply} {--actor=} {--expected-hash=} {--backup-manifest=} {--reason=}', function () {
    $file = $this->option('file');
    if (! $file || ! is_readable($file)) {
        $this->error('Indica --file con el CSV original disponible.');

        return 1;
    }
    $service = app(\App\Services\Products\ProductImportRepair::class);
    if ($this->option('apply')) {
        if ($this->option('dry-run') || ! $this->option('actor') || ! $this->option('expected-hash') || ! $this->option('backup-manifest') || ! $this->option('reason')) {
            $this->error('Aplicar requiere --actor, --expected-hash, --backup-manifest y --reason; no se combina con --dry-run.');

            return 1;
        }$result = $service->apply($file, \App\Models\User::findOrFail((int) $this->option('actor')), $this->option('expected-hash'), $this->option('backup-manifest'), $this->option('reason'));
    } else {
        $result = $service->diagnose($file);
    }
    $json = json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    if ($this->option('report')) {
        file_put_contents($this->option('report'), $json);
        chmod($this->option('report'), 0600);
        $this->line(json_encode(collect($result)->except(['groups', 'state', 'mapping'])->all(), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
    } else {
        $this->line($json);
    }

    return ! empty($result['conflicts']) ? 1 : 0;
})->purpose('Diagnóstico sin escrituras o reparación explícita de productos importados, con respaldo y control de cambios');

Artisan::command('inventory:catalog-backup {--file=} {--output=} {--verify=}', function () {
    $service = app(\App\Services\Products\ProductCatalogBackup::class);
    if ($this->option('verify')) {
        $service->verify($this->option('verify'));
        $this->info('Respaldo verificado por hash, firma, tablas y filas.');

        return 0;
    }
    if (! $this->option('file') || ! $this->option('output')) {
        $this->error('Requiere --file del CSV y --output de un archivo privado nuevo.');

        return 1;
    }$m = $service->create($this->option('file'), $this->option('output'));
    $this->line(json_encode(collect($m)->only(['file', 'sha256', 'plan_hash'])->all(), JSON_PRETTY_PRINT));
})->purpose('Respaldar y verificar sin modificar registros; el archivo contiene datos privados de toda la base');

Artisan::command('inventory:revert-import-repair {repair} {--file=} {--actor=} {--expected-hash=} {--reason=} {--apply}', function () {
    if (! $this->option('apply') || ! $this->option('file') || ! $this->option('actor') || ! $this->option('expected-hash') || ! $this->option('reason')) {
        $this->error('La reversión requiere --apply, --file, --actor, --expected-hash y --reason. Conserva IDs y exige un estado sin cambios.');

        return 1;
    }
    $this->line(json_encode(app(\App\Services\Products\ProductImportRepair::class)->revert($this->argument('repair'), $this->option('file'), \App\Models\User::findOrFail((int) $this->option('actor')), $this->option('expected-hash'), $this->option('reason')), JSON_PRETTY_PRINT));
})->purpose('Revertir metadatos de una reparación sin borrar productos ni reescribir operaciones');

Artisan::command('commercial:start-seasons', function () {
    $started = 0;
    DB::table('commercial_accounts')->where('active', true)->where('authorization', 'approved')->orderBy('id')->chunkById(100, function ($accounts) use (&$started) {
        foreach ($accounts as $account) {
            if (app(\App\Services\Commercial\SeasonService::class)->ensureCurrent((int) $account->id)) {
                $started++;
            }
        }
    });
    $this->info('Cuentas con temporada anual: '.$started);
})->purpose('Iniciar automáticamente la temporada actual de cada cuenta habilitada')->dailyAt('00:00')->timezone(config('mobile.event_timezone'))->withoutOverlapping();

Artisan::command('catalog:audit-presentations', function () {
    $this->line(json_encode(app(\App\Services\Products\ProductPresentationCatalog::class)->auditReport(), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
})->purpose('Reporte de presentaciones heredadas, duplicados y equivalencias; solo lectura');

Artisan::command('website:seed-corporate {--actor= : ID de la cuenta autorizada que registra los borradores}', function () {
    $id = filter_var($this->option('actor'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if (! $id) {
        $this->error('Indica --actor con una cuenta existente autorizada para administrar el sitio.');

        return 1;
    }
    $count = app(\App\Services\Website\CorporateWebsiteSeed::class)->run(\App\Models\User::findOrFail($id));
    $this->info($count.' borradores preparados; no se publicó contenido ni se reemplazaron valores existentes.');
})->purpose('Preparar contenido corporativo verificado para revisión administrativa');

Artisan::command('website:expire-requests', function () {
    $this->info(app(\App\Services\Website\WebsiteRequestLifecycle::class)->expire().' solicitudes vencidas; historial conservado.');
})->purpose('Vencer solicitudes sin actividad, sin afectar cotizaciones aceptadas ni eventos confirmados')->hourly();

Artisan::command('website:maintain', function () {
    $this->info('Publicaciones: '.app(\App\Services\Website\WebsiteScheduledPublication::class)->run());
    app(\App\Services\Website\WebsiteNotifications::class)->announcements();
    $this->info('Actualizaciones de eventos: '.app(\App\Services\Website\WebsiteEventNotices::class)->run());
    DB::table('website_verifications')->where('expires_at', '<=', now())->whereNotNull('delivery')->update(['delivery' => null, 'updated_at' => now()]);
    DB::table('website_verifications')->where('expires_at', '<', now()->subDay())->delete();
    DB::table('website_verification_cooldowns')->where('next_allowed_at', '<', now()->subDay())->delete();
})->purpose('Publicaciones aprobadas, notificaciones y limpieza de secretos temporales')->everyMinute()->withoutOverlapping();

\Illuminate\Support\Facades\Artisan::command('public-requests:remind', function () {
    $this->info('Solicitudes pendientes revisadas: '.app(\App\Services\PublicCatalog\RequestAttention::class)->reminders());
});
\Illuminate\Support\Facades\Schedule::command('public-requests:remind')->everyMinute()->withoutOverlapping();

\Illuminate\Support\Facades\Artisan::command('promotions:reindex', function () {
    $result = app(\App\Services\Promotions\PromotionRedemptionService::class)->rebuild();
    $this->info('Índice actualizado: '.$result['clients'].' clientes y '.$result['sales'].' ventas revisadas.');
})->purpose('Actualizar contactos normalizados e historial de compras elegibles, sin modificar ventas.');

Artisan::command('event-operations:audit-history {--actor=} {--warehouse=}', function () {
    $id = filter_var($this->option('actor'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if (! $id) {
        $this->error('Indica --actor con una cuenta operativa autorizada.');

        return 1;
    }
    $location = $this->option('warehouse') ? (int) $this->option('warehouse') : null;
    $this->line(json_encode(app(\App\Services\Inventory\EventOperationHistoryAudit::class)->report(\App\Models\User::findOrFail($id), $location), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
})->purpose('Simulación y conciliación antes/después de migrar; solo lectura, sin convertir históricos ambiguos');

Artisan::command('payments:reconcile-pos', function () { $this->info('Operaciones QR revisadas: '.app(\App\Services\Payments\PosPaymentReconciler::class)->dispatch()); })->purpose('Recuperar órdenes y ventas QR pendientes sin crear un segundo cobro')->everyMinute()->withoutOverlapping();

Artisan::command('payments:prune-oauth-states', function () {
    if (! \Illuminate\Support\Facades\Schema::hasTable('payment_oauth_states')) {
        return;
    }
    $deleted = DB::table('payment_oauth_states')->where('expires_at', '<', now()->subDay())->delete();
    $this->info('Solicitudes OAuth vencidas eliminadas: '.$deleted);
})->purpose('Elimina verificadores OAuth vencidos; conserva cuentas e historial financiero')->daily();

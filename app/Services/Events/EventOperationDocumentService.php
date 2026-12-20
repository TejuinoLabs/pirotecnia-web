<?php

namespace App\Services\Events;

use App\Models\User;
use App\Services\Inventory\AuditService;
use App\Services\Inventory\EventCollectionService;
use App\Services\Inventory\EventDepartureService;
use App\Services\Inventory\IdempotencyService;
use App\Services\Inventory\InventoryData;
use App\Services\Mobile\MobileContract;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

class EventOperationDocumentService
{
    public function projection(User $actor, string $kind, int $id): array
    {
        abort_unless(in_array($kind, ['preparation', 'technician', 'consolidated', 'collection', 'intake'], true), 422);
        if (in_array($kind, ['preparation', 'technician'], true)) {
            $access = app(\App\Services\Inventory\InventoryAccess::class);
            if (app(\App\Services\Authorization\AuthorizationService::class)->scoped($actor)) {
                $assigned = DB::query()->fromSub(app(\App\Services\Mobile\TechnicianEventService::class)->assignedIds($actor->id), 'a')->where('event_id', $id)->exists();
                abort_unless($access->allowsEvent($actor, 'events.preparation.documents', $id) || ($assigned && $access->allowsEvent($actor, 'events.sheet.view', $id)), 403);
            } elseif ($access->allows($actor, 'events.prepare')) {
                $access->authorize($actor, 'events.preparation.documents');
            }

            return app(EventPdfDocument::class)->operationalProjection($actor, $id, $kind);
        }
        if ($kind === 'consolidated') {
            $state = app(EventDepartureService::class)->show($actor, $id);
            $collections = DB::table('event_collections')->whereIn('id', DB::table('event_collection_items as c')->join('event_dispatch_items as i', 'i.id', '=', 'c.dispatch_item_id')->join('event_dispatches as d', 'd.id', '=', 'i.event_dispatch_id')->where('d.departure_id', $id)->select('c.collection_id'))->orderBy('id')->get(['id', 'folio', 'collected_at']);
            $intakes = DB::table('event_intakes')->whereIn('collection_id', $collections->pluck('id'))->orderBy('id')->get(['id', 'folio', 'collection_id', 'received_at']);

            return ['collections' => $collections->map(fn ($r) => MobileContract::dates((array) $r))->all(), 'intakes' => $intakes->map(fn ($r) => MobileContract::dates((array) $r))->all(), 'kind' => $kind, 'title' => 'Vale consolidado de salida', 'financial' => false] + collect($state)->only(['departure', 'events', 'lines', 'handoffs', 'kits'])->all();
        }
        $intake = $kind === 'intake' ? InventoryData::get('event_intakes', $id) : null;
        $state = app(EventCollectionService::class)->show($actor, $intake?->collection_id ?? $id);

        return ['kind' => $kind, 'title' => $kind === 'intake' ? 'Comprobante de ingreso físico' : 'Comprobante de recolección', 'financial' => false, 'collection' => $state['collection'], 'items' => $state['items'], 'intakes' => $state['intakes'], 'intake' => $intake ? MobileContract::dates((array) $intake) : null, 'intake_items' => $intake ? DB::table('event_intake_items')->where('intake_id', $intake->id)->orderBy('id')->get()->map(fn ($i) => MobileContract::dates((array) $i))->all() : []];
    }

    private function fingerprint(array $projection): string
    {
        return hash('sha256', json_encode($projection, JSON_THROW_ON_ERROR));
    }

    private function url(User $actor, int $document): string
    {
        $token = rtrim(strtr(Crypt::encryptString(json_encode(['p' => 'operation-pdf:v1', 'a' => $actor->id, 'd' => $document], JSON_THROW_ON_ERROR)), '+/', '-_'), '=');

        return route('events.operations.document', ['token' => $token]);
    }

    public function preview(User $actor, string $kind, int $id): array
    {
        $projection = $this->projection($actor, $kind, $id);
        $fingerprint = $this->fingerprint($projection);
        $latest = DB::table('event_operation_documents')->where('kind', $kind)->where('resource_id', $id)->where('financial', $projection['financial'])->orderByDesc('revision')->first();

        return ['kind' => $kind, 'resource_id' => $id, 'version' => $fingerprint, 'latest_revision' => $latest?->revision, 'previous_outdated' => $latest && ! hash_equals($latest->fingerprint, $fingerprint), 'latest_url' => $latest ? $this->url($actor, $latest->id) : null, 'allowed_actions' => ['generate' => true]];
    }

    public function generate(User $actor, array $data): array
    {
        $this->projection($actor, $data['kind'], $data['resource_id']); // Current authorization precedes idempotent replay.

        return app(IdempotencyService::class)->run($actor->id, $data['request_id'], 'event-operation-document:generate', $data, function () use ($actor, $data) {
            $projection = $this->projection($actor, $data['kind'], $data['resource_id']);
            $fingerprint = $this->fingerprint($projection);
            MobileContract::conflict(hash_equals($data['expected_version'], $fingerprint), 'Cambió la operación. Actualiza antes de generar su documento.', 'DOCUMENT_SOURCE_CHANGED');
            $query = DB::table('event_operation_documents')->where('kind', $data['kind'])->where('resource_id', $data['resource_id'])->where('financial', $projection['financial']);
            $latest = (clone $query)->orderByDesc('revision')->lockForUpdate()->first();
            if ($latest && hash_equals($latest->fingerprint, $fingerprint)) {
                $id = $latest->id;
            } else {
                $id = InventoryData::insert('event_operation_documents', ['kind' => $data['kind'], 'resource_id' => $data['resource_id'], 'financial' => $projection['financial'], 'revision' => ($latest?->revision ?? 0) + 1, 'fingerprint' => $fingerprint, 'snapshot' => $projection, 'generated_by' => $actor->id]);
                app(AuditService::class)->record($actor->id, 'operation_document_generated', 'event_operation_document', $id, ['kind' => $data['kind'], 'resource_id' => $data['resource_id'], 'fingerprint' => $fingerprint]);
            }
            $row = InventoryData::get('event_operation_documents', $id);

            return ['document_id' => $id, 'revision' => (int) $row->revision, 'generated_at' => MobileContract::utc($row->created_at), 'url' => $this->url($actor, $id), 'message' => 'Documento histórico generado. Una anotación en papel no modifica la operación.'];
        }, conflictStatus: 409);
    }

    private function qr(string $url): string
    {
        $geometry = app(\App\Services\Products\ProductLabelCode::class)->geometry($url, 'qr', 2048);
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 '.$geometry['width'].' '.$geometry['width'].'"><rect width="100%" height="100%" fill="white"/>';
        foreach ($geometry['modules'] as $module) {
            $svg .= '<rect x="'.$module['x'].'" y="'.$module['y'].'" width="1" height="1" fill="black"/>';
        }

        return 'data:image/svg+xml;base64,'.base64_encode($svg.'</svg>');
    }

    public function response(string $token, bool $download = false)
    {
        abort_unless(strlen($token) >= 80 && strlen($token) <= 2048 && preg_match('/^[A-Za-z0-9_-]+$/D', $token), 404);
        try {
            $data = json_decode(Crypt::decryptString(strtr($token, '-_', '+/')), true, 16, JSON_THROW_ON_ERROR);
        } catch (\Illuminate\Contracts\Encryption\DecryptException|\JsonException) {
            abort(404);
        }
        abort_unless(($data['p'] ?? '') === 'operation-pdf:v1' && is_int($data['a'] ?? null) && is_int($data['d'] ?? null), 404);
        $actor = User::findOrFail($data['a']);
        abort_unless($actor->status === 'active', 403);

        return $this->authenticated($actor, $data['d'], $download);
    }

    public function authenticated(User $actor, int $id, bool $download = false)
    {
        abort_unless($actor->status === 'active', 403);
        $document = InventoryData::get('event_operation_documents', $id);
        $current = $this->projection($actor, $document->kind, $document->resource_id);
        abort_unless(! $document->financial || $current['financial'], 403);
        $snapshot = InventoryData::json($document->snapshot);
        $outdated = ! hash_equals($document->fingerprint, $this->fingerprint($current));
        $url = route('events.operations.revision', ['document' => $document->id]);
        $qr = $this->qr($url);
        $pdf = Pdf::loadView('pdf.event-operations.document', compact('document', 'snapshot', 'outdated', 'qr', 'url'))->setPaper('a4')->setOptions(['isRemoteEnabled' => false, 'isPhpEnabled' => false, 'defaultFont' => 'DejaVu Sans']);
        $pdf->render();
        $canvas = $pdf->getDomPDF()->getCanvas();
        $canvas->page_text(425, 819, 'Página {PAGE_NUM} de {PAGE_COUNT}', $pdf->getDomPDF()->getFontMetrics()->getFont('DejaVu Sans'), 8, [0.3, 0.3, 0.3]);

        return ($download ? $pdf->download('Operacion-'.$document->id.'-r'.$document->revision.'.pdf') : $pdf->stream('Operacion-'.$document->id.'-r'.$document->revision.'.pdf'))->withHeaders(['Cache-Control' => 'private, no-store', 'Referrer-Policy' => 'no-referrer', 'X-Robots-Tag' => 'noindex, nofollow, noarchive', 'X-Content-Type-Options' => 'nosniff', 'X-Document-Outdated' => $outdated ? 'true' : 'false', 'X-Document-Revision' => (string) $document->revision, 'X-Document-QR-URL' => $url]);
    }
}

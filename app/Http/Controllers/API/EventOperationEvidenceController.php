<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Inventory\AuditService;
use App\Services\Inventory\EventCollectionService;
use App\Services\Inventory\EventCustodyReconciliationService;
use App\Services\Inventory\EventOperationIncidentService;
use App\Services\Inventory\IdempotencyService;
use App\Services\Inventory\InventoryAccess;
use App\Services\Inventory\InventoryData;
use App\Services\Mobile\MobileAttachmentService;
use App\Services\Mobile\MobileContract;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

/** All operation evidence reuses the existing private attachment store and retention policy. */
class EventOperationEvidenceController extends Controller
{
    private function scope(User $actor, string $kind, int $id, ?int $collection = null): array
    {
        if (in_array($kind, ['preparation', 'handoff_item'], true)) {
            if ($kind === 'preparation') {
                $row = InventoryData::get('event_physical_preparation_items', $id);
                $event = InventoryData::get('event_requirements', $row->event_requirement_id)->event_id;
                $table = 'event_physical_preparation_items';
            } else {
                $row = InventoryData::get('event_departure_handoff_items', $id);
                $event = InventoryData::get('event_departure_lines', $row->line_id)->event_id;
                $table = 'event_departure_handoff_items';
            }
            app(\App\Services\Events\EventTechnicianSheet::class)->authorize($actor, $event);
            $field = 'evidence_version';
        } elseif ($kind === 'incident') {
            $row = InventoryData::get('mobile_incidents', $id);
            app(EventOperationIncidentService::class)->authorize($actor, $row);
            $table = 'mobile_incidents';
            $field = 'version';
        } elseif ($kind === 'return_report') {
            app(EventCustodyReconciliationService::class)->showReport($actor, $id);
            $row = InventoryData::get('mobile_return_declarations', $id);
            $table = 'mobile_return_declarations';
            $field = 'evidence_version';
        } else {
            $state = app(EventCollectionService::class)->show($actor, $collection ?? $id);
            $row = InventoryData::get($kind === 'intake' ? 'event_intakes' : 'event_collections', $id);
            if ($kind === 'intake') {
                abort_unless((int) $row->collection_id === $collection, 404);
            }
            $item = InventoryData::get('event_dispatch_items', $state['items'][0]['dispatch_item_id']);
            $event = InventoryData::get('event_dispatches', $item->event_dispatch_id)->event_id;
            $table = $kind === 'intake' ? 'event_intakes' : 'event_collections';
            $field = $kind === 'intake' ? 'evidence_version' : 'version';
        }

        return ['kind' => $kind, 'table' => $table, 'field' => $field, 'row' => $row, 'event_id' => $event ?? $row->event_id];
    }

    public function upload(Request $r, int $incident)
    {
        return $this->save($r, 'incident', $incident);
    }

    public function download(Request $r, int $incident, int $attachment)
    {
        return $this->file($r, 'incident', $incident, $attachment);
    }

    public function collectionUpload(Request $r, int $collection, ?int $intake = null)
    {
        return $this->save($r, $intake ? 'intake' : 'collection', $intake ?? $collection, $collection);
    }

    public function collectionDownload(Request $r, int $collection, int $attachment)
    {
        return $this->file($r, 'collection', $collection, $attachment, $collection);
    }

    public function intakeDownload(Request $r, int $collection, int $intake, int $attachment)
    {
        return $this->file($r, 'intake', $intake, $attachment, $collection);
    }

    public function reportUpload(Request $r, int $report)
    {
        return $this->save($r, 'return_report', $report);
    }

    public function reportDownload(Request $r, int $report, int $attachment)
    {
        return $this->file($r, 'return_report', $report, $attachment);
    }

    public function sheetUpload(Request $r, int $event, int $origin, string $kind)
    {
        $meta = $this->scope($r->user(), $kind, $origin);
        abort_unless((int) $meta['event_id'] === $event, 404);
        if ($kind === 'preparation') {
            app(InventoryAccess::class)->authorize($r->user(), 'events.preparation.edit');
        } else {
            abort_unless(app(InventoryAccess::class)->allows($r->user(), 'events.preparation.deliver') || ((int) InventoryData::get('events', $event)->responsible_technician_id === $r->user()->id && app(InventoryAccess::class)->allows($r->user(), 'events.sheet.review')), 403);
        }

        return $this->save($r, $kind, $origin);
    }

    public function sheetDownload(Request $r, int $event, int $origin, int $attachment, string $kind)
    {
        $meta = $this->scope($r->user(), $kind, $origin);
        abort_unless((int) $meta['event_id'] === $event, 404);

        return $this->file($r, $kind, $origin, $attachment);
    }

    private function save(Request $r, string $kind, int $id, ?int $collection = null)
    {
        $this->scope($r->user(), $kind, $id, $collection);
        abort_unless(app(InventoryAccess::class)->allows($r->user(), 'mobile.attach') || app(InventoryAccess::class)->allows($r->user(), 'inventory.return') || ($kind === 'preparation' && app(InventoryAccess::class)->allows($r->user(), 'events.preparation.edit')), 403);
        $data = $r->validate(['request_id' => ['required', 'uuid'], 'expected_version' => ['required', 'integer', 'min:1'], 'file' => ['required', 'file', 'max:10240', 'mimetypes:image/jpeg,image/png,image/webp,application/pdf,video/mp4']]);
        $file = $r->file('file');
        $payload = ['request_id' => $data['request_id'], 'expected_version' => $data['expected_version'], 'kind' => $kind, 'origin_id' => $id, 'sha256' => hash_file('sha256', $file->getRealPath()), 'size' => $file->getSize(), 'mime_type' => $file->getMimeType()];
        $stored = null;
        try {
            $result = app(IdempotencyService::class)->run($r->user()->id, $data['request_id'], 'event-'.$kind.':'.$id.':evidence', $payload, function () use ($r, $kind, $id, $collection, $data, $file, $payload, &$stored) {
                $meta = $this->scope($r->user(), $kind, $id, $collection);
                $row = InventoryData::get($meta['table'], $id, true);
                MobileContract::conflict((int) $row->{$meta['field']} === (int) $data['expected_version'], 'Cambió el registro. Revisa antes de adjuntar la evidencia.', 'EVIDENCE_VERSION_CONFLICT');
                InventoryData::assert($kind !== 'incident' || $row->workflow_stage !== 'closed', 'La incidencia está cerrada; solicita su revisión autorizada.');
                $attachment = app(MobileAttachmentService::class)->upload($meta['event_id'], $r->user()->id, $data['request_id'], 'operation_'.$kind, $file)['data'];
                $stored = InventoryData::get('mobile_attachments', $attachment['id'])->path;
                app(MobileAttachmentService::class)->link([$attachment['id']], $meta['event_id'], $r->user()->id, 'operation_'.$kind, $id);
                $values = [$meta['field'] => $row->{$meta['field']} + 1];
                if ($kind === 'incident') {
                    $values['attachment_ids'] = array_values(array_unique([...InventoryData::json($row->attachment_ids), $attachment['id']]));
                }
                InventoryData::update($meta['table'], $id, $values);
                app(AuditService::class)->record($r->user()->id, 'operation_evidence_attached', $kind === 'incident' ? 'mobile_incident' : $kind, $id, ['attachment_id' => $attachment['id'], 'sha256' => $payload['sha256']]);

                return $attachment + ['origin_id' => $id, 'version' => $row->{$meta['field']} + 1];
            }, conflictStatus: 409);
        } catch (\Throwable $e) {
            if ($stored) {
                Storage::disk('local')->delete($stored);
            }
            throw $e;
        }

        return response()->json(['data' => $result, 'operation_id' => $data['request_id']])->header('Cache-Control', 'private, no-store');
    }

    private function file(Request $r, string $kind, int $id, int $attachment, ?int $collection = null)
    {
        $this->scope($r->user(), $kind, $id, $collection);
        $file = InventoryData::get('mobile_attachments', $attachment);
        abort_unless($file->entity_type === 'operation_'.$kind && (int) $file->entity_id === $id && $file->expires_at > now()->toDateTimeString() && Storage::disk('local')->exists($file->path), 404);

        return Storage::disk('local')->download($file->path, 'evidencia-'.$attachment.'.'.(['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'application/pdf' => 'pdf', 'video/mp4' => 'mp4'][$file->mime_type]), ['Content-Type' => $file->mime_type, 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff', 'Referrer-Policy' => 'no-referrer']);
    }
}

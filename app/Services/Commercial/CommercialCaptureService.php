<?php

namespace App\Services\Commercial;

use App\Models\User;
use App\Services\IntelligentInventory\CaptureTranscriber;
use App\Services\IntelligentInventory\CatalogResolver;
use App\Services\Inventory\InventoryData as Data;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class CommercialCaptureService
{
    public function process(int $account, int $id, User $actor, int $version, ?string $correction): array
    {
        $service = app(OperationService::class);
        $capture = DB::transaction(function () use ($account, $id, $actor, $version, $correction, $service) {
            $op = $service->load($account, $id, $actor, true);
            $draft = $service->draft($op, $actor, $version);
            $conversation = Data::json($draft->conversation);
            if ($correction !== null && trim($correction) !== '') {
                $conversation[] = ['text' => $correction, 'at' => now()->toIso8601String()];
            }
            Data::assert(count($conversation) <= 30, 'Máximo 30 mensajes por captura.');
            Data::assert(collect($conversation)->contains(fn ($m) => trim($m['text']) !== '') || DB::table('inventory_capture_evidence')->where('draft_id', $draft->id)->exists(), 'Escribe un mensaje o adjunta evidencia.');
            Data::update('inventory_capture_drafts', $draft->id, ['conversation' => $conversation, 'status' => 'processing', 'version' => $version + 1, 'error' => null]);

            return Data::get('inventory_capture_drafts', $draft->id);
        });
        try {
            $evidence = DB::table('inventory_capture_evidence')->where('draft_id', $capture->id)->orderBy('id')->get();
            foreach ($evidence as $file) {
                if ($file->mime !== 'application/pdf' && ! str_starts_with($file->mime, 'image/') && ! $file->transcription) {
                    $file->transcription = app(CaptureTranscriber::class)->transcribe($file->path);
                    Data::update('inventory_capture_evidence', $file->id, ['transcription' => $file->transcription]);
                }
            }
            $raw = app(CommercialInterpreter::class)->interpret(Data::json($capture->conversation), $capture->proposal ? Data::json($capture->proposal) : null, $evidence->all());
            $p = Validator::make($raw, ['type' => ['present', 'nullable', 'in:payment,sale,return,incident,delivery,receipt,adjustment'], 'date' => ['nullable', 'date_format:Y-m-d'],
                'amount' => ['nullable', 'string', 'max:30'], 'currency' => ['nullable', 'string', 'max:10'], 'method' => ['nullable', 'string', 'max:50'], 'reference' => ['nullable', 'string', 'max:255'], 'notes' => ['nullable', 'string', 'max:2000'],
                'warnings' => ['present', 'array', 'max:20'], 'warnings.*' => ['string', 'max:1000'], 'items' => ['present', 'array', 'max:50'],
                'items.*.name' => ['required', 'string', 'max:255'], 'items.*.quantity' => ['nullable', 'string', 'max:30'], 'items.*.unit' => ['nullable', 'string', 'max:100'], 'items.*.unit_price' => ['nullable', 'string', 'max:30'], 'items.*.consumer_amount' => ['nullable', 'string', 'max:30']])->validate();
            $custody = app(StatementService::class)->custody($account);
            $p['items'] = array_map(function ($line) use ($p, $custody) {
                $line = array_intersect_key($line, array_flip(['name', 'quantity', 'unit', 'unit_price', 'consumer_amount']));
                if ($p['type'] === 'delivery') {
                    $candidates = app(CatalogResolver::class)->candidates($line['name']);
                    $exact = array_values(array_filter($candidates, fn ($c) => $c['score'] >= 95));

                    return $line + ['candidates' => $candidates, 'product_id' => count($exact) === 1 ? $exact[0]['id'] : null, 'delivery_line_id' => null];
                }
                $name = CatalogResolver::normalize($line['name']);
                $candidates = array_values(array_filter($custody, fn ($c) => $c['remaining_milli'] > 0 && (CatalogResolver::normalize($c['product_name']) === $name || rtrim(CatalogResolver::normalize($c['product_name']), 's') === rtrim($name, 's'))));

                return $line + ['delivery_line_id' => count($candidates) === 1 ? $candidates[0]['id'] : null, 'product_id' => null, 'candidates' => $candidates];
            }, $p['items']);
            $p += ['location_id' => null, 'related_id' => null, 'document_reviewed' => false, 'duplicate_reviewed' => false, 'difference' => false];
            DB::table('inventory_capture_drafts')->where('id', $capture->id)->where('version', $version + 1)->where('status', 'processing')->update(Data::encode(['proposal' => $p, 'interpretation' => $raw, 'status' => 'needs_information', 'updated_at' => now()]));
        } catch (\Throwable $e) {
            DB::table('inventory_capture_drafts')->where('id', $capture->id)->where('version', $version + 1)->where('status', 'processing')->update(['status' => 'processing_error', 'error' => 'No se pudo interpretar. Se conserva el borrador y su evidencia; puedes reintentar o capturar manualmente.', 'updated_at' => now()]);
        }

        return $service->present($service->load($account, $id, $actor));
    }
}

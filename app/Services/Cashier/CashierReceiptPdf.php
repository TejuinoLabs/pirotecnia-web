<?php

namespace App\Services\Cashier;

use App\Models\User;
use Barryvdh\DomPDF\Facade\Pdf;

class CashierReceiptPdf
{
    public function download(User $actor, int $sale, bool $salesView = false)
    {
        // Reuse the same ownership, permission and sale-location checks as the receipt screen.
        if ($salesView && ! \Illuminate\Support\Facades\DB::table('cashier_receipts')->where('sale_id', $sale)->exists()) {
            app(\App\Services\Inventory\InventoryAccess::class)->authorize($actor, 'sales.view');
            $data = app(\App\Services\Inventory\SaleService::class)->show($sale);
            $data['items'] = array_map(fn ($line) => (array) $line, $data['items']);
            $data['receipt'] = ['folio' => 'VEN-'.str_pad((string) $sale, 8, '0', STR_PAD_LEFT), 'date' => $data['sale']['date'], 'amount_cents' => \App\Services\Commercial\Fixed::parse(number_format((float) $data['sale']['total'], 2, '.', '')), 'items' => $data['items'], 'payment_recorded' => false];
        } else {
            $data = $salesView ? app(CashierService::class)->showForSales($actor, $sale) : app(CashierService::class)->show($actor, $sale);
        }
        $cancelled = $data['sale']['status'] === 'cancelled';
        if (request()->filled('revision')) {
            $version = (int) validator(request()->only('revision'), ['revision' => ['required', 'integer', 'min:0']])->validate()['revision'];
            $current = (int) ($data['sale']['edit_revision'] ?? 0);
            abort_unless($version <= $current, 404);
            if ($version < $current) {
                $record = \Illuminate\Support\Facades\DB::table('sale_revisions')->where('sale_id', $sale)->where('revision', $version + 1)->first();
                abort_unless($record, 404);
                $snapshot = json_decode(\Illuminate\Support\Facades\Crypt::decryptString($record->snapshot), true, flags: JSON_THROW_ON_ERROR);
                $data = $snapshot['before'];
                $data['receipt'] = $snapshot['receipt_before'] ?? ['folio' => 'VEN-'.str_pad((string) $sale, 8, '0', STR_PAD_LEFT), 'date' => $data['sale']['date'], 'amount_cents' => \App\Services\Commercial\Fixed::parse(number_format((float) $data['sale']['total'], 2, '.', '')), 'items' => $data['items'], 'payment_recorded' => false];
                $data['historical_revision'] = $version;
            }
        }
        if ($cancelled) {
            $data['sale']['status'] = 'cancelled';
        }

        return $this->render($data);
    }

    public function render(array $data)
    {
        $receipt = $data['receipt'];
        $data['customer'] = $receipt['customer'] ?? $data['customer'] ?? [
            'name' => $data['sale']['client_name'],
            'address' => $data['sale']['client_address'] ?? '',
            'phone' => $data['sale']['client_phone'] ?? '',
            'permit' => '',
        ];
        $c = $data['customer'];
        $extraLines = max(0, (int) ceil(mb_strlen((string) $c['name']) / 45) - 1) + max(0, (int) ceil(mb_strlen((string) ($c['address'] ?? '')) / 45) - 1) + max(0, (int) ceil(mb_strlen((string) ($c['phone'] ?? '')) / 20) - 1, (int) ceil(mb_strlen((string) ($c['permit'] ?? '')) / 14) - 1);
        $data['topMargin'] = 164 + 12 * $extraLines;
        // Keep the recorded issuer; fill fields absent from older receipt snapshots.
        $data['issuer'] = array_replace(config('cashier_receipt.issuer'), $receipt['issuer'] ?? []);
        // Receipt lines are snapshots. Never rebuild prices/names from the current product catalog.
        $data['lines'] = $receipt['items'];
        $usedLines = 0;
        foreach ($data['lines'] as $line) {
            $usedLines += max(1, (int) ceil(mb_strlen($line['product_name']) / 32)) + max(1, (int) ceil(mb_strlen($line['presentation_label'] ?? $line['unit']) / 32));
        }
        $data['blankRows'] = max(0, 18 - $usedLines - (int) ceil(max(0, $data['topMargin'] - 164) / 18));
        $weightsKnown = count($data['lines']) > 0 && collect($data['lines'])->every(fn ($line) => isset($line['total_weight_kg']));
        $data['showLineWeights'] = ! array_key_exists('total_weight_kg', $receipt);
        if ($data['showLineWeights']) {
            $data['totalWeight'] = $weightsKnown ? \App\Services\Commercial\Fixed::quantity(array_sum(array_map(fn ($line) => \App\Services\Commercial\Fixed::parse((string) $line['total_weight_kg'], 3), $data['lines']))) : null;
        } else {
            $data['totalWeight'] = $receipt['total_weight_kg'] === null ? null : \App\Services\Commercial\Fixed::quantity(\App\Services\Commercial\Fixed::parse((string) $receipt['total_weight_kg'], 3));
        }
        $data['logo'] = 'data:image/png;base64,'.base64_encode(file_get_contents(resource_path('images/receipts/psr-logo.png')));
        $data['watermark'] = 'data:image/png;base64,'.base64_encode(file_get_contents(resource_path('images/receipts/psr-watermark.png')));
        $pdf = Pdf::loadView('pdf.cashier-receipt', $data)->setPaper('a4')->setOptions(['isRemoteEnabled' => false, 'isPhpEnabled' => false, 'defaultFont' => 'DejaVu Sans']);
        $pdf->render();
        $pdf->getDomPDF()->getCanvas()->page_text(440, 823, 'Página {PAGE_NUM} de {PAGE_COUNT}', $pdf->getDomPDF()->getFontMetrics()->getFont('DejaVu Sans'), 8, [0.3, 0.3, 0.3]);

        return (request()->boolean('inline') ? $pdf->stream('Nota-'.$receipt['folio'].'.pdf') : $pdf->download('Nota-'.$receipt['folio'].'.pdf'))->withHeaders(['Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }
}

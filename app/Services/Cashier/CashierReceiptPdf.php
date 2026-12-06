<?php

namespace App\Services\Cashier;

use App\Models\User;
use Barryvdh\DomPDF\Facade\Pdf;

class CashierReceiptPdf
{
    public function download(User $actor, int $sale, bool $salesView = false)
    {
        // Reuse the same ownership, permission and sale-location checks as the receipt screen.
        $data = $salesView ? app(CashierService::class)->showForSales($actor, $sale) : app(CashierService::class)->show($actor, $sale);
        $receipt = $data['receipt'];
        $data['customer'] = $receipt['customer'] ?? [
            'name' => $data['sale']['client_name'],
            'address' => $data['sale']['client_address'] ?? '',
            'phone' => $data['sale']['client_phone'] ?? '',
            'permit' => '',
        ];
        $c = $data['customer'];
        $extraLines = max(0, (int) ceil(mb_strlen((string) $c['name']) / 45) - 1) + max(0, (int) ceil(mb_strlen((string) ($c['address'] ?? '')) / 45) - 1) + max(0, (int) ceil(mb_strlen((string) ($c['phone'] ?? '')) / 20) - 1, (int) ceil(mb_strlen((string) ($c['permit'] ?? '')) / 14) - 1);
        $data['topMargin'] = 164 + 12 * $extraLines;
        $data['issuer'] = $receipt['issuer'] ?? config('cashier_receipt.issuer');
        // Receipt lines are snapshots. Never rebuild prices/names from the current product catalog.
        $data['lines'] = $receipt['items'];
        $usedLines = 0;
        foreach ($data['lines'] as $line) {
            $usedLines += max(1, (int) ceil(mb_strlen($line['product_name']) / 32)) + max(1, (int) ceil(mb_strlen($line['presentation_label'] ?? $line['unit']) / 32));
        }
        $data['blankRows'] = max(0, 22 - $usedLines);
        $weightsKnown = count($data['lines']) > 0 && collect($data['lines'])->every(fn ($line) => isset($line['total_weight_kg']));
        $data['totalWeight'] = $weightsKnown ? \App\Services\Commercial\Fixed::quantity(array_sum(array_map(fn ($line) => \App\Services\Commercial\Fixed::parse((string) $line['total_weight_kg'], 3), $data['lines']))) : null;
        $data['logo'] = 'data:image/png;base64,'.base64_encode(file_get_contents(resource_path('images/receipts/psr-logo.png')));
        $data['watermark'] = 'data:image/png;base64,'.base64_encode(file_get_contents(resource_path('images/receipts/psr-watermark.png')));
        $pdf = Pdf::loadView('pdf.cashier-receipt', $data)->setPaper('a4')->setOptions(['isRemoteEnabled' => false, 'isPhpEnabled' => false, 'defaultFont' => 'DejaVu Sans']);
        $pdf->render();
        $pdf->getDomPDF()->getCanvas()->page_text(440, 823, 'Página {PAGE_NUM} de {PAGE_COUNT}', $pdf->getDomPDF()->getFontMetrics()->getFont('DejaVu Sans'), 8, [0.3, 0.3, 0.3]);

        return $pdf->download('Nota-'.$receipt['folio'].'.pdf')->withHeaders(['Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }
}

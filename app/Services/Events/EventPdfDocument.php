<?php

namespace App\Services\Events;

use App\Services\AuthorizationScopes\EventResourceAccess;
use App\Services\Performance\EventPdfCache;
use Barryvdh\DomPDF\Facade\Pdf;

class EventPdfDocument
{
    public function prepare($event): array
    {
        $amounts = app(EventCollectionSummary::class);
        $summary = $amounts->forEvent($event);
        $price = $amounts->baseCents($event) / 100;
        $event->full_price = $price;
        $event->package = $event->packages->pluck('name')->implode(', ');
        if ($event->package === '' && $event->products->isNotEmpty()) {
            $event->package = 'Paquete personalizado';
        }
        $event->balance = (float) $summary['balance'];

        return $summary;
    }

    public function store($event, bool $operational): void
    {
        $collectionSummary = $this->prepare($event);
        if ($operational) {
            $event = json_decode(json_encode(app(EventResourceAccess::class)->operational($event), JSON_THROW_ON_ERROR), false, 64, JSON_THROW_ON_ERROR);
        }
        $html = view('whatsapp.event_details_pdf_view_api', compact('event', 'operational', 'collectionSummary'))->render();
        app(EventPdfCache::class)->store($event->id, hash('sha256', $html), fn () => Pdf::loadHTML($html)->output(), $operational);
    }
}

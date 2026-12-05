<?php

namespace App\Services\Events;

use App\Services\AuthorizationScopes\EventResourceAccess;
use App\Services\Performance\EventPdfCache;
use Barryvdh\DomPDF\Facade\Pdf;

class EventPdfDocument
{
    public function prepare($event): void
    {
        $price = (float) $event->price > 0 ? (float) $event->price : (float) $event->packages->sum('price');
        $event->full_price = $price;
        $event->package = $event->packages->pluck('name')->implode(', ');
        if ($event->package === '' && $event->products->isNotEmpty()) {
            $event->package = 'Paquete personalizado';
        }
        $event->balance = $price - ($event->discount > 1 ? $event->discount : $price * $event->discount) - $event->advance + $event->travel_expenses;
    }

    public function store($event, bool $operational): void
    {
        $this->prepare($event);
        if ($operational) {
            $event = json_decode(json_encode(app(EventResourceAccess::class)->operational($event), JSON_THROW_ON_ERROR), false, 64, JSON_THROW_ON_ERROR);
        }
        $html = view('whatsapp.event_details_pdf_view_api', compact('event', 'operational'))->render();
        app(EventPdfCache::class)->store($event->id, hash('sha256', $html), fn () => Pdf::loadHTML($html)->output(), $operational);
    }
}

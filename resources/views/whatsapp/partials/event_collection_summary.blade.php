@php($collectionSummary = $collectionSummary ?? app(\App\Services\Events\EventCollectionSummary::class)->forEvent($event))
<p><strong>Precio total:</strong> ${{ number_format((float) $collectionSummary['total'], 2) }} MXN</p>
<p><strong>Anticipo:</strong> ${{ number_format((float) $collectionSummary['advance'], 2) }} MXN</p>
<p><strong>Saldo por cobrar:</strong> ${{ number_format((float) $collectionSummary['balance'], 2) }} MXN</p>

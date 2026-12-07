<section aria-label="Resumen general de inventario" class="iw-overview">
    <div class="iw-indicators" aria-label="Indicadores generales de todas las áreas">
        @foreach(['active_products'=>'Productos activos','available_products'=>'Disponibles','low_stock_products'=>'Bajo mínimo','unknown_stock_products'=>'Sin registro','partial_stock_products'=>'Registro parcial','pending_reconciliation_products'=>'Por conciliar','exhausted_products'=>'Agotados','reserved_products'=>'Con reservas','covered_events'=>'Eventos abastecidos','deficit_events'=>'Eventos con faltantes','consigned_stock'=>'En consignación','in_transit_stock'=>'En tránsito'] as $key=>$label)
            <div><span>{{ $label }}</span><strong>{{ $formatQuantity($summary[$key]) }}</strong></div>
        @endforeach
    </div>
    @if(in_array('events.view', $permissions, true) || in_array('events.prepare', $permissions, true))
    <details class="iw-summary-section"><summary>Eventos con riesgo <span>{{ count($summary['event_risks']) }}</span></summary>
        @forelse($summary['event_risks'] as $risk)
            <p>#{{ $risk['event_id'] }} · {{ $risk['client_name'] }} · {{ $risk['event_date'] }} · {{ $risk['label'] }} · {{ $formatQuantity($risk['missing']) }} faltantes
                @if(in_array('events.prepare', $permissions, true))<a href="{{ route('events.preparation', $risk['event_id']) }}">Preparar evento</a>@endif
            </p>
        @empty<p>No hay eventos con riesgo en el periodo consultado.</p>@endforelse
    </details>
    @endif
    <details class="iw-summary-section" @if(request()->has('critical_page')) open @endif><summary>Productos críticos <span>{{ $criticalProducts->total() }}</span></summary>
        <div class="iw-table-scroll" tabindex="0" role="region" aria-label="Productos críticos"><table class="iw-data-table responsive-stack-table-dark" data-mobile-cards="off">
            <thead><tr>@foreach(['Producto','Físico','Reservado','Disponible','Faltante','Mínimo'] as $label)<th scope="col">{{ $label }}</th>@endforeach</tr></thead>
            <tbody>@forelse($criticalProducts as $product)<tr><th scope="row">{{ $product['display_name'] ?? $product['name'] }}</th>
                @foreach(['physical_stock','reserved_stock','available_stock','shortage_stock','minimum_stock'] as $key)<td>{{ in_array($key,['physical_stock','available_stock']) && ($product['stock_registration'] ?? '') === 'unknown' ? 'Sin registro' : (($product['stock_registration'] ?? '') === 'partial' && in_array($key,['physical_stock','available_stock']) ? 'Parcial: ' : '').$formatQuantity($product[$key]) }}</td>@endforeach
            </tr>@empty<tr><td colspan="6">No hay productos críticos.</td></tr>@endforelse</tbody>
        </table></div>
        <x-panel.pagination :paginator="$criticalProducts" />
    </details>
    <details class="iw-summary-section"><summary>Movimientos recientes <span>{{ count($summary['recent_movements']) }}</span></summary>
        <a href="{{ route('inventory.kardex') }}">Consultar historial completo y exportar Kardex</a>
        <div class="iw-table-scroll" tabindex="0" role="region" aria-label="Movimientos recientes"><table class="iw-data-table responsive-stack-table-dark" data-mobile-cards="off"><thead><tr>@foreach(['Movimiento','Fecha','Producto','Cantidad','Motivo'] as $label)<th scope="col">{{ $label }}</th>@endforeach</tr></thead><tbody>
            @forelse($summary['recent_movements'] as $movement)<tr><td>#{{ $movement->id }}</td><td>{{ $movement->occurred_at }}</td><td>#{{ $movement->product_id }}</td><td>{{ $formatQuantity($movement->quantity) }}</td><td>{{ $movement->notes }}</td></tr>@empty<tr><td colspan="5">Sin movimientos recientes.</td></tr>@endforelse
        </tbody></table></div>
    </details>
</section>

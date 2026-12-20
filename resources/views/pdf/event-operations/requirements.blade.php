@php($exclusive = collect($rows)->reject(fn ($row) => $technician && $row['shared_kit_loan_id'])->all())
@if(count($exclusive))
<table>
    <thead><tr><th class="name">Artículo</th><th>Requerido</th><th>Preparado</th><th>Pendiente</th><th>Verificación real</th></tr></thead>
    <tbody>
    @foreach($exclusive as $row)
        @if($technician && $row['shared_kit_loan_id'])
            @continue
        @endif
        <tr>
            <td>
                {{ $row['name'] }}
                @if(!empty($row['notes']))<br>Almacén: {{ $row['notes'] }} @endif
                @if($row['replacement'])
                    <br><strong>Sustitución por revisar:</strong> {{ $row['prepared_name'] }}
                @endif
                @if($row['needs_review'])
                    <br>Cambió el requerimiento.
                @endif
            </td>
            <td>{{ $row['quantity'] }} {{ $row['unit'] }}</td>
            <td>{{ $row['prepared_quantity'] ?? 'Sin verificar' }}</td>
            <td>{{ $row['quantity_pending'] }}</td>
            <td>
                @if($technician && !empty($digital))
                    @php($reviews=collect($digital['handoffs'])->flatMap(fn($h)=>$h['items'])->where('requirement_id',$row['id']))
                    @if($reviews->isEmpty())
                        Sin entrega registrada.
                    @elseif($reviews->contains(fn($i)=>$i['quantity_received']===null))
                        Revisión pendiente; consulta las declaraciones arriba.
                    @else
                        Recibido declarado: {{ \App\Services\Mobile\MobileContract::quantity($reviews->sum(fn($i)=>\App\Services\Mobile\MobileContract::milli($i['quantity_received']))) }}
                    @endif
                @else
                    Recibí: ______<br>Condición: ______
                @endif
                @if($technician && empty($digital))
                    <br>Devolví: ______
                @endif
            </td>
        </tr>
    @endforeach
    </tbody>
</table>
@else
<p class="notice">{{ count($rows) ? 'El equipo pertenece al kit compartido; consulta el vale de la salida.' : 'Sin partidas registradas. Esta hoja no acredita que el evento esté preparado.' }}</p>
@endif
@if($technician)
    @foreach(collect($rows)->whereNotNull('shared_kit_loan_id')->pluck('shared_kit_loan_id')->unique() as $loan)
        <p>Kit compartido · Préstamo #{{ $loan }}. Consulta el vale de la salida; se devuelve al finalizar la jornada o al vencimiento acordado.</p>
    @endforeach
@endif

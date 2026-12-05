<div>
    <div class="d-flex justify-content-between align-items-center px-3 pt-3">
        <p class="text-sm text-muted mb-0">
            Eventos del {{ \Illuminate\Support\Carbon::parse($selectedDate)->format('d/m/Y') }}
        </p>
        @if ($selectedDate !== $todayDate)
            <button wire:click="showToday" class="btn btn-default btn-sm" type="button">
                Hoy
            </button>
        @endif
    </div>

    <table class="table table-bordered table-hover text-nowrap">
        <thead>
            <tr>
                <th>Paquete</th>
                <th>Fecha del evento</th>
                <th>Dirección del evento</th>
                <th>Teléfono</th>
                <th>Acciones</th>
            </tr>
        </thead>
        <tbody>
            @forelse ($events as $event)
                <tr>
                    <td>{{ $event->package?->name ?? 'Personalizado' }} @if($event->status === 'cancelled')<span>· Cancelado</span>@endif</td>
                    <td>{{ $event->event_date }}</td>
                    <td>{{ $event->event_address }}</td>
                    <td>{{ $event->phone }}</td>                    
                    <td>
                        <a href="{{ route('events.show', $event) }}" class="btn btn-info btn-sm">
                            <i class="fas fa-eye"></i>
                        </a>
                        @can('events.manage')
                            @if(!in_array($event->status, ['cancelled', 'closed'], true))
                                <a href="{{ route('events.edit', $event) }}" class="btn btn-warning btn-sm">Editar</a>
                                <a href="{{ route('events.show', $event) }}#cancel-event" class="btn btn-danger btn-sm">Cancelar evento</a>
                            @endif
                        @endcan
                    </td>
                </tr>
            @empty
                <tr>
                    <td colspan="5" class="text-center text-muted">
                        No hay eventos para la fecha seleccionada.
                    </td>
                </tr>
            @endforelse
        </tbody>
    </table>
    <div class="p-4">{{ $events->links() }}</div>
</div>

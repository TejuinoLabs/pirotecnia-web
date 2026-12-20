<h2>Evento #{{ $event['id'] }}</h2>
<p><strong>Cliente:</strong> {{ $event['client_name'] }}</p><p><strong>Tipo:</strong> {{ $event['event_type'] ?? 'Sin tipo registrado' }}</p><p><strong>Fecha:</strong> {{ \Carbon\CarbonImmutable::parse($event['event_date'], config('mobile.event_timezone'))->locale('es')->translatedFormat('j \d\e F \d\e Y \a \l\a\s H:i') }}</p>
<p><strong>Responsable:</strong> {{ $event['responsible'] ?? 'Sin asignar' }} · <strong>Salida:</strong> {{ $event['departure_id'] ? '#'.$event['departure_id'] : 'Sin agrupar' }}</p>
<p><strong>Contacto autorizado:</strong> {{ $event['phone'] ?: 'Sin dato' }}</p><p><strong>Lugar:</strong> {{ $event['event_address'] }}</p><p><strong>Configuración:</strong> {{ $event['packages'] ?: 'Paquete personalizado o requerimientos específicos' }}</p>
@if($event['notes'])<h2>Observaciones</h2><p class="notes">{{ $event['notes'] }}</p>@endif

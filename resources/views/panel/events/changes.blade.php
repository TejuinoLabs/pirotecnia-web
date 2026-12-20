@extends('templates.adminlte')
@section('content')
<div class="container py-4" style="max-width:960px"><a href="{{ route('events.show',$state['event_id']) }}">Volver al evento</a><h1>Cambios del evento #{{ $state['event_id'] }}</h1>
@if(session('status'))<div role="status" class="alert alert-success">{{ session('status') }}</div>@endif
@if($errors->any())<div role="alert" class="alert alert-danger">{{ $errors->first() }}</div>@endif
<p>{{ $state['requires_approval'] ? 'La preparación ya comenzó su cierre. Los cambios requieren una revisión independiente y vigente.' : 'Solo se guardan los campos que tienes autorizados.' }}</p>
@if(count($state['editable_fields']))
<form method="post" action="{{ url('/panel/events/'.$state['event_id'].'/changes/'.($state['requires_approval']?'requests':'update')) }}" class="card p-3 mb-4">@csrf
<input type="hidden" name="request_id" value="{{ (string) \Illuminate\Support\Str::uuid() }}"><input type="hidden" name="action" value="update">
<label for="field">Dato a cambiar</label><select id="field" class="form-control mb-3" onchange="this.form.querySelectorAll('[data-change-field]').forEach(e=>{e.hidden=e.dataset.changeField!==this.value;e.querySelectorAll('input,select,textarea').forEach(i=>i.disabled=e.hidden)})">
@foreach($state['editable_fields'] as $field)<option value="{{ $field }}">{{ ['event_date'=>'Fecha y hora','event_address'=>'Domicilio del evento','client_name'=>'Nombre del cliente','phone'=>'Teléfono','client_address'=>'Domicilio del cliente','event_type_id'=>'Tipo de evento','contract_description'=>'Texto del contrato','notes'=>'Notas','package_id'=>'Paquete','package_quantity'=>'Cantidad de paquetes','advance'=>'Anticipo','price'=>'Precio','discount'=>'Descuento','travel_expenses'=>'Viáticos'][$field] ?? $field }}</option>@endforeach</select>
@foreach($state['editable_fields'] as $field)
<div data-change-field="{{ $field }}" @if(!$loop->first) hidden @endif><label for="change-{{ $field }}">Nuevo valor</label>
@if(in_array($field,['package_id','event_type_id']))<select id="change-{{ $field }}" name="payload[{{ $field }}]" class="form-control mb-3" required @disabled(!$loop->first)>@foreach($state['field_options'][$field] as $key=>$label)<option value="{{ $key }}">{{ $label }}</option>@endforeach</select>
@elseif(in_array($field,['notes','contract_description']))<textarea id="change-{{ $field }}" name="payload[{{ $field }}]" class="form-control mb-3" required @disabled(!$loop->first) maxlength="10000"></textarea>
@else<input id="change-{{ $field }}" name="payload[{{ $field }}]" type="{{ $field==='event_date'?'datetime-local':(in_array($field,['price','advance','discount','travel_expenses','package_quantity'])?'number':'text') }}" step="{{ $field==='package_quantity'?'1':'0.01' }}" min="0" class="form-control mb-3" required @disabled(!$loop->first)>
@endif</div>@endforeach
@if($state['requires_approval'])<label for="reason">Motivo</label><textarea id="reason" name="reason" class="form-control mb-3" required maxlength="2000"></textarea>@endif
<button class="btn btn-primary mt-3">{{ $state['requires_approval']?'Solicitar cambio':'Guardar cambio' }}</button></form>@endif
@if($state['can_request_cancel'])<form method="post" action="{{ url('/panel/events/'.$state['event_id'].'/changes/requests') }}" class="card p-3 mb-4">@csrf<input type="hidden" name="request_id" value="{{ (string) \Illuminate\Support\Str::uuid() }}"><input type="hidden" name="action" value="cancel"><input type="hidden" name="payload[]" value=""><label for="cancel-reason">Solicitar cancelación · motivo</label><textarea id="cancel-reason" name="reason" required maxlength="2000" class="form-control mb-3"></textarea><button class="btn btn-outline-danger">Solicitar revisión de cancelación</button></form>@endif
<h2>Solicitudes</h2>@forelse($state['requests'] as $change)<article class="card p-3 mb-3"><h3 class="h5">#{{ $change['id'] }} · {{ $change['action']==='cancel'?'Cancelación':'Cambio de datos' }} · {{ $change['status'] }}</h3>
@if(isset($change['reason']))<p>{{ $change['reason'] }}</p>@endif
@if(isset($change['payload']))<dl>@foreach($change['payload'] as $key=>$value)<dt>{{ $key }}</dt><dd>{{ is_scalar($value)?$value:'' }}</dd>@endforeach</dl>@endif
@if($change['can_review'] ?? false)<form method="post" action="{{ url('/panel/events/'.$state['event_id'].'/changes/requests/'.$change['id'].'/review') }}">@csrf<label for="review-{{ $change['id'] }}">Motivo de la revisión</label><textarea id="review-{{ $change['id'] }}" name="reason" required maxlength="2000" class="form-control mb-3"></textarea><button name="decision" value="approve" class="btn btn-primary">Autorizar y aplicar</button> <button name="decision" value="reject" class="btn btn-outline-danger">Rechazar</button></form>@endif</article>@empty<p>No hay solicitudes.</p>@endforelse</div>
@endsection

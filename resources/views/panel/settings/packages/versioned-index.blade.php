@extends('templates.adminlte')
@section('main-content')
<main class="package-configurator">
    <header><p>CONFIGURACIÓN / PAQUETES</p><h1>Paquetes comerciales</h1><p>Servicios, configuraciones y versiones. Las referencias del paquete no reservan inventario.</p>@can('packages.manage')<a class="pkg-button" href="{{ route('packages.create') }}">Crear paquete</a> <a class="pkg-button" href="{{ route('packages.import-catalog') }}">Importar catálogo PDF</a>@endcan</header>
    <form method="GET" class="pkg-fields">
        <label>Buscar<input name="search" value="{{ $search }}" placeholder="Nombre, descripción o PKG-0001"></label>
        <label>Tipo<select name="kind"><option value="">Todos</option value="standard" @selected(request('kind')==='standard')>Estándar</option><option value="specific" @selected(request('kind')==='specific')>Productos específicos</option><option value="configurable" @selected(request('kind')==='configurable')>Configurable</option><option value="custom" @selected(request('kind')==='custom')>Personalizado</option></select></label>
        <label>Estado<select name="status"><option value="">Todos</option value="active" @selected(request('status')==='active')>Publicado / activo</option><option value="draft" @selected(request('status')==='draft')>Borrador</option><option value="inactive" @selected(request('status')==='inactive')>Inactivo</option><option value="archived" @selected(request('status')==='archived')>Archivado</option></select></label>
        <label>Visibilidad<select name="public"><option value="">Todas</option><option value="1" @selected(request('public')==='1')>Público</option><option value="0" @selected(request('public')==='0')>Interno</option></select></label>
        <label>Categoría<input name="category" value="{{ request('category') }}"></label><button class="pkg-button">Filtrar</button><a href="{{ route('settings.packages.index') }}">Limpiar</a>
    </form>
    <div class="pkg-table-wrap"><table><thead><tr><th>Imagen</th><th>Paquete</th><th>Categoría</th><th>Tipo</th><th>Precio comercial</th><th>Estado</th><th>Visibilidad</th><th>Actualización</th><th>Acciones</th></tr></thead><tbody>
    @forelse($listRows as $p)
        @php($cover=$p->commercialProfile?->media->firstWhere('is_cover',true))
        <tr><td>@if($cover && auth()->user()->can('website.packages.manage'))<img src="{{ route('organizer.admin.media',['media'=>$cover->id]) }}" alt="{{ $cover->alt ?: $p->name }}" width="64" loading="lazy">@else<span aria-label="Sin imagen">◇</span>@endif</td><td><strong>{{ $p->name }}</strong><br>PKG-{{ str_pad($p->id,4,'0',STR_PAD_LEFT) }}</td><td>{{ $p->commercialProfile?->visual_category ?: 'Sin categoría' }}</td><td>{{ ['standard'=>'Estándar','specific'=>'Específico','configurable'=>'Configurable','custom'=>'Personalizado'][$p->package_kind] ?? 'Configuración heredada' }}</td><td>{{ $p->package_kind==='custom' && !$p->price ? 'Cotización individual' : '$'.number_format((float)$p->price,2).' MXN' }}</td><td>{{ ['active'=>'Publicado / activo','draft'=>'Borrador','inactive'=>'Inactivo','archived'=>'Archivado'][$p->status] ?? $p->status }}@if(!$p->current_version_id && $p->requirements_count) · Disponible @endif</td><td>{{ $p->commercialProfile?->status==='published' ? 'Público' : 'Interno' }}</td><td>{{ $p->updated_at?->format('d/m/Y H:i') }}</td><td><a href="{{ route('packages.show',$p->id) }}">Consultar</a>@can('packages.manage') · <a href="{{ route('packages.edit',$p->id) }}">Editar / versiones</a>@endcan</td></tr>
    @empty<tr><td colspan="9">No se encontraron paquetes</td></tr>@endforelse
    </tbody></table></div><x-panel.pagination :paginator="$listRows" />
</main>
@endsection

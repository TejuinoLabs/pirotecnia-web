<section class="wc-panel">
<h2>Publicación del catálogo</h2><p>Los artículos regulados se publican únicamente con fines informativos. Las solicitudes se habilitan solo para ofertas no reguladas expresamente revisadas.</p>
<form method="get"><input type="hidden" name="tab" value="catalog"><label>Buscar producto<input name="q" value="{{ request('q') }}" maxlength="120"></label><button class="wc-button">Buscar</button></form>
<div class="wc-table-scroll"><table><thead><tr><th>Producto</th><th>Publicación</th><th>Acción</th></tr></thead><tbody>@foreach($catalogProducts as $product)<tr><td>{{ $product->display_name }}</td><td>{{ ['published'=>'Publicado','draft'=>'Borrador','unpublished'=>'Retirado'][$catalogEntries[$product->id]->publication_state ?? 'draft'] }}</td><td><a href="{{ route('website.platform',['tab'=>'catalog','edit'=>$product->id]) }}">Revisar publicación</a></td></tr>@endforeach</tbody></table></div>{{ $catalogProducts->links() }}
</section>
@if($catalogProduct)
<section class="wc-panel"><h2>{{ $catalogProduct->display_name }}</h2>
<form method="post" action="{{ route('website.platform.catalog',$catalogProduct->id) }}" class="wc-form-grid">@csrf<input name="active" type="hidden" value="1">
<label>Estado<select name="publication_state">@foreach(['draft'=>'Borrador','published'=>'Publicado','unpublished'=>'Retirado'] as $value=>$label)<option value="{{ $value }}" @selected(($catalogEntry->publication_state ?? 'draft')===$value)>{{ $label }}</option>@endforeach</select></label>
<label>Descripción pública revisada<textarea name="public_description" maxlength="3000">{{ old('public_description',$catalogEntry->public_description ?? '') }}</textarea></label>
<label>Publicar desde<input type="datetime-local" name="visible_from" value="{{ $catalogEntry?->visible_from ? \Illuminate\Support\Carbon::parse($catalogEntry->visible_from)->timezone('America/Mexico_City')->format('Y-m-d\TH:i') : '' }}"></label>
<label>Retirar desde<input type="datetime-local" name="visible_until" value="{{ $catalogEntry?->visible_until ? \Illuminate\Support\Carbon::parse($catalogEntry->visible_until)->timezone('America/Mexico_City')->format('Y-m-d\TH:i') : '' }}"></label>
<label>Fotografía<select name="image_approved"><option value="0">No publicar fotografía</option><option value="1" @selected($catalogEntry?->image_approved)>Fotografía actual autorizada</option></select></label>
<label>Solicitudes<select name="non_regulated_offering"><option value="0">Artículo informativo regulado</option><option value="1" @selected($catalogEntry?->non_regulated_offering)>Oferta no regulada elegible</option></select></label>
<label><input type="checkbox" name="non_regulated_confirmed" value="1">Verifiqué que esta oferta no es un producto pirotécnico regulado (requerido para habilitar solicitudes).</label>
<label>Evidencia y referencia de autorización<textarea name="authorization_reference" minlength="5" maxlength="500" required>{{ old('authorization_reference',$catalogEntry->authorization_reference ?? '') }}</textarea></label><button class="wc-button">Guardar publicación revisada</button>
</form></section>@endif

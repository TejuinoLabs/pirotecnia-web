@if($filter = $panelNav['scope_filter'] ?? null)
<section aria-label="Filtro del módulo" class="mx-4 mt-20 rounded-xl border border-primary-600 bg-primary-800 p-4">
    <form action="/workspace/context" method="POST" class="flex flex-wrap items-end gap-3">
        @csrf
        <input type="hidden" name="return_to" value="{{ $filter['return_to'] }}">
        <div class="min-w-0 flex-1"><label for="module-scope" class="mb-1 block text-sm">{{ $filter['label'] }}</label>
            <select id="module-scope" name="context" class="min-h-12 w-full rounded-lg border border-primary-600 bg-primary-900 p-2">
                <option value="global" @selected($filter['selected']==='global')>Todos los autorizados</option>
                @foreach($filter['options'] as $option)<option value="{{ $option['id'] }}" @selected($filter['selected']===$option['id'])>{{ $option['label'] }}</option>@endforeach
            </select>
        </div>
        <button class="min-h-12 rounded-lg bg-secondary px-5 py-2 font-semibold text-on-secondary">Aplicar filtro</button>
    </form>
</section>
@endif

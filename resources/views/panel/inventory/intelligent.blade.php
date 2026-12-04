@extends('templates.adminlte')
@section('content')
<div class="mx-auto mt-16 max-w-4xl space-y-6 px-4 py-8" x-data="inventoryCapture()" data-capture-csrf="{{ csrf_token() }}">
    <header class="flex flex-wrap items-center justify-between gap-3">
        <div><h1 class="text-3xl font-bold">Inventario inteligente</h1><p class="mt-2 text-on-primary/70">Cuéntanos qué llegó, qué entregaste o qué regresó.</p></div>
        <button class="rounded-xl border px-4 py-3" @click="fresh()" :disabled="busy || recording">Nueva captura</button>
    </header>
    <nav class="flex flex-wrap gap-4 text-secondary" aria-label="Consultas de inventario">
        <a href="{{ route('inventories.index') }}">Consultar inventario</a>
        <a href="{{ route('inventory.kardex') }}">Movimientos / Kardex</a>
        <a href="{{ route('inventory.preparations') }}">Entregas de eventos</a>
    </nav>
    <p role="alert" class="rounded-xl border border-error p-4 text-error" x-show="error" x-text="error"></p>
    <p role="status" aria-live="polite" x-show="busy" x-text="stage"></p>
    <section class="space-y-4 rounded-2xl bg-primary-800 p-5" x-show="!draft || !['confirmed','cancelled'].includes(draft.status)">
        <label class="block font-semibold" for="capture-text">Escribe un mensaje</label>
        <textarea id="capture-text" x-model="text" :disabled="busy || !!draft || submittedText !== null" maxlength="12000" rows="3" class="w-full rounded-xl bg-primary-900 p-4" placeholder="Llegaron 10 radios y 5 extensiones"></textarea>
        <p x-show="draft" class="text-sm text-on-primary/70">La captura original se conserva. Usa la corrección para cambiar la propuesta.</p>
        <div class="flex flex-wrap items-center gap-3">
            <label class="cursor-pointer rounded-xl border px-4 py-3">Adjuntar foto o audio<input type="file" class="sr-only" accept="application/pdf,image/jpeg,image/png,image/webp,audio/*" :disabled="busy" @change="upload($event.target.files[0]); $event.target.value='' "></label>
            <label class="cursor-pointer rounded-xl border px-4 py-3">Tomar foto<input type="file" class="sr-only" accept="image/*" capture="environment" :disabled="busy" @change="upload($event.target.files[0]); $event.target.value='' "></label>
            <button class="rounded-xl border px-4 py-3" @click="record()" :disabled="busy" x-text="recording ? 'Detener grabación' : 'Grabar voz'"></button>
        </div>
        <div x-show="audioUrl" class="space-y-2"><audio :src="audioUrl" controls></audio><button class="mr-4 text-secondary" @click="upload(audio).then(() => {if (!error) clearAudio()})" :disabled="busy">Adjuntar nota de voz</button><button @click="clearAudio()" :disabled="busy">Eliminar audio</button></div>
        <div class="flex flex-wrap gap-3"><button class="rounded-xl bg-secondary px-5 py-3 font-bold text-primary-900" @click="interpret()" :disabled="busy || recording">Preparar propuesta</button><button class="rounded-xl border px-5 py-3" @click="manual()" :disabled="busy">Captura manual</button></div>
        <p class="text-sm text-on-primary/70">Hasta 5 archivos de 10 MB; máximo 20 MB por captura. Documentos PDF, fotografías JPG, PNG o WebP; notas de voz. Revisa el contenido antes de confirmar.</p>
    </section>
    <template x-if="draft">
        <section class="space-y-4 rounded-2xl bg-primary-800 p-5">
            <h2 class="text-xl font-bold">Tu captura <span x-text="'#'+draft.id"></span></h2>
            <p x-text="({draft:'Borrador',processing:'Procesando',processing_error:'No se pudo interpretar',needs_information:'Revisa los datos detectados',pending_confirmation:'Pendiente de confirmación',confirmed:'Confirmado',cancelled:'Cancelado'})[draft.status]"></p>
            <p class="text-warning" x-text="draft.error"></p>
            <details><summary class="cursor-pointer">Ver captura y evidencias</summary>
                <template x-for="(message,i) in draft.conversation" :key="i"><p class="my-2 whitespace-pre-wrap" x-text="message.text"></p></template>
                <template x-for="file in draft.evidence" :key="file.id"><div class="my-2"><a class="text-secondary" :href="base+'/evidence/'+file.id" target="_blank" rel="noopener">Abrir evidencia</a><span class="text-warning" x-show="file.possible_duplicate"> · Posible duplicado</span><p x-text="file.transcription"></p></div></template>
            </details>
            <template x-if="draft.receipt"><div role="status" class="rounded-xl border border-secondary p-4"><h3 class="text-xl font-bold" x-text="draft.receipt.folio"></h3><p>Movimiento confirmado por el servidor.</p><p x-show="draft.receipt.transfer_id" x-text="'Traslado #'+draft.receipt.transfer_id+' enviado. Continúa en tránsito hasta confirmar su recepción física.'"></p><a x-show="draft.receipt.transfer_id" class="inline-flex min-h-16 items-center text-secondary underline" href="{{ route('inventory.transfers') }}">Consultar y recibir traslado</a><p x-text="new Date(draft.receipt.confirmed_at).toLocaleString('es-MX')"></p></div></template>
            <div x-show="draft.status === 'confirmed'" class="space-y-3">
                <template x-if="draft.correction_request"><p class="text-warning" x-text="draft.correction_request.status === 'compensated' ? 'Captura compensada. El comprobante original se conserva.' : 'Corrección solicitada; pendiente de autorización.'"></p></template>
                <label x-show="!draft.correction_request" class="block">Solicitar corrección<input class="mt-1 w-full rounded-lg bg-primary-900 p-3" x-model="correctionReason" placeholder="Explica qué debe corregirse"></label>
                <button class="text-secondary" x-show="!draft.correction_request" @click="requestCorrection()" :disabled="busy || correctionReason.length < 5">Enviar solicitud</button>
                <button class="rounded-xl border px-4 py-3" x-show="context.can_compensate && draft.correction_request?.status === 'requested'" @click="compensate()" :disabled="busy">Autorizar compensación completa</button>
                <details><summary class="cursor-pointer">Reportar incidencia</summary><div class="mt-3 space-y-3"><label class="block">Descripción<input class="w-full rounded-lg bg-primary-900 p-3" x-model="incidentText"></label><label class="block">Activo involucrado (opcional)<select class="w-full rounded-lg bg-primary-900 p-3" x-model.number="incidentAsset"><option :value="null">Incidencia general de la captura</option><template x-for="a in context.assets.filter(a => draft.receipt.proposal.items.some(l => l.asset_ids.includes(a.id)))" :key="a.id"><option :value="a.id" x-text="a.code"></option></template></select></label><button class="text-secondary" @click="reportIncident()" :disabled="busy || incidentText.length < 5">Registrar incidencia</button></div></details>
                <template x-for="incident in (draft.incidents || [])" :key="incident.id"><div class="rounded-xl border p-3"><p x-text="incident.description"></p><p x-text="incident.status === 'resolved' ? 'Resuelta: '+incident.resolution : 'Abierta'"></p><div x-show="context.can_compensate && incident.status === 'open'"><input class="my-2 w-full rounded-lg bg-primary-900 p-3" x-model="incidentResolution" placeholder="Describe la resolución y revisión física del activo"><button class="text-secondary" @click="resolveIncident(incident.id)" :disabled="busy || incidentResolution.length < 5">Resolver y liberar activo revisado</button></div></div></template>
                <p class="text-sm text-on-primary/70">La compensación conserva el historial y solo procede si no hay operaciones posteriores. Después se puede registrar una captura corregida.</p>
            </div>
            <template x-if="draft.proposal && !['confirmed','cancelled'].includes(draft.status)">
                <fieldset class="space-y-5" :disabled="busy">
                    <template x-for="(warning,i) in (draft.proposal.warnings || [])" :key="i"><p class="text-warning" x-text="warning"></p></template>
                    <div class="grid gap-4 sm:grid-cols-2">
                        <label>Operación<select class="mt-1 w-full rounded-lg bg-primary-900 p-3" x-model="draft.proposal.type"><option value="">Selecciona</option><option value="entry">Entrada nueva</option><option value="issue">Salida / entrega</option><option value="return">Devolución</option><option value="transfer">Traspaso</option></select></label>
                        <label>Almacén<select class="mt-1 w-full rounded-lg bg-primary-900 p-3" x-model.number="draft.proposal.location_id"><option value="">Selecciona</option><template x-for="place in context.locations" :key="place.id"><option :value="place.id" x-text="place.name"></option></template></select></label>
                        <label x-show="draft.proposal.type === 'transfer'">Destino<select class="mt-1 w-full rounded-lg bg-primary-900 p-3" x-model.number="draft.proposal.destination_id"><option :value="null">Selecciona</option><template x-for="place in context.locations" :key="place.id"><option :value="place.id" x-text="place.name"></option></template></select></label>
                        <label x-show="['issue','return'].includes(draft.proposal.type)">Responsable <span x-text="draft.proposal.responsible || ''"></span><select class="mt-1 w-full rounded-lg bg-primary-900 p-3" x-model.number="draft.proposal.responsible_id"><option :value="null">Selecciona</option><template x-for="person in context.people" :key="person.id"><option :value="person.id" x-text="person.name"></option></template></select></label>
                    </div>
                    <label class="block">Buscar más artículos<div class="flex gap-2"><input class="w-full rounded-lg bg-primary-900 p-3" x-model="catalogQuery" @keydown.enter.prevent="searchCatalog()"><button class="text-secondary" @click="searchCatalog()" :disabled="busy">Buscar</button></div></label>
                    <template x-for="(line,i) in draft.proposal.items" :key="i">
                        <div class="space-y-3 rounded-xl border border-on-primary/20 p-4">
                            <p class="text-warning" x-show="!line.product_id || !line.quantity || !line.unit">Requiere revisión</p><p x-text="line.name"></p>
                            <label class="block">Artículo<select class="mt-1 w-full rounded-lg bg-primary-900 p-3" x-model.number="line.product_id" @change="chooseProduct(line)"><option value="">Selecciona coincidencia</option><template x-for="product in suggestions(line)" :key="product.id"><option :value="product.id" x-text="product.name"></option></template></select></label>
                            <div class="flex flex-wrap gap-3"><label>Cantidad<input type="number" min="0.001" step="0.001" class="ml-2 w-28 rounded-lg bg-primary-900 p-3" x-model.number="line.quantity"></label><label>Unidad<input class="ml-2 w-24 rounded-lg bg-primary-900 p-3" x-model="line.unit"></label><button class="text-error" @click="draft.proposal.items.splice(i,1)">Quitar</button></div>
                            <label x-show="draft.proposal.type === 'return'" class="block">Entrega original<select class="mt-1 w-full rounded-lg bg-primary-900 p-3" x-model.number="line.custody_id" @change="selectCustody(line)"><option :value="null">Selecciona</option><template x-for="c in context.custodies.filter(c => c.product_id === Number(line.product_id))" :key="c.id"><option :value="c.id" x-text="'Entrega #'+c.id+' · Pendiente: '+(c.quantity-c.returned_quantity)"></option></template></select></label>
                            <fieldset x-show="product(line)?.tracks_individual_assets"><legend>Identifica cada unidad</legend><template x-for="a in assets(line)" :key="a.id"><label class="mr-4 inline-flex gap-2 py-2"><input type="checkbox" :value="a.id" x-model.number="line.asset_ids"><span x-text="a.code+' '+(a.serial_number || '')"></span></label></template></fieldset>
                        </div>
                    </template>
                    <button class="text-secondary" @click="addLine()">+ Agregar artículo</button>
                    <details><summary class="cursor-pointer">Evento, fecha y referencia</summary><div class="mt-3 grid gap-3 sm:grid-cols-2">
                        <label>Evento<select class="w-full rounded-lg bg-primary-900 p-3" x-model.number="draft.proposal.event_id"><option :value="null">Sin evento</option><template x-for="e in context.events" :key="e.id"><option :value="e.id" x-text="e.client_name+' · '+e.event_date"></option></template></select></label>
                        <label>Fecha declarada<input type="date" class="w-full rounded-lg bg-primary-900 p-3" x-model="draft.proposal.date"></label>
                        <label>Proveedor declarado (opcional)<input class="w-full rounded-lg bg-primary-900 p-3" x-model="draft.proposal.supplier"></label>
                        <label>Referencia<input class="w-full rounded-lg bg-primary-900 p-3" x-model="draft.proposal.reference"></label><label>Observaciones<input class="w-full rounded-lg bg-primary-900 p-3" x-model="draft.proposal.notes"></label>
                    </div></details>
                    <label class="flex items-start gap-3"><input type="checkbox" x-model="draft.proposal.document_reviewed"><span>Revisé la documentación y los controles aplicables a los artículos regulados.</span></label>
                    <label x-show="draft.evidence.some(f => f.possible_duplicate)" class="flex gap-3"><input type="checkbox" x-model="draft.proposal.duplicate_reviewed"><span>Revisé la evidencia repetida y esta operación es distinta.</span></label>
                    <label class="block">Corrige con otro mensaje<input class="mt-1 w-full rounded-lg bg-primary-900 p-3" x-model="correction" placeholder="No eran diez radios, eran doce"></label>
                    <button class="text-secondary" @click="interpret()" :disabled="busy || !correction">Aplicar corrección</button>
                    <div class="flex flex-wrap gap-3"><button class="rounded-xl border px-4 py-3" @click="review()" :disabled="busy">Guardar revisión</button><button class="rounded-xl bg-secondary px-5 py-3 font-bold text-primary-900" @click="confirm()" :disabled="busy" x-show="context.can_confirm">Confirmar movimiento</button><button class="rounded-xl border px-4 py-3" @click="cancel()" :disabled="busy">Cancelar captura</button></div>
                </fieldset>
            </template>
        </section>
    </template>
    <section class="rounded-2xl bg-primary-800 p-5"><h2 class="text-xl font-bold">Capturas recientes y borradores</h2><template x-for="d in recent" :key="d.id"><button class="flex w-full justify-between border-b border-on-primary/10 py-4 text-left" @click="open(d.id)" :disabled="busy"><span x-text="d.receipt?.folio || 'Captura #'+d.id"></span><span x-text="statusLabel(d.status)"></span></button></template></section>
    <section class="rounded-2xl bg-primary-800 p-5"><h2 class="text-xl font-bold">Devoluciones pendientes</h2><template x-for="c in context.custodies" :key="c.id"><p class="py-2" x-text="'Entrega #'+c.id+' · '+(context.products.find(p => p.id === c.product_id)?.name || 'Artículo')+' · Pendiente: '+(c.quantity-c.returned_quantity)"></p></template></section>
    <details x-show="context.can_manage" class="rounded-2xl bg-primary-800 p-5"><summary class="cursor-pointer font-bold">Administrar alias y activos</summary><div class="mt-4 space-y-4">
        <label class="block">Artículo<select class="mt-1 w-full rounded-lg bg-primary-900 p-3" x-model.number="adminProduct" @change="const p=context.products.find(p=>p.id===adminProduct); individual=!!p?.tracks_individual_assets; regulated=!!p?.requires_document_review"><option :value="null">Selecciona</option><template x-for="p in context.products" :key="p.id"><option :value="p.id" x-text="p.name"></option></template></select></label>
        <label class="flex gap-3"><input type="checkbox" x-model="individual">Control individual (requiere artículo retornable sin movimientos previos)</label>
        <label class="flex gap-3"><input type="checkbox" x-model="regulated">Requiere revisión documental</label>
        <button class="rounded-xl border px-4 py-3" @click="classify()" :disabled="busy || !adminProduct">Guardar clasificación</button>
        <label class="block">Alias aprobado<input class="mt-1 w-full rounded-lg bg-primary-900 p-3" x-model="aliasName" placeholder="Walkie talkie"></label><button class="text-secondary" @click="approveAlias()" :disabled="busy || !adminProduct || !aliasName">Aprobar alias</button>
        <div class="grid gap-3 sm:grid-cols-2"><label>Código de activo<input class="mt-1 w-full rounded-lg bg-primary-900 p-3" x-model="assetCode"></label><label>Número de serie (si aplica)<input class="mt-1 w-full rounded-lg bg-primary-900 p-3" x-model="assetSerial"></label></div><button class="text-secondary" @click="registerAsset()" :disabled="busy || !adminProduct || !assetCode">Registrar activo sin existencias</button><p class="text-sm">Registrar el activo no agrega stock. Incorpóralo mediante una entrada revisada.</p>
    </div></details>
</div>
@endsection

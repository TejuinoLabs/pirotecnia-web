<section class="admin-section rq-shipments" x-data="requestDeliveryWorkspace({ requestId: detail.id, initial: detail.delivery_tracking })" x-init="$watch('detail.id', id => syncRequest(id, detail.delivery_tracking));
$watch('detail.delivery_tracking', data => syncRequest(detail.id, data))" @input="markDirty()">
    <div class="rq-shipment-heading">
        <div>
            <h2>Envíos y entregas</h2>
            <p>Actualización manual · productos. Pago y solicitud conservan sus estados independientes.</p>
        </div><button type="button" class="pc-button" @click="refresh()" :disabled="saving">Consultar
            actualizaciones</button>
    </div>
    <p role="alert" :hidden="!error" x-text="error"></p>
    <p role="status" :hidden="!notice" x-text="notice"></p>
    <p :hidden="state?.enabled">El seguimiento de entregas no está habilitado en este entorno.</p>
    <p :hidden="!state?.eligibility_message" x-text="state?.eligibility_message"></p>
    <div class="rq-shipment-list"><template x-for="shipment in (state?.shipments || [])" :key="shipment.uuid">
            <article class="rq-shipment-card">
                <div class="rq-shipment-heading"><strong
                        x-text="(shipment.mode==='pickup'?'Recogida':'Envío')+' #'+shipment.number"></strong><span
                        x-text="shipment.label"></span></div>
                <p :hidden="!shipment.preparation_stale" class="rq-shipment-warning">La solicitud cambió. Debes
                    actualizar la preparación antes de registrar la salida.</p>
                <p :hidden="!shipment.content_locked">El contenido que salió es histórico y no puede modificarse.
                    Gestiona cambios con devolución o nuevo envío.</p>
                <ul><template x-for="line in shipment.items" :key="line.presentation_id">
                        <li x-text="line.name+' · '+line.presentation_label+' · Cantidad: '+line.quantity"></li>
                    </template></ul>
                <p :hidden="!shipment.customer_note" x-text="'Visible al cliente: '+shipment.customer_note"></p>
                <details>
                    <summary>Historial y notas internas</summary>
                    <ol><template x-for="event in shipment.history" :key="event.id">
                            <li><strong x-text="event.label"></strong><span
                                    x-text="' · '+new Date(event.occurred_at).toLocaleString('es-MX',{timeZone:'America/Mexico_City'})+' · Usuario #'+event.actor_id"></span>
                                <p x-text="event.customer_note"></p>
                                <p :hidden="!event.internal_note" x-text="'Nota interna: '+event.internal_note"></p>
                                <p :hidden="!event.reason" x-text="'Motivo: '+event.reason"></p>
                            </li>
                        </template></ol>
                </details>
                <button type="button" class="pc-button" :hidden="!state?.can_manage"
                    @click="choose(shipment.uuid)">Actualizar esta entrega</button>
            </article>
        </template></div>
    <button type="button" class="pc-button" :hidden="!state?.history_before" :disabled="historyLoading"
        @click="olderHistory()">Cargar avances anteriores</button>
    <p :hidden="(state?.shipments || []).length">No hay envíos registrados.</p>
    <button type="button" class="pc-button" :hidden="!state?.can_manage" @click="choose('')"
        :disabled="saving || !!pending || !(state?.items || []).some(i => i.unallocated > 0)">Preparar otra entrega</button>
    <form class="rq-shipment-form" @submit.prevent="save()" :hidden="!editing || !state?.can_manage">
        <fieldset :disabled="saving || !!pending">
            <legend x-text="selected?'Actualizar entrega seleccionada':'Preparar una entrega parcial o completa'">
            </legend>
            <label :hidden="!selected">Operación<select class="admin-input" x-model="form.action">
                    <option value="status" :disabled="!(current()?.allowed_transitions || []).length">Actualizar estado
                    </option>
                    <option value="details">Actualizar información</option>
                    <option value="reprepare" :disabled="current()?.content_locked">Actualizar preparación</option>
                    <option value="correction" :disabled="!state?.can_correct">Corrección administrativa</option>
                </select></label>
            <label :hidden="!['status', 'correction'].includes(form.action)">Estado<select class="admin-input"
                    x-model="form.status">
                    <option value="">Selecciona el siguiente estado</option><template
                        x-for="status in (form.action==='correction' ? ['pending','preparing','ready','sent','in_transit','out_for_delivery','delivered','incident','returned','collected'].filter(s=>(state?.mode==='pickup'?!['sent','in_transit','out_for_delivery','delivered'].includes(s):s!=='collected')) : (current()?.allowed_transitions || []))"
                        :key="status">
                        <option :value="status" x-text="label(status)"></option>
                    </template>
                </select></label>
            <label>Fecha y hora real de la actualización (Ciudad de México)<input class="admin-input"
                    type="datetime-local" step="1" x-model="form.occurred_at"></label>
            <div :hidden="!['create', 'reprepare'].includes(form.action)">
                <h3>Contenido de esta entrega</h3>
                <p>La cantidad corresponde a la presentación indicada, no a piezas individuales dentro del empaque.</p>
                <template x-for="line in form.items" :key="line.presentation_id"><label><span
                            x-text="line.name+' · '+line.presentation_label+' · Confirmados: '+line.confirmed"></span><input
                            class="admin-input" type="number" min="0" step="1"
                            x-model="line.quantity"></label></template>
            </div>
            <div class="rq-shipment-fields">
                <label>Responsable de entrega (nombre de atención)<input class="admin-input"
                        x-model="form.responsible_label" maxlength="100" placeholder="Ej. Equipo de entregas"></label>
                <label :hidden="state?.mode === 'pickup'">Transportista (opcional para entrega propia)<input
                        class="admin-input" x-model="form.carrier" maxlength="100"></label>
                <label :hidden="state?.mode === 'pickup'">Número de guía (opcional)<input class="admin-input"
                        x-model="form.tracking_number" maxlength="120"></label>
                <label :hidden="state?.mode === 'pickup'">Enlace HTTPS de seguimiento (opcional)<input
                        class="admin-input" type="url" x-model="form.tracking_url" maxlength="2048"></label>
                <label>Estimación desde · no garantizada<input class="admin-input" type="datetime-local" step="1"
                        x-model="form.estimated_from"></label><label>Estimación hasta (opcional)<input
                        class="admin-input" type="datetime-local" step="1" x-model="form.estimated_until"></label>
            </div>
            <label>Observaciones visibles para el cliente
                <textarea class="admin-input" rows="3" x-model="form.customer_note" maxlength="2000"
                    placeholder="En una incidencia, explica qué ocurrió y el siguiente paso."></textarea>
            </label>
            <details>
                <summary>Notas internas · no se comparten con el cliente</summary><label>Nota interna
                    <textarea class="admin-input" rows="3" x-model="form.internal_note" maxlength="3000"></textarea>
                </label>
            </details>
            <label :hidden="!['reprepare', 'correction'].includes(form.action)">Motivo obligatorio de la corrección o
                nueva preparación
                <textarea class="admin-input" x-model="form.reason" minlength="5" maxlength="1000"></textarea>
            </label>
        </fieldset>
        <p>Registrar una salida requiere la venta confirmada en el POS. Aquí no se genera otra salida de inventario ni
            un reembolso.</p>
        <div class="rq-shipment-actions"><button type="submit" class="pc-button" :disabled="saving || !!pending"
                x-text="saving?'Guardando…':'Guardar actualización'"></button><button type="button"
                class="pc-button" @click="editing=false;reset()" :disabled="saving || !!pending">Cancelar
                captura</button></div>
    </form>
    <div role="status" :hidden="!pending || saving">
        <p>Hay una operación pendiente de confirmar. La captura se conserva.</p><button type="button"
            class="pc-button" @click="save()">Reintentar la misma operación</button><button type="button"
            class="pc-button" @click="reviewPending()" :disabled="!errorStatus || errorStatus >= 500">Conservar captura y
            revisar con la versión consultada</button>
    </div>
</section>

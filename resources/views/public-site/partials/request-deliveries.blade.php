<section class="tracking-deliveries" aria-labelledby="tracking-deliveries-title">
    <div class="tracking-section-heading"><h3 id="tracking-deliveries-title">Entrega</h3><span class="tracking-pill" :hidden="!state.delivery_tracking?.all_delivered">Cantidades entregadas</span></div>
    <p>El pago, la revisión de la solicitud y la entrega se registran por separado.</p>
    <p :hidden="state.delivery_tracking?.shipments?.length">Todavía no hay entregas registradas. Puedes consultar al equipo desde la conversación.</p>
    <template x-for="shipment in (state.delivery_tracking?.shipments || [])" :key="shipment.uuid"><article class="tracking-shipment" :data-status="shipment.status">
        <div class="tracking-section-heading"><h4 x-text="(shipment.mode==='pickup'?'Recogida':'Envío')+' #'+shipment.number"></h4><strong class="tracking-pill" x-text="shipment.label"></strong></div>
        <p class="tracking-footnote" x-text="'Última actualización: '+displayDate(shipment.updated_at)"></p>
        <p :hidden="!shipment.responsible_label" x-text="'Atención de entrega: '+shipment.responsible_label"></p>
        <p class="tracking-estimate" :hidden="!shipment.estimated_from"><strong>Estimación de entrega, no garantizada:</strong> <span x-text="displayDate(shipment.estimated_from)+(shipment.estimated_until?' a '+displayDate(shipment.estimated_until):'')"></span></p>
        <dl class="tracking-delivery-data" :hidden="shipment.mode==='pickup'">
            <template x-if="shipment.carrier"><div><dt>Transportista</dt><dd x-text="shipment.carrier"></dd></div></template>
            <template x-if="shipment.tracking_number"><div><dt>Guía</dt><dd x-text="shipment.tracking_number"></dd></div></template>
        </dl>
        <a class="tracking-button tracking-button--text" :hidden="!shipment.tracking_url" :href="shipment.tracking_url || null" target="_blank" rel="noopener noreferrer">Consultar seguimiento externo ↗</a>
        <p :hidden="!shipment.sent_at" x-text="(shipment.mode==='pickup'?'Recogida registrada: ':'Salida registrada: ')+displayDate(shipment.sent_at)"></p>
        <p :hidden="!shipment.delivered_at" x-text="'Confirmación de entrega: '+displayDate(shipment.delivered_at)"></p>
        <p class="tracking-shipment-note" :hidden="!shipment.customer_note" x-text="shipment.customer_note"></p>
        <p :hidden="shipment.status!=='incident'">El equipo registró una incidencia. Puedes consultar los siguientes pasos en la conversación de esta entrega.</p>
        <details class="tracking-details"><summary>Contenido de esta entrega</summary><ul class="tracking-items"><template x-for="item in shipment.items" :key="item.presentation_id"><li><div><strong x-text="item.name"></strong><span x-text="item.presentation_label"></span></div><strong x-text="'Cantidad: '+item.quantity"></strong></li></template></ul></details>
        <details class="tracking-details" x-data="{expanded:false}"><summary>Historial de avances</summary><ol class="tracking-timeline"><template x-for="event in shipment.history.slice(0,expanded?undefined:5)" :key="event.id"><li><span aria-hidden="true">●</span><div><strong x-text="event.action==='correction'?'Corrección registrada · '+event.label:event.action==='details'?'Información de entrega actualizada':event.label"></strong><time x-text="displayDate(event.occurred_at)"></time><p x-text="event.customer_note"></p></div></li></template></ol><button type="button" class="tracking-button tracking-button--text" :hidden="expanded||shipment.history.length<=5" @click="expanded=true">Ver todos los avances</button></details>
        <button type="button" class="tracking-button tracking-button--secondary" @click="openDeliveryQuestion(shipment)">Consultar sobre mi entrega</button>
    </article></template>
    <details class="tracking-details" :hidden="!(state.delivery_tracking?.shipments || []).length"><summary>Productos entregados y pendientes</summary><ul class="tracking-items"><template x-for="item in (state.delivery_tracking?.items || [])" :key="item.presentation_id"><li><div><strong x-text="item.name"></strong><span x-text="item.presentation_label"></span><small x-text="'Confirmados: '+item.confirmed+' · Entregados: '+item.delivered+' · Pendientes: '+item.pending"></small></div></li></template></ul></details>
    <button type="button" class="tracking-button tracking-button--text" :hidden="!state.delivery_tracking?.history_before" :disabled="deliveryHistoryLoading" @click="olderDeliveryHistory()">Cargar avances anteriores</button>
    <p class="tracking-footnote">Este seguimiento muestra actualizaciones manuales del equipo. No es rastreo GPS en tiempo real.</p>
</section>

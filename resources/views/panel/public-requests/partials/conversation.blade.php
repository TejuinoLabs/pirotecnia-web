<details class="admin-section rq-inline-conversation" x-data="requestCollaboration({endpoint:'/inventory/operations/cashier/public-requests/'+detail.id+'/collaboration',events:'/inventory/operations/cashier/public-requests/'+detail.id+'/collaboration/events',staff:true})" x-init="$watch('detail.id', id => syncStaffRequest(id))">
    <summary><h2>Conversación de esta solicitud</h2></summary>
    <p role="alert" :hidden="!error" x-text="error"></p><p role="status" :hidden="!notice" x-text="notice"></p>
    <template x-if="state"><div><p x-text="state.reference+' · '+state.status"></p><ol class="rq-message-list"><template x-for="activity in messageRows()" :key="activity.revision"><li><strong x-text="activity.author"></strong><time x-text="displayDate(activity.created_at)"></time><p :hidden="!activity.shipment" x-text="activity.shipment?'Consulta sobre entrega #'+activity.shipment.number:''"></p><p x-text="activity.message"></p></li></template></ol>
        <form @submit.prevent="save('comment')" :hidden="!state.actions?.can_comment"><label>Respuesta para el cliente<textarea class="admin-input" x-model="message" minlength="3" maxlength="2000" rows="3" :disabled="saving||!!pendingOperation"></textarea></label><button class="pc-button" :disabled="saving||!!pendingOperation||!!remote||message.trim().length<3">Enviar respuesta</button></form>
        <div :hidden="!remote"><p>Hay cambios nuevos. Tu respuesta se conserva.</p><button type="button" class="pc-button" @click="useRemote(true)">Revisar actualización</button></div>
        <div :hidden="!pendingOperation||saving"><button type="button" class="pc-button" @click="save(pendingOperation.action)">Reintentar respuesta pendiente</button></div>
        <button type="button" class="pc-button" :hidden="!state.history_before" @click="olderHistory()">Cargar mensajes anteriores</button>
    </div></template>
</details>

<section id="request-collaboration" class="request-collab customer-conversation tracking-workspace" x-data="requestCollaboration({endpoint:@js($collaborationEndpoint),events:@js($collaborationEvents),staff:false,verified:@js($collaborationVerified??false),linkAccess:@js($collaborationLinkAccess??true)})">
    <div class="tracking-feedback" role="alert" x-show="error" x-cloak><p x-text="error"></p><button type="button" class="tracking-button tracking-button--secondary" @click="unlock()">Volver a intentar</button></div>
    <p class="tracking-feedback" role="status" x-show="notice" x-text="notice" x-cloak></p>
    <p class="tracking-connection" role="status" x-text="connected?'Información sincronizada':'Consultando actualizaciones…'"></p>
    <div class="tracking-intro" x-show="!state"><h2>Consulta tu solicitud</h2><p>Cargando los detalles…</p></div>
    <template x-if="state"><div>
        <section class="tracking-state-card" :data-tone="state.presentation?.tone || 'neutral'" aria-labelledby="tracking-current-title">
            <span class="tracking-state-symbol" aria-hidden="true" x-text="({inbox:'↓',search:'…',chat:'?',check:'✓',inventory:'□',local_shipping:'→',check_circle:'✓',cancel:'×',info:'i'})[state.presentation?.icon] || '●'"></span>
            <div><p class="tracking-eyebrow">Estado de la solicitud</p><h2 id="tracking-current-title" x-text="state.presentation?.title || state.status"></h2><p x-text="state.presentation?.description || 'Consulta los mensajes del equipo.'"></p></div>
        </section>
        <div class="tracking-summary-grid" aria-label="Resumen de la solicitud">
            <div><span>Contenido</span><strong x-text="state.draft.items.length+' presentaciones'"></strong><small>Las cantidades se muestran por presentación.</small><small>Atención: Equipo San Rafael</small></div>
            <div><span>Última actualización</span><strong x-text="displayDate(state.updated_at)"></strong><small>Hora de Ciudad de México</small></div>
        </div>
        <button type="button" class="tracking-button tracking-button--text tracking-copy-reference" @click="copyReference()">Copiar folio</button>
        <nav class="tracking-tabs" aria-label="Secciones de la solicitud">
            <button type="button" :aria-pressed="trackingTab==='request'" @click="trackingTab='request'" aria-controls="tracking-request-content">Solicitud <span :hidden="!state.actions?.can_accept">· Propuesta pendiente</span></button>
            <button type="button" :aria-pressed="trackingTab==='conversation'" @click="trackingTab='conversation'" aria-controls="tracking-conversation-content">Conversación <span class="tracking-count" :hidden="!state.unread_messages" x-text="state.unread_messages"></span></button>
            <button type="button" :aria-pressed="trackingTab==='activity'" @click="trackingTab='activity'" aria-controls="tracking-activity-content">Actividad</button>
        </nav>
        <div id="tracking-request-content" :hidden="trackingTab!=='request'">
            <section class="tracking-proposal" :hidden="!state.actions?.can_accept || state.presentation?.closed">
                <h3>Hay una propuesta para revisar</h3><p x-text="state.administrator_message"></p>
                <ul class="tracking-changes"><template x-for="(change,index) in (state.change_summary || [])" :key="index"><li x-text="change"></li></template></ul>
                <p>La aceptación corresponde únicamente a esta versión y no confirma pago ni entrega.</p>
                <button type="button" class="tracking-button tracking-button--primary" @click="save('accept')" :disabled="saving||!!pendingOperation||!!remote">Estoy de acuerdo con esta propuesta</button>
                <button type="button" class="tracking-button tracking-button--secondary" :hidden="!state.actions?.can_request_changes" @click="requestChanges=true;deliveryContext=null;trackingTab='conversation';$nextTick(()=>$refs.question?.focus())">Solicitar ajustes a esta propuesta</button>
            </section>
            <p class="tracking-confirmation" :hidden="!state.accepted_revision || state.presentation?.closed">Tu respuesta quedó registrada para la propuesta revisada.</p>
            <div class="tracking-feedback" :hidden="!remote" role="alert"><p>Hay cambios nuevos. Conservamos tu mensaje para que puedas compararlos.</p><button type="button" class="tracking-button tracking-button--secondary" @click="useRemote(true)">Revisar actualización</button></div>
            <details class="tracking-details tracking-product-list" open>
                <summary><h3>Productos de la solicitud <span x-text="'('+state.draft.items.length+')'"></span></h3></summary>
                <ul class="tracking-products"><template x-for="item in state.draft.items" :key="item.presentation_id"><li>
                    <div><strong x-text="item.display_name || item.name"></strong><span x-text="item.presentation_label"></span><small :hidden="!item.text_needs_review">El nombre requiere revisión por el equipo.</small></div>
                    <div><span>Cantidad</span><strong x-text="item.quantity"></strong><small :hidden="item.subtotal===null || item.subtotal===undefined" x-text="item.subtotal+' MXN · estimado'"></small></div>
                </li></template></ul>
                <p class="tracking-footnote">Los importes de la propuesta, cuando existen, están sujetos a la revisión comercial. No equivalen a un comprobante de pago.</p>
            </details>
            <div class="tracking-actions" :hidden="!state.actions?.can_edit">
                <a class="tracking-button tracking-button--secondary" href="{{ preg_replace('~/collaboration$~', '/editar', $collaborationEndpoint) }}">Modificar mi carrito</a>
                <button type="button" class="tracking-button tracking-button--text" @click="trackingTab='conversation';questionOpen=true;$nextTick(()=>$refs.question?.focus())">Tengo una duda</button>
            </div>
            <div class="tracking-actions" :hidden="!state.actions?.can_submit"><p>Tu borrador todavía necesita enviarse a revisión.</p><button type="button" class="tracking-button tracking-button--primary" @click="save('submit')" :disabled="saving||!!pendingOperation||!!remote">Enviar solicitud a revisión</button></div>
            @include('public-site.partials.request-deliveries')
        </div>
        <section id="tracking-conversation-content" :hidden="trackingTab!=='conversation'" aria-labelledby="tracking-conversation-title">
            <div class="tracking-section-heading"><h3 id="tracking-conversation-title">Conversación con el equipo</h3><button type="button" class="tracking-button tracking-button--text" @click="markRead()" :disabled="!state.customer_unread">Marcar como leída</button></div>
            <p>Un mensaje no autoriza cambios en productos, pagos o entregas.</p>
            <ol class="tracking-messages"><template x-for="activity in messageRows()" :key="activity.revision"><li :data-author="activity.kind">
                <div><strong x-text="activity.author"></strong><time x-text="displayDate(activity.created_at)"></time></div>
                <small :hidden="!activity.shipment" x-text="activity.shipment?'Sobre entrega #'+activity.shipment.number:''"></small><p x-text="activity.message"></p>
                <small :hidden="activity.action==='comment'" x-text="label(activity.action)"></small>
            </li></template></ol>
            <p :hidden="messageRows().length">Todavía no hay mensajes en esta conversación.</p>
            <form class="tracking-composer" @submit.prevent="save(requestChanges?'request_changes':'comment')" :hidden="state.actions?.can_comment===false">
                <p :hidden="!deliveryContext"><strong x-text="deliveryContext?'Consulta sobre entrega #'+deliveryContext.number:''"></strong> <button type="button" class="tracking-button tracking-button--text" @click="deliveryContext=null">Quitar contexto</button></p>
                <p :hidden="!requestChanges">Estás solicitando ajustes a la propuesta vigente. Describe qué necesitas cambiar. <button type="button" class="tracking-button tracking-button--text" @click="requestChanges=false">Enviar solo una consulta</button></p>
                <label for="request-collaboration-message">Tu mensaje<textarea id="request-collaboration-message" x-ref="question" x-model="message" maxlength="2000" minlength="3" rows="3" required :disabled="saving||!!pendingOperation" placeholder="Escribe tu consulta al equipo"></textarea></label>
                <button class="tracking-button tracking-button--primary" :disabled="saving||!!pendingOperation||!!remote||message.trim().length<3||(requestChanges&&!state.actions?.can_request_changes)" x-text="saving?'Enviando…':requestChanges?'Solicitar ajustes':'Enviar mensaje'"></button>
            </form>
        </section>
        <section id="tracking-activity-content" :hidden="trackingTab!=='activity'" aria-labelledby="tracking-activity-title">
            <h3 id="tracking-activity-title">Actividad de la solicitud</h3><p>Los mensajes y propuestas se distinguen de los cambios de estado.</p>
            <ol class="tracking-timeline"><template x-for="activity in activityRows()" :key="activity.revision"><li>
                <span aria-hidden="true" x-text="['comment','information'].includes(activity.action)?'✉':'●'"></span><div><strong x-text="label(activity.action)"></strong><p x-text="activity.author+' · '+displayDate(activity.created_at)"></p><p x-text="activity.message"></p>
                    <details :hidden="!['propose','resubmit'].includes(activity.action)"><summary>Consultar esta versión</summary><template x-for="item in (activity.snapshot?.items || [])" :key="item.presentation_id"><p x-text="(item.display_name||item.name)+' · '+item.presentation_label+' · Cantidad: '+item.quantity"></p></template></details>
                </div>
            </li></template></ol>
            <p :hidden="state.history.length">Aún no hay cambios registrados.</p>
            <button type="button" class="tracking-button tracking-button--text" :hidden="showAllActivity || state.history.length<=10" @click="showAllActivity=true">Ver toda la actividad cargada</button>
            <button type="button" class="tracking-button tracking-button--text" :hidden="!state.history_before" @click="olderHistory();showAllActivity=true">Cargar actividad anterior</button>
        </section>
        <div class="tracking-feedback" :hidden="!pendingOperation||saving"><p>Hay una respuesta sin confirmar. Reintenta la misma operación para evitar duplicarla.</p><button type="button" class="tracking-button tracking-button--secondary" @click="save(pendingOperation.action)">Reintentar respuesta</button></div>
        <details class="tracking-details tracking-private-link"><summary>🔒 Tu enlace privado</summary><p>Quien tenga este enlace puede consultar tu solicitud y participar según los permisos vigentes. Compártelo solo con personas de confianza.</p><button type="button" class="tracking-button tracking-button--secondary" @click="copyTrackingLink()">Copiar enlace privado</button></details>
    </div></template>
    @if($collaborationCanVerify??false)
        <details class="tracking-details tracking-verification"><summary>Verificar mi correo <span class="tracking-optional">Opcional</span></summary><p>El enlace privado mantiene su acceso actual. La verificación de correo es opcional.</p>
            <p role="status" :hidden="!verificationNotice" x-text="verificationNotice"></p><p role="alert" :hidden="!verificationError" x-text="verificationError"></p>
            <button type="button" class="tracking-button tracking-button--secondary" @click="sendCode()" :disabled="codeSending" :hidden="emailVerified" x-text="codeSending?'Enviando…':'Enviar código a mi correo'"></button>
            <form @submit.prevent="verify()" :hidden="!challengeId||emailVerified"><label>Código de seis números<input x-model="verificationCode" inputmode="numeric" autocomplete="one-time-code" maxlength="6" minlength="6" pattern="[0-9]{6}" required></label><button class="tracking-button tracking-button--secondary" :disabled="codeVerifying">Verificar código</button></form>
            <p :hidden="!emailVerified">Tu correo está verificado.</p>
        </details>
    @endif
</section>

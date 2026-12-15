<section id="request-collaboration" class="request-collab customer-conversation" x-data="requestCollaboration({endpoint:@js($collaborationEndpoint),events:@js($collaborationEvents),staff:false,verified:@js($collaborationVerified??false),linkAccess:@js($collaborationLinkAccess??true)})">
    <div class="tracking-feedback" role="alert" x-show="error" x-cloak><p x-text="error"></p><button type="button" class="tracking-button tracking-button--secondary" @click="unlock()">Volver a intentar</button></div>
    <p class="tracking-feedback" role="status" x-show="notice" x-text="notice" x-cloak></p>
    <div class="tracking-intro" x-show="!state"><h2>{{ ($collaborationReadOnly??false) ? 'Consulta tu solicitud' : 'Estamos atendiendo tu solicitud' }}</h2><p role="status">Cargando los detalles…</p></div>
    <template x-if="state"><div class="tracking-intro">
        <template x-if="state.administrator_message"><div class="customer-update"><h2 x-text="state.administrator_action==='propose'?'Tenemos una propuesta para ti':'Mensaje del equipo'"></h2><p x-text="state.administrator_message"></p><ul class="tracking-changes" x-show="state.change_summary.length"><template x-for="(change,index) in state.change_summary.slice(0,3)" :key="index"><li x-text="change"></li></template></ul><details class="tracking-details" x-show="state.change_summary.length>3"><summary>Ver todos los cambios</summary><ul class="tracking-changes"><template x-for="(change,index) in state.change_summary.slice(3)" :key="index"><li x-text="change"></li></template></ul></details></div></template>
        <template x-if="!state.administrator_message"><div><h2 x-text="state.read_only?'Consulta el detalle de tu solicitud':'Estamos revisando tu solicitud'"></h2><p x-text="state.read_only?'Aquí se conservan tus productos y mensajes.':'Recibimos tu selección. Te avisaremos cuando tengamos una respuesta.'"></p></div></template>
        <p class="tracking-confirmation" x-show="state.accepted_revision">Ya recibimos tu respuesta. El equipo continuará con la revisión.</p>
        <p x-show="state.phase==='draft'">Cuando tu selección esté lista, abre tu carrito y envía la solicitud al equipo.</p>
        <div class="tracking-feedback" x-show="remote" role="alert"><p>Hay una actualización. Conservamos tu mensaje para que puedas revisarla.</p><button type="button" class="tracking-button tracking-button--secondary" @click="useRemote(true)">Ver actualización</button></div>
    </div></template>
    @if(!($collaborationReadOnly??false))
    <div class="tracking-actions" x-show="!state?.read_only">
        <template x-if="state&&state.proposal_author==='staff'&&state.proposal_revision!==state.accepted_revision"><button type="button" class="tracking-button tracking-button--primary" @click="save('accept')" :disabled="saving||!!pendingOperation||!!remote">Estoy de acuerdo con los cambios</button></template>
        <a class="tracking-button tracking-button--primary" :class="{'tracking-button--secondary':state?.proposal_author==='staff'&&state?.proposal_revision!==state?.accepted_revision}" href="{{ preg_replace('~/collaboration$~', '/editar', $collaborationEndpoint) }}">Modificar mi carrito</a>
        <button type="button" class="tracking-button tracking-button--text" disabled @click="questionOpen=!questionOpen;$nextTick(()=>{if(questionOpen)$refs.question.focus()})" :disabled="!state||saving">Tengo una duda</button>
    </div>
    @endif
    <form class="tracking-question" @submit.prevent="save('comment')" x-show="questionOpen&&!state?.read_only" x-cloak><label for="request-collaboration-message">¿En qué podemos ayudarte?<textarea id="request-collaboration-message" x-ref="question" x-model="message" maxlength="2000" minlength="3" rows="3" required :disabled="saving||!!pendingOperation" placeholder="Escribe tu mensaje aquí"></textarea></label><button class="tracking-button tracking-button--primary" :disabled="saving||!!pendingOperation||!!remote||message.trim().length<3">Enviar mensaje</button></form>
    <div class="tracking-feedback" x-show="pendingOperation&&!saving" x-cloak><p>No pudimos confirmar tu respuesta. Puedes reintentar sin duplicarla.</p><button type="button" class="tracking-button tracking-button--secondary" @click="save(pendingOperation.action)">Reintentar respuesta</button></div>
    <template x-if="state"><div class="tracking-more">
        <details class="tracking-details"><summary>Ver productos de la solicitud</summary><ul class="tracking-items"><template x-for="item in state.draft.items" :key="item.presentation_id"><li><span x-text="(item.name||item.display_name)+' · '+item.presentation_label"></span><strong x-text="'× '+item.quantity"></strong></li></template></ul></details>
        <details class="tracking-details"><summary>Ver mensajes anteriores</summary><ol class="collab-history"><template x-for="activity in state.history" :key="activity.revision"><li><strong x-text="activity.author"></strong><small x-text="new Date(activity.created_at).toLocaleString('es-MX')"></small><p x-text="activity.message||label(activity.action)"></p></li></template></ol><button type="button" class="tracking-button tracking-button--text" x-show="state.history_before" @click="olderHistory()">Cargar mensajes anteriores</button></details>
    </div></template>
    @if($collaborationCanVerify??false)
    <details class="tracking-details tracking-verification"><summary>Verificar mi correo <span class="tracking-optional">Opcional</span></summary>
        <p>No necesitas un código para usar este enlace. Si lo deseas, puedes verificar tu correo.</p>
        <p role="status" x-show="verificationNotice" x-text="verificationNotice" x-cloak></p><p role="alert" x-show="verificationError" x-text="verificationError" x-cloak></p>
        <p class="tracking-confirmation" x-show="emailVerified" x-cloak>Tu correo está verificado.</p>
        <button type="button" class="tracking-button tracking-button--secondary" disabled @click="sendCode()" :disabled="codeSending" x-show="!emailVerified" x-text="codeSending?'Enviando…':'Enviar código a mi correo'">Enviar código a mi correo</button>
        <form @submit.prevent="verify()" x-show="challengeId&&!emailVerified" x-cloak><label>Código de seis números<input x-model="verificationCode" inputmode="numeric" autocomplete="one-time-code" maxlength="6" minlength="6" pattern="[0-9]{6}" required></label><button class="tracking-button tracking-button--secondary" :disabled="codeVerifying" x-text="codeVerifying?'Verificando…':'Verificar código'">Verificar código</button></form>
    </details>
    @endif
    <div class="tracking-private"><p>Guarda este enlace privado. Quien lo tenga podrá consultar y modificar tu solicitud.</p><button type="button" class="tracking-button tracking-button--text" @click="copyTrackingLink()">Copiar enlace privado</button></div>
</section>

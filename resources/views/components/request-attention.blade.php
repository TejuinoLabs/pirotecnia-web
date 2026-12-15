@can('sales.record_own')
<aside class="request-attention" :class="{'is-urgent':data?.unread||data?.overdue}" x-data="requestAttention(@js(auth()->id()))" x-cloak @click.outside="$refs.attentionDetails.open=false" @keydown.escape.prevent.stop="$refs.attentionDetails.open=false;$refs.attentionSummary.focus()" aria-label="Centro de avisos de solicitudes">
    <details x-ref="attentionDetails"><summary x-ref="attentionSummary" :title="data ? data.unread+' sin leer · '+data.pending+' pendientes' : 'Conectando avisos…'">
        <span aria-hidden="true">✉</span><span class="request-attention-compact" aria-hidden="true"><strong x-text="data?.pending??'…'"></strong><span class="request-attention-label" x-text="data?.pending===1?' solicitud':' solicitudes'"></span></span>
        <span class="sr-only" role="status" aria-live="polite" x-text="data ? 'Avisos de solicitudes: '+data.unread+' sin leer · '+data.pending+' pendientes' : 'Conectando avisos…'"></span>
    </summary><div class="request-attention-panel"><h2>Solicitudes del catálogo</h2><p x-text="data ? data.unread+' sin leer · '+data.pending+' pendientes' : 'Conectando avisos…'"></p>
    <p x-text="error" role="status"></p>
    <template x-if="data"><div><p x-text="data.unassigned+' sin asignar · '+data.under_review+' en revisión'"></p><p x-text="data.awaiting_customer+' esperando al cliente · '+data.requires_attention+' requieren atención'"></p><p x-text="waiting()"></p><p x-text="data.overdue+' sin responsable superan '+data.reminder_minutes+' minutos'"></p>
    <a href="/cashier/solicitudes">Abrir centro de solicitudes</a><label><input type="checkbox" x-model="sound" @change="enableSound()"> Sonido opcional</label><button type="button" @click="enablePush()">Permitir avisos del navegador</button>
    <ol aria-label="Historial de avisos"><template x-for="notification in data.notifications" :key="notification.id"><li><strong x-text="notification.reference"></strong><p x-text="notification.title"></p><p x-show="notification.customer_name" x-text="notification.customer_name"></p><ul><template x-for="(change,index) in notification.summary||[]" :key="index"><li x-text="change"></li></template></ul><p x-text="new Date(notification.created_at).toLocaleString('es-MX')"></p><a :href="notification.url">Consultar solicitud</a><button type="button" @click="read(notification)" :disabled="!!notification.read_at" x-text="notification.read_at?'Leída':'Marcar aviso leído'"></button></li></template></ol></div></template>
    </div></details>
</aside>
@endcan

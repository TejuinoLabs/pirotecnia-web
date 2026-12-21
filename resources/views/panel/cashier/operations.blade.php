<dialog x-ref="operationsDialog" aria-labelledby="operations-title" @cancel.prevent="closeDialog('operationsDialog')">
    <button type="button" @click="closeDialog('operationsDialog');loadQrReport()">Pagos electrónicos</button>
    <div class="dialog-heading"><h2 id="operations-title">Caja, turnos y autorizaciones</h2><button type="button" @click="closeDialog('operationsDialog')" aria-label="Cerrar caja y turnos">Cerrar</button></div>
    <p x-show="operationsState?.required">Abre tu turno antes de cobrar. Cerrar cuenta el efectivo; otra persona autorizada valida el corte.</p>
    <button type="button" @click="loadOperations().catch(e=>error=e.message)" :disabled="busy">Actualizar estado</button>
    <p role="status" x-show="operationsState?.shift" x-text="'Turno #'+operationsState?.shift?.id+' · '+operationsState?.shift?.location_name+' · '+operationsState?.shift?.register_name+' · Efectivo esperado $'+((operationsState?.shift?.expected_now_cents||0)/100).toFixed(2)"></p>
    <p x-show="operationsState?.shift" x-text="'Ingresos: efectivo '+money(operationsState?.shift?.cash_cents||0)+' · Transferencia '+money(operationsState?.shift?.transfer_cents||0)+' · Mercado Pago QR '+money(operationsState?.shift?.mercadopago_qr_cents||0)+' (incluido en electrónicos)' "></p><template x-if="operationsState?.shift"><div>
        <label>Efectivo contado $<input type="number" min="0" step="0.01" x-model="operationCounted"></label>
        <button type="button" :disabled="busy || operationCounted===''" @click="operationCommand('/shifts/'+operationsState.shift.id+'/close',{counted_cents:Math.round(Number(operationCounted)*100)})">Cerrar mi turno</button>
    </div></template>
    <template x-if="operationsState && !operationsState.shift"><div>
        <label>Caja<select x-model="operationRegister"><option value="">Selecciona una caja</option><template x-for="r in operationsState.registers" :key="r.id"><option :value="r.id" x-text="r.name+' · Sucursal #'+r.location_id"></option></template></select></label>
        <label>Fondo de apertura $<input type="number" min="0" step="0.01" x-model="operationOpening"></label>
        <button type="button" :disabled="busy || !operationRegister" @click="operationCommand('/shifts',{uuid:crypto.randomUUID(),register_id:Number(operationRegister),opening_cents:Math.round(Number(operationOpening)*100)})">Abrir mi turno</button>
    </div></template>
    <details x-show="operationsState?.can_configure_registers"><summary>Configurar una caja</summary>
        <label>Sucursal<select x-model="operationLocation"><option value="">Selecciona una sucursal</option><template x-for="l in operationsState?.locations||[]" :key="l.id"><option :value="l.id" x-text="l.name"></option></template></select></label>
        <label>Nombre de caja<input maxlength="100" x-model="operationName"></label><button type="button" :disabled="busy || !operationLocation || !operationName" @click="operationCommand('/registers',{location_id:Number(operationLocation),name:operationName})">Guardar caja</button>
    </details>
    <h3>Autorizaciones de esta venta</h3><p x-show="!operationNeeds.length">Sin autorizaciones pendientes de solicitar para la venta guardada.</p>
    <template x-for="need in operationNeeds" :key="need.permission"><div><span x-text="need.label"></span><button type="button" :disabled="busy" @click="requestOperationPermission(need.permission)">Solicitar autorización</button></div></template>
    <h3>Solicitudes por revisar</h3><template x-for="a in operationApprovals" :key="a.id"><article><p x-text="'Solicitud #'+a.id+' · Sucursal #'+a.location_id+' · '+(a.label||a.permission)"></p><p x-text="a.reason"></p><button type="button" :disabled="busy" @click="reviewOperation(a.id,'approve')">Autorizar</button><button type="button" :disabled="busy" @click="reviewOperation(a.id,'reject')">Rechazar</button></article></template>
    <h3>Abonos pendientes de validación</h3><template x-for="p in operationPayments" :key="p.operation_id"><article><p x-text="'Abono $'+p.amount+' · '+p.date+' · Sucursal #'+p.location_id"></p><button type="button" :disabled="busy" @click="approveReportedPayment(p.operation_id)">Validar abono</button></article></template>
    <template x-for="l in operationsState?.export_locations||[]" :key="l.id"><a :href="'/inventory/operations/cashier/shifts/export?location_id='+l.id" x-text="'Exportar cortes de '+l.name"></a></template>
    <h3>Cortes autorizados</h3><template x-for="cut in operationCuts" :key="cut.id"><article><p x-text="'Turno #'+cut.id+' · '+operationStatus(cut.status)+' · Esperado $'+((cut.expected_cents??cut.expected_now_cents)/100).toFixed(2)"></p><p x-show="cut.counted_cents!==null" x-text="'Contado $'+((cut.counted_cents||0)/100).toFixed(2)+' · Diferencia $'+((cut.difference_cents||0)/100).toFixed(2)"></p><template x-if="cut.status!=='open'"><div><button type="button" x-show="cut.can_validate" :disabled="busy" @click="reviewCut(cut.id,'validate')">Validar corte</button><button type="button" x-show="cut.can_reopen" :disabled="busy" @click="reviewCut(cut.id,'reopen')">Solicitar reapertura autorizada</button></div></template></article></template>
</dialog>

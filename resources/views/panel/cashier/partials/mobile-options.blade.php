{{-- Slots receive the original controls. No second form or second cart. --}}
@foreach(['context' => ['Punto de venta y tarifa', 'context'], 'saleOptions' => ['Opciones de venta', 'sale'], 'promotion' => ['Promociones', 'promotion'], 'totals' => ['Desglose de la venta', 'totals']] as $sheet => [$sheetTitle, $slot])
    <dialog class="mobile-options" x-ref="{{ $sheet }}Dialog" aria-labelledby="pos-{{ $sheet }}-title"
        @cancel.prevent="closeDialog('{{ $sheet }}Dialog')">
        <header class="sheet-heading"><h2 id="pos-{{ $sheet }}-title">{{ $sheetTitle }}</h2><button type="button"
            @click="closeDialog('{{ $sheet }}Dialog')" aria-label="Cerrar {{ mb_strtolower($sheetTitle) }}">×</button></header>
        <div data-ui-slot="{{ $slot }}"></div>
        @if($sheet === 'totals')<dl class="pos-checkout-breakdown"><div><dt>Subtotal</dt><dd x-text="money(cartSubtotal)"></dd></div><div><dt>Descuento</dt><dd x-text="money(cartDiscount)"></dd></div><div><dt>Total</dt><dd x-text="money(total)"></dd></div></dl>@endif
        @if($sheet === 'context')
            <button type="button" @click="closeDialog('contextDialog');openClient()" :disabled="locked"
                x-text="form.client_name&&form.client_name!=='Venta al público'?form.client_name:'+ Agregar cliente'"></button>
        @elseif($sheet === 'saleOptions')
            <button type="button" @click="showDialog('promotionDialog')" aria-haspopup="dialog"
                x-text="appliedPromotions().length?'Administrar promoción activa':'+ Agregar promoción'"></button>
            <button type="button" @click="showDialog('totalsDialog')" aria-haspopup="dialog">Consultar descuentos y desglose</button>
        @endif
        <button type="button" class="primary sheet-done" @click="closeDialog('{{ $sheet }}Dialog')">Volver a la venta</button>
    </dialog>
@endforeach
<dialog class="mobile-options" x-ref="lineActionsDialog" aria-labelledby="pos-line-actions-title"
    @cancel.prevent="closeDialog('lineActionsDialog')">
    <header class="sheet-heading"><h2 id="pos-line-actions-title">Opciones del producto</h2><button type="button"
        @click="closeDialog('lineActionsDialog')" aria-label="Cerrar opciones del producto">×</button></header>
    <p x-text="activeLine?.name"></p><p x-text="activeLine?.presentation_label||'Unidad'"></p>
    <div class="actions">
        <button @click="closeDialog('lineActionsDialog');openQuantity(activeLine)" :disabled="locked">Editar cantidad</button>
        <button @click="closeDialog('lineActionsDialog');editPresentation(activeLine)" :disabled="locked">Cambiar presentación</button>
        <button @click="closeDialog('lineActionsDialog');editPrice(activeLine)" :disabled="locked">Asignar o editar precio</button>
        <button @click="closeDialog('lineActionsDialog');openProductInfo(activeLine)">Consultar información</button>
        <button x-show="context?.can_discount" @click="closeDialog('lineActionsDialog');openSaleDiscounts()" :disabled="locked">Descuentos de la venta</button>
        <button x-show="accountsEnabled&&accountEditable&&(accountMeta?.permissions?.move||accountMeta?.permissions?.split||accountMeta?.permissions?.merge)" @click="closeDialog('lineActionsDialog');openAccountMove()" :disabled="locked">Organizar productos entre cuentas</button>
        <button @click="closeDialog('lineActionsDialog');remove(activeLine)" :disabled="locked">Eliminar producto</button>
    </div>
</dialog>
<dialog class="mobile-options" x-ref="quantityDialog" aria-labelledby="pos-quantity-title"
    @cancel.prevent="closeDialog('quantityDialog')">
    <form @submit.prevent="saveLineQuantity()">
        <header class="sheet-heading"><h2 id="pos-quantity-title">Editar cantidad</h2><button type="button"
            @click="closeDialog('quantityDialog')" aria-label="Cerrar cantidad">×</button></header>
        <p x-text="activeLine?.name"></p>
        <label>Cantidad<input x-ref="quantityInput" x-model="quantityInput" inputmode="numeric" autocomplete="off"
            aria-describedby="pos-quantity-error" :aria-invalid="!!quantityError" :disabled="locked"></label>
        <p id="pos-quantity-error" role="alert" x-text="quantityError"></p>
        <button type="submit" class="primary sheet-done" :disabled="locked">Guardar cantidad</button>
    </form>
</dialog>

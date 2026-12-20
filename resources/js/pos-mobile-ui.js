// Presentation only: move the existing Alpine controls, never clone their state.
const layouts = new WeakMap();

export const compactPosLayout = (width, height) => width < 960 || height >= width;

export function posMobileUi() {
    return {
        compactUi: false,
        activeLine: null,
        quantityInput: '',
        quantityError: '',
        initMobileUi() {
            const root = this.$root;
            const groups = [...root.querySelectorAll('[data-ui-group]')].map(node => {
                const anchor = document.createComment('POS control location');
                node.before(anchor);
                return {node, anchor, slot: root.querySelector(`[data-ui-slot="${node.dataset.uiGroup}"]`)};
            });
            layouts.set(root, {groups, scroll: {catalog: 0, cart: 0}, compact: null});
            this.updateMobileUi();
        },
        updateMobileUi() {
            const layout = layouts.get(this.$root);
            if (!layout) return;
            const compact = compactPosLayout(window.innerWidth, window.innerHeight);
            this.compactUi = compact;
            if (layout.compact === compact) return;
            // Reparenting must not tear down x-model / x-for effects.
            window.Alpine.mutateDom(() => {
                for (const {node, anchor, slot} of layout.groups) {
                    if (compact && slot) slot.append(node);
                    else anchor.after(node);
                }
            });
            layout.compact = compact;
            if (!compact) {
                for (const dialog of this.$root.querySelectorAll('.mobile-options[open]')) dialog.close();
            }
        },
        destroyMobileUi() {
            layouts.delete(this.$root);
        },
        switchPosPane(pane) {
            const layout = layouts.get(this.$root);
            const scroller = key => this.$root.querySelector(key === 'cart' ? '.cart-scroll' : '.catalog-scroll');
            if (layout) layout.scroll[this.mobilePane] = scroller(this.mobilePane)?.scrollTop || 0;
            this.mobilePane = pane;
            this.$nextTick(() => {
                const target = scroller(pane);
                if (target && layout) target.scrollTop = layout.scroll[pane];
            });
        },
        openLineActions(line) {
            this.activeLine = line;
            this.showDialog('lineActionsDialog');
        },
        openQuantity(line) {
            this.activeLine = line;
            this.quantityInput = String(line.count);
            this.quantityError = '';
            this.showDialog('quantityDialog', 'quantityInput');
        },
        saveLineQuantity() {
            if (!this.activeLine || !this.form.items.includes(this.activeLine)) return;
            // The existing catalog editor owns validation, removal and stock checks.
            this.setCardQuantity(this.activeLine, this.quantityInput);
            this.quantityError = this.error;
            if (!this.quantityError) this.closeDialog('quantityDialog');
        },
    };
}

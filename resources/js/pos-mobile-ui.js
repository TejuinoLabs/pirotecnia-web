import { posCatalogUi } from "./pos-catalog-ui.js";
// Presentation only: move the existing Alpine controls, never clone their state.
const layouts = new WeakMap();

export const compactPosLayout = (width, height) =>
    width < 960 || height >= width;

export function posMobileUi() {
    return {
        compactUi: false,
        activeLine: null,
        selectedCartLineUuid: null,
        lastAddedLine: null,
        quantityInput: "",
        quantityError: "",
        initMobileUi() {
            const root = this.$root;
            const groups = [...root.querySelectorAll("[data-ui-group]")].map(
                (node) => {
                    const anchor = document.createComment(
                        "POS control location",
                    );
                    node.before(anchor);
                    return {
                        node,
                        anchor,
                        slot: root.querySelector(
                            `[data-ui-slot="${node.dataset.uiGroup}"]`,
                        ),
                    };
                },
            );
            layouts.set(root, {
                groups,
                scroll: { catalog: 0, cart: 0 },
                compact: null,
                quantities: new Map(),
                account: null,
                highlightTimer: null,
            });
            // One UI observer updates both quantities and confirmation when any cart field changes.
            this.$watch("form", () => {
                this.reconcileCartSelection();
                this.highlightCartChange();
                this.rebuildPresentationIndex();
                this.refreshVisualSync();
            });
            this.$watch("activeAccountUuid", () => {
                const layout = layouts.get(root);
                if (layout) {
                    layout.account = this.activeAccountUuid;
                    layout.quantities = new Map(
                        this.form.items.map((l) => [l.line_uuid, l.count]),
                    );
                }
                this.lastAddedLine = null;
                this.selectedCartLineUuid = null;
                this.rebuildPresentationIndex();
                this.$nextTick(() => this.revealActiveAccount());
            });
            this.$watch(
                "visualAccountRows().map(account=>account.uuid).join(',')",
                (value, previous) => {
                    if (value !== previous)
                        this.$nextTick(() => this.revealActiveAccount());
                },
            );
            this.updateMobileUi();
            this.initCatalogIndicators();
        },
        updateMobileUi() {
            const layout = layouts.get(this.$root);
            if (!layout) return;
            const compact = compactPosLayout(
                window.innerWidth,
                window.innerHeight,
            );
            this.compactUi = compact;
            this.$nextTick(() => this.revealActiveAccount());
            if (layout.compact === compact) return;
            // Reparenting must not tear down x-model / x-for effects.
            window.Alpine.mutateDom(() => {
                for (const { node, anchor, slot } of layout.groups) {
                    if (
                        slot &&
                        (node.dataset.uiPlacement === "dialog" ||
                            (compact && node.dataset.uiGroup === "context"))
                    )
                        slot.append(node);
                    else anchor.after(node);
                }
            });
            layout.compact = compact;
            if (!compact) {
                for (const dialog of this.$root.querySelectorAll(
                    ".mobile-options[open]:has([data-ui-slot=context])",
                ))
                    dialog.close();
            }
        },
        destroyMobileUi() {
            this.destroyCatalogIndicators();
            clearTimeout(layouts.get(this.$root)?.highlightTimer);
            layouts.delete(this.$root);
        },
        switchPosPane(pane) {
            const layout = layouts.get(this.$root);
            const scroller = (key) =>
                this.$root.querySelector(
                    key === "cart" ? ".cart-scroll" : ".catalog-scroll",
                );
            if (layout)
                layout.scroll[this.mobilePane] =
                    scroller(this.mobilePane)?.scrollTop || 0;
            this.mobilePane = pane;
            this.$nextTick(() => {
                const target = scroller(pane);
                if (target && layout) target.scrollTop = layout.scroll[pane];
            });
        },
        visualAccountRows() {
            return [...this.accountRows].sort(
                (a, b) =>
                    (Number(a.number) || Number.MAX_SAFE_INTEGER) -
                    (Number(b.number) || Number.MAX_SAFE_INTEGER),
            );
        },
        visualAccountKeydown(event) {
            const key = (
                event.code?.match(/^Digit([1-9])$/)?.[1] ||
                event.key ||
                ""
            ).toLowerCase();
            if (
                !/^[1-9]$/.test(key) &&
                !["arrowleft", "arrowright"].includes(key)
            )
                return this.accountKeydown(event);
            if (
                !this.accountsEnabled ||
                !this.accountShortcuts ||
                !event.altKey ||
                event.ctrlKey ||
                event.metaKey ||
                event.isComposing ||
                event.repeat ||
                document.querySelector(".pos dialog[open]")
            )
                return;
            if (
                ["arrowleft", "arrowright"].includes(key) &&
                (["INPUT", "TEXTAREA", "SELECT"].includes(
                    event.target?.tagName,
                ) ||
                    event.target?.isContentEditable)
            )
                return;
            const rows = this.visualAccountRows(),
                index = rows.findIndex(
                    (row) => row.uuid === this.activeAccountUuid,
                );
            const target = /^[1-9]$/.test(key)
                ? Number(key) - 1
                : (index + (key === "arrowright" ? 1 : -1) + rows.length) %
                  rows.length;
            event.preventDefault();
            if (rows[target]) return this.selectAccount(rows[target].uuid);
        },
        revealActiveAccount() {
            const strip = this.$root.querySelector(".account-strip");
            const card = [
                ...this.$root.querySelectorAll("[data-account-uuid]"),
            ].find((el) => el.dataset.accountUuid === this.activeAccountUuid);
            if (!strip || !card || !strip.clientWidth) return;
            const outer = strip.getBoundingClientRect(),
                inner = card.getBoundingClientRect();
            if (inner.left < outer.left)
                strip.scrollLeft += inner.left - outer.left;
            else if (inner.right > outer.right)
                strip.scrollLeft += inner.right - outer.right;
        },
        positionPresentationMenu(event) {
            const details = event.target;
            if (!details.open) return;
            const menu = details.querySelector(".presentation-overflow"),
                scroller = details.closest(".catalog-scroll");
            if (!menu || !scroller) return;
            const anchor = details.getBoundingClientRect(),
                bounds = scroller.getBoundingClientRect();
            const below =
                    Math.min(innerHeight, bounds.bottom) - anchor.bottom - 8,
                above = anchor.top - Math.max(0, bounds.top) - 8;
            const upwards =
                below < Math.min(320, menu.scrollHeight) && above > below;
            details.classList.toggle("opens-up", upwards);
            menu.style.maxHeight =
                Math.max(44, Math.min(320, upwards ? above : below)) + "px";
        },
        chooseVisiblePresentation(product, key, event) {
            const card = event.currentTarget.closest(".product");
            this.selectPresentation(product, key);
            event.currentTarget.closest("details")?.removeAttribute("open");
            this.$nextTick(() =>
                (
                    card?.querySelector(
                        ".presentation > .presentation-choice[aria-pressed=true]",
                    ) || card?.querySelector(".presentation-more > summary")
                )?.focus({ preventScroll: true }),
            );
        },
        viewQuantity(value) {
            return formatPosQuantity(value);
        },
        posSyncShortLabel() {
            return this.visualSync().label;
        },
        openSaleDiscounts() {
            this.showDialog("saleOptionsDialog");
            this.$nextTick(() => {
                if (this.$refs.discountControls)
                    this.$refs.discountControls.open = true;
            });
        },
        highlightCartChange() {
            const layout = layouts.get(this.$root);
            if (!layout) return;
            const changed = this.form.items.find(
                (l) =>
                    !layout.quantities.has(l.line_uuid) ||
                    Number(l.count) >
                        Number(layout.quantities.get(l.line_uuid)),
            );
            layout.quantities = new Map(
                this.form.items.map((l) => [l.line_uuid, l.count]),
            );
            if (
                !changed ||
                this.$root.querySelector("dialog[open]") ||
                document.activeElement?.matches("input,select,textarea")
            )
                return;
            this.lastAddedLine = changed.line_uuid;
            clearTimeout(layout.highlightTimer);
            layout.highlightTimer = setTimeout(() => {
                this.lastAddedLine = null;
            }, 1400);
        },
        scrollLastLine() {
            const scroller = this.$root.querySelector(".cart-scroll");
            const line = [
                ...this.$root.querySelectorAll("[data-line-uuid]"),
            ].find((el) => el.dataset.lineUuid === this.lastAddedLine);
            if (!line || !scroller) return;
            scroller.scrollTop +=
                line.getBoundingClientRect().top -
                scroller.getBoundingClientRect().top;
        },
        openLineActions(line) {
            this.activeLine = line;
            this.showDialog("lineActionsDialog");
        },
        reconcileCartSelection() {
            if (!this.form.items.some(line => line.line_uuid === this.selectedCartLineUuid))
                this.selectedCartLineUuid = null;
        },
        selectCartLine(line, event) {
            if (this.locked || !this.form.items.includes(line)) return;
            // Row background selects; existing controls retain their own action.
            if (event?.currentTarget?.matches('.line') &&
                event.target.closest('button,input,select,textarea,a,label,[contenteditable]')) return;
            this.selectedCartLineUuid = line.line_uuid;
            // Keep focus within the tap gesture so mobile browsers can open their keyboard.
            const input = [...this.$root.querySelectorAll('[data-cart-quantity]')]
                .find(input => input.dataset.cartQuantity === line.line_uuid);
            input?.focus({preventScroll: true});
            input?.select();
        },
        editCartQuantity(line, event) {
            if (this.locked || !this.form.items.includes(line)) return;
            const value = event.target.value;
            // Allow clearing the field while replacing its contents.
            if (!value.trim()) return;
            this.error = '';
            this.setCardQuantity(line, value);
        },
        finishCartQuantity(line, event) {
            event.target.value = String(line.count);
        },
        openQuantity(line) {
            this.activeLine = line;
            this.quantityInput = String(line.count);
            this.quantityError = "";
            this.showDialog("quantityDialog", "quantityInput");
        },
        saveLineQuantity() {
            if (!this.activeLine || !this.form.items.includes(this.activeLine))
                return;
            // The existing catalog editor owns validation, removal and stock checks.
            this.setCardQuantity(this.activeLine, this.quantityInput);
            this.quantityError = this.error;
            if (!this.quantityError) this.closeDialog("quantityDialog");
        },
        ...posCatalogUi(),
    };
}

const quantityFormat = new Intl.NumberFormat("es-MX", {
    maximumFractionDigits: 3,
});
export function formatPosQuantity(value) {
    const number = Number(value);
    return Number.isFinite(number)
        ? quantityFormat.format(number)
        : String(value ?? "");
}

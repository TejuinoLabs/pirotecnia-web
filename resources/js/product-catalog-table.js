import { catalogStockBatchDialog } from './catalog-stock-batch.js';
import { createLiveSearch } from "./live-search.js";
import { formatInventoryQuantity } from "./inventory-quantity.js";

export const catalogColumns = [
    ["product", "Producto"],
    ["sales_group", "Grupo de venta"],
    ["families", "Familias"],
    ["presentations", "Presentaciones"],
    ["prices", "Precios"],
    ["inventory", "Inventario"],
    ["state", "Estado"],
    ["actions", "Acciones"],
];
export const salesGroups = [
    ["unclassified", "Sin clasificar"],
    ["toy", "Juguetería pirotécnica"],
    ["event", "Eventos"],
];
export function catalogPreferences(raw) {
    let p;
    try {
        p = JSON.parse(raw || "{}");
    } catch {
        p = {};
    }
    if (!p || typeof p !== "object") p = {};
    if (Array.isArray(p.columns))
        p.columns = p.columns.map((key) =>
            key === "category" ? "sales_group" : key,
        );
    return {
        density: ["compact", "comfortable", "accessible"].includes(p.density)
            ? p.density
            : "compact",
        columns: catalogColumns
            .map(([k]) => k)
            .filter(
                (k) =>
                    ["product", "actions"].includes(k) ||
                    !Array.isArray(p.columns) ||
                    p.columns.includes(k),
            ),
    };
}
export function stockLabel(row) {
    if (row.registration === "not_tracked") return "No aplica · sin control";
    if (row.registration === "unknown") return "Sin registro";
    return (
        (row.registration === "partial" ? "Parcial: " : "") +
        formatInventoryQuantity(row.physical) +
        " " +
        (row.unit || "") +
        (row.initial_balance_pending ? " · Saldo inicial por conciliar" : row.pending ? " · Por conciliar" : "")
    );
}
const node = (tag, text, cls = "") => {
    const e = document.createElement(tag);
    if (text != null) e.textContent = text;
    e.className = cls;
    return e;
};

export function createCatalogRowOperation(request, uuid = () => crypto.randomUUID()) {
    const pending = new Map();
    return {
        state: id => pending.get(id),
        async assign(id) {
            if (pending.get(id)?.busy) return null;
            const operation = pending.get(id) || {request_id: uuid(), busy: false};
            pending.set(id, operation); operation.busy = true;
            try {
                const result = await request(id, {request_id: operation.request_id});
                pending.delete(id);
                return result;
            } catch (error) {
                if ([400,403,404,409,422].includes(error.status)) pending.delete(id);
                throw error;
            } finally { operation.busy = false; }
        },
    };
}

export async function productCatalogTable({
    api,
    host,
    toolbar,
    permissions,
    userId,
    base,
    csrf,
    onDetail,
    onError = () => {},
}) {
    const canManage = permissions.has("products.manage"),
        canPublish = canManage && permissions.has("settings.manage"),
        canStock = permissions.has("inventory.view"),
        canPrices = permissions.has("prices.view");
    const storageKey = "psr:catalog-table:v1:" + userId;
    let saved;
    try {
        saved = localStorage.getItem(storageKey);
    } catch {}
    let preferences = catalogPreferences(saved),
        page = null,
        loading = false,
        pending = null,
        working = false;
    const selected = new Map(),
        filters = {
            q: new URLSearchParams(location.search).get("q") || "",
            sort: "name",
            direction: "asc",
            per_page: "30",
            page: "1",
        };
    const skuGenerator = createCatalogRowOperation(async (id, body) => (await api(`products/admin-table/${id}/sku`, 'POST', body)).data);
    const presentationCreator = createCatalogRowOperation(async (id, body) => (await api(`products/admin-table/${id}/basic-presentation`, 'POST', body)).data);
    async function createRowPresentation(row, button) {
        if (loading || working || pending || presentationCreator.state(row.id)?.busy) return;
        working = true;
        button.disabled = true; button.textContent = 'Creando…';
        try {
            const result = await presentationCreator.assign(row.id);
            if (!result) return;
            const current = page?.data.find(product => product.id === row.id);
            if (current) current.presentation_count = result.presentation_count;
            const wasSelected = selected.delete(row.id);
            let refreshed = await controller.run(query());
            if (refreshed && !page.data.length && page.current_page > page.last_page) {
                filters.page = String(Math.max(1, page.last_page));
                refreshed = await controller.run(query());
            }
            const message = (result.created ? `Presentación pza creada para ${row.name}.` : `${row.name} ya tiene presentaciones; no se agregó otra.`) + (wasSelected ? ' Vuelve a seleccionar el producto si deseas aplicar otras acciones.' : '');
            if (refreshed) status.textContent = message;
            else status.prepend(node('span', message+' '));
        } catch (error) {
            status.textContent = error.message;
            onError(error);
        } finally {
            working = false;
            render();
            (tableHost.querySelector(`[data-basic-presentation="${row.id}"]`) || tableHost.querySelector(`[data-product-name="${row.id}"]`) || tableHost.querySelector('[data-product-name]') || search).focus();
        }
    }
    async function generateRowSku(row, button) {
        if (loading || working || pending || skuGenerator.state(row.id)?.busy) return;
        button.disabled = true; button.textContent = 'Generando…';
        try {
            const result = await skuGenerator.assign(row.id);
            if (!result) return;
            const current = page?.data.find(product => product.id === row.id);
            if (current) current.sku = result.sku;
            const wasSelected = selected.delete(row.id);
            const refreshed = await controller.run(query());
            const message = `SKU ${result.sku} asignado a ${row.name}.` + (wasSelected ? ' Vuelve a seleccionar el producto si deseas aplicar otras acciones.' : '');
            if (refreshed) status.textContent = message;
            else status.prepend(node('span', message+' '));
            tableHost.querySelector(`[data-product-name="${row.id}"]`)?.focus();
        } catch (error) {
            render();
            status.textContent = error.message;
            onError(error);
            tableHost.querySelector(`[data-generate-sku="${row.id}"]`)?.focus();
        }
    }
    const persist = () => {
        try {
            localStorage.setItem(storageKey, JSON.stringify(preferences));
        } catch {
            status.textContent =
                "Preferencias disponibles solo durante esta sesión.";
        }
    };
    host.classList.add("product-catalog");
    host.dataset.density = preferences.density;
    toolbar.className = "pc-toolbar";
    const indicators = node("div", null, "pc-indicators");
    indicators.setAttribute("role", "group");
    indicators.setAttribute("aria-label", "Catálogo completo, sin filtros");
    const chips = node("div", null, "pc-active-filters");
    const status = node("p", "", "pc-status");
    status.setAttribute("role", "status");
    status.setAttribute("aria-live", "polite");
    const selectionBar = node("div", null, "pc-selection"),
        tableHost = node("div"),
        pagination = node("nav", null, "pc-pagination");
    pagination.setAttribute("aria-label", "Paginación de productos");
    host.replaceChildren(
        indicators,
        toolbar,
        chips,
        status,
        selectionBar,
        tableHost,
        pagination,
    );
    const action = (text, fn, parent, extra = "") => {
        const b = node("button", text, "pc-button " + extra);
        b.type = "button";
        b.addEventListener("click", async () => {
            try {
                await fn();
            } catch (e) {
                status.textContent = e.message;
                onError(e);
            }
        });
        parent.append(b);
        return b;
    };
    const label = (text, input, parent = toolbar) => {
        const l = node("label", null, "pc-filter");
        l.append(node("span", text), input);
        parent.append(l);
        return input;
    };
    const filterDetails = node("details", null, "pc-filters pc-menu");
    filterDetails.append(node("summary", "Filtros"));
    const filterFields = node("div", null, "pc-filter-fields pc-popover");
    filterDetails.append(filterFields);
    const filterControls = new Map();
    const select = (text, key, options, parent = filterFields) => {
        const s = node("select");
        for (const [value, title] of options) {
            const o = node("option", title);
            o.value = value;
            s.append(o);
        }
        s.value = filters[key] || "";
        label(text, s, parent);
        filterControls.set(key, s);
        s.addEventListener("change", () => {
            filters[key] = s.value;
            filters.page = "1";
            selected.clear();
            refreshSelection();
            void controller.run(query());
        });
        return s;
    };
    const search = node("input");
    search.type = "search";
    search.maxLength = 255;
    search.value = filters.q;
    search.placeholder = "Nombre, alias, familia, SKU o código";
    label("Buscar productos", search);
    search.closest("label").classList.add("pc-search");
    let options;
    try {
        options = (await api("products/admin-table/options")).data;
    } catch (e) {
        let replacement = null;
        status.textContent = e.message;
        action(
            "Reintentar carga",
            async () => {
                for (const e of toolbar.querySelectorAll(
                    ".pc-filter,.pc-columns,.pc-filters",
                ))
                    e.remove();
                replacement = await productCatalogTable({
                    api,
                    host,
                    toolbar,
                    permissions,
                    userId,
                    base,
                    csrf,
                    onDetail,
                    onError,
                });
            },
            host,
        );
        return {
            get selected() {
                return replacement?.selected;
            },
            dispose() {
                replacement?.dispose();
            },
        };
    }
    select("Grupo de venta", "sales_group", [["", "Todos"], ...salesGroups]);
    const familyFilter = select("Familia", "family_id", [
        ["", "Todas"],
        ...options.families.map((f) => [
            f.id,
            f.name + (f.active ? "" : " (inactiva)"),
        ]),
    ]);
    select("Estado", "active", [
        ["", "Todos"],
        ["1", "Activos"],
        ["0", "Inactivos"],
    ]);
    if (canStock)
        select("Inventario", "stock_state", [
            ["", "Todos"],
            ["positive", "Con existencias (> 0)"],
        ]);
    select("Presentaciones", "presentation_state", [
        ["", "Todos"],
        ["missing", "Sin presentaciones registradas"],
        ["registered", "Con presentaciones registradas"],
    ]);
    if (canPrices)
        select("Precios por tipo", "price_state", [
            ["", "Todos"],
            ["complete", "Completos"],
            ["partial", "Parciales"],
            ["unconfigured", "Sin configurar"],
        ]);
    const perPage = select(
        "Productos por página",
        "per_page",
        [
            ["15", "15"],
            ["30", "30"],
            ["50", "50"],
        ],
        pagination,
    );
    const perPageLabel = perPage.closest("label");
    toolbar.append(filterDetails);
    const density = node("select");
    for (const [v, t] of [
        ["compact", "Compacta"],
        ["comfortable", "Cómoda"],
        ["accessible", "Accesible"],
    ]) {
        const o = node("option", t);
        o.value = v;
        density.append(o);
    }
    density.value = preferences.density;
    label("Densidad", density);
    density.addEventListener("change", () => {
        preferences.density = density.value;
        host.dataset.density = density.value;
        persist();
    });
    const columnMenu = node("details", null, "pc-columns pc-menu");
    columnMenu.append(node("summary", "Columnas"));
    const columnOptions = node("div", null, "pc-popover pc-column-options");
    columnMenu.append(columnOptions);
    for (const [key, title] of catalogColumns.filter(
        ([k]) =>
            !["product", "actions"].includes(k) &&
            (k !== "inventory" || canStock) &&
            (k !== "prices" || canPrices),
    )) {
        const check = node("input");
        check.type = "checkbox";
        check.checked = preferences.columns.includes(key);
        const l = node("label", null, "pc-column-option");
        l.append(check, node("span", title));
        columnOptions.append(l);
        check.addEventListener("change", () => {
            preferences.columns = catalogColumns
                .map(([k]) => k)
                .filter((k) =>
                    k === key ? check.checked : preferences.columns.includes(k),
                );
            persist();
            render();
        });
    }
    toolbar.append(columnMenu);
    const modal = node("dialog", null, "pc-dialog");
    const modalTitle = node("h2");
    modalTitle.id = "catalog-dialog-title";
    modal.setAttribute("aria-labelledby", modalTitle.id);
    const close = action("Cerrar", () => modal.close(), modal);
    const modalBody = node("div");
    modal.prepend(modalTitle);
    modal.append(modalBody);
    host.append(modal);
    modal.addEventListener("cancel", (e) => {
        if (working || pending) e.preventDefault();
    });
    function open(title) {
        modal.classList.remove('pc-stock-dialog');
        modalTitle.textContent = title;
        modalBody.replaceChildren();
        modal.showModal();
    }
    const editLink = (row, section, text, parent) => {
        const a = node("a", text, "pc-button");
        a.href = `/settings/products/${row.id}/edit?section=${section}`;
        parent.append(a);
        return a;
    };
    function showName(row) {
        open("Nombre completo");
        modalBody.append(
            node("p", row.name, "pc-full-name"),
            node("p", "SKU: " + (row.sku || "Sin configurar")),
        );
    }
    function showMenu(row) {
        open("Acciones del producto");
        if (canManage)
            for (const [section, text] of [
                ["general", "Información general"],
                ["presentations", "Presentaciones"],
                ["prices", "Precios"],
                ["classification", "Clasificación y familias"],
                ["search", "Alias y búsqueda"],
                ["inventory", "Inventario"],
                ["advanced", "Configuración avanzada"],
                ["history", "Historial de cambios"],
            ])
                if (section !== "prices" || canPrices)
                    editLink(row, section, text, modalBody);
        action(
            "Consultar detalle",
            () => {
                modal.close();
                onDetail(row.id);
            },
            modalBody,
        );
    }
    let bulkReturnFocus = null;
    selectionBar.setAttribute("role", "region");
    selectionBar.setAttribute(
        "aria-label",
        "Acciones de los productos seleccionados",
    );
    modal.addEventListener("close", () => {
        if (bulkReturnFocus) {
            const target = selectionBar.querySelector(
                `[data-bulk-menu="${bulkReturnFocus}"] summary`,
            );
            (target && !selectionBar.hidden
                ? target
                : tableHost.querySelector("thead input") || search
            ).focus();
            bulkReturnFocus = null;
        }
    });
    function refreshSelection() {
        selectionBar.hidden = !selected.size;
        selectionBar.replaceChildren();
        if (!selected.size) return;
        const overview = node("div", null, "pc-selection-overview"),
            count = node(
                "strong",
                `${selected.size} ${selected.size === 1 ? "producto seleccionado" : "productos seleccionados"}`,
            );
        count.setAttribute("aria-live", "polite");
        overview.append(count);
        const otherPages = [...selected.keys()].some(
            (id) => !page?.data.some((row) => row.id === id),
        );
        const note = node(
            "small",
            otherPages
                ? "Incluye productos de otras páginas · Máximo 200"
                : "Máximo 200 productos por operación",
        );
        overview.append(note);
        const clear = action(
            "Limpiar selección",
            () => {
                selected.clear();
                render();
                tableHost.querySelector("thead input")?.focus();
            },
            overview,
            "pc-selection-clear",
        );
        clear.disabled = loading || !!pending;
        selectionBar.append(overview);
        const actions = node("div", null, "pc-selection-actions");
        selectionBar.append(actions);
        const menu = (key, title, items) => {
            const details = node("details", null, "pc-menu pc-bulk-menu");
            details.dataset.bulkMenu = key;
            const summary = node("summary", title);
            summary.setAttribute(
                "aria-label",
                title + " de los productos seleccionados",
            );
            details.append(summary);
            const panel = node("div", null, "pc-popover pc-bulk-popover");
            details.append(panel);
            for (const [kind, text, help] of items) {
                const button = action(
                    "",
                    () => {
                        details.open = false;
                        if (["labels", "export"].includes(kind))
                            return download(kind);
                        bulkReturnFocus = key;
                        if(kind.startsWith('stock_')) return stockBatchDialog(kind.slice(6),text);
                        bulkDialog(kind, text);
                    },
                    panel,
                );
                button.dataset.bulkAction = kind;
                button.append(node("strong", text), node("small", help));
                button.disabled = loading || !!pending;
            }
            details.addEventListener("toggle", () => {
                if (details.open) {
                    for (const other of host.querySelectorAll(".pc-menu"))
                        if (other !== details) other.open = false;
                    queueOverflow();
                }
            });
            actions.append(details);
        };
        if (canManage) {
            if(canStock){
                const actions=[['stock_enable','Activar control de inventario','Sin cambiar cantidades ni otros atributos']];
                if(permissions.has('inventory.adjust')||permissions.has('inventory.entries.record'))actions.push(['stock_receipt','Recibir mercancía','Sumar las cantidades recibidas por presentación']);
                if(permissions.has('inventory.adjust')||permissions.has('inventory.quantities.change'))actions.push(['stock_count','Conteo físico','Calcular diferencias contra lo que contaste']);
                menu('stock','Inventario',actions);
            }
            menu("classification", "Clasificar", [
                [
                    "family",
                    "Asignar familias",
                    "Agregar conservando las familias actuales",
                ],
                [
                    "family_remove",
                    "Quitar familias",
                    "Retirar únicamente las que indiques",
                ],
                [
                    "sales_group",
                    "Asignar grupo de venta",
                    "Juguetería, eventos o sin clasificar",
                ],
            ]);
            menu("state", "Estado del producto", [
                [
                    "activate",
                    "Activar productos",
                    "Habilitar su uso en el sistema",
                ],
                [
                    "deactivate",
                    "Desactivar productos",
                    "Deshabilitar nuevas operaciones",
                ],
            ]);
            if (canPublish)
                menu("publication", "Catálogo público", [
                    [
                        "publish",
                        "Publicar en catálogo",
                        "Mostrar información y precio público",
                    ],
                    [
                        "unpublish",
                        "Retirar del catálogo",
                        "Ocultar sin desactivar en el sistema",
                    ],
                ]);
            menu("download", "Descargar", [
                [
                    "labels",
                    "Etiquetas de barras",
                    "Generar etiquetas de la selección",
                ],
                [
                    "export",
                    "Exportar selección",
                    "Descargar los productos seleccionados",
                ],
            ]);
        }
        queueOverflow();
    }
    function download(kind) {
        const f = node("form");
        f.method = "POST";
        f.action = base + "/products/admin-table/" + kind;
        f.target = "_blank";
        f.rel = "noopener";
        for (const [name, value] of [
            ["_token", csrf],
            ...[...selected.keys()].map((id) => ["product_ids[]", id]),
        ]) {
            const i = node("input");
            i.type = "hidden";
            i.name = name;
            i.value = value;
            f.append(i);
        }
        document.body.append(f);
        f.submit();
        f.remove();
    }
    function stockBatchDialog(mode,title){
        open(title);
        modal.classList.add('pc-stock-dialog');
        catalogStockBatchDialog({body:modalBody,mode,roots:[...selected.keys()],locations:options.inventory_locations||[],api,
            onPending:request=>{pending=request;close.disabled=!!request;refreshSelection();},
            onSuccess:async result=>{selected.clear();modal.close();refreshSelection();status.textContent=result.updated+' referencias actualizadas. Puedes continuar vendiendo desde el POS.';try{await controller.run(query());}catch{status.textContent+=' Recarga el listado para ver las existencias actualizadas; la operación ya quedó registrada.';}}
        });
    }
    function bulkDialog(kind, title) {
        if (!selected.size || pending) return;
        open(title);
        modalBody.append(
            node(
                "p",
                `${selected.size} ${selected.size === 1 ? "producto seleccionado" : "productos seleccionados"}`,
                "pc-bulk-count",
            ),
        );
        const explanations = {
            activate:
                "Habilita su uso en el sistema. No los publica automáticamente en el catálogo público.",
            deactivate:
                "Deshabilita nuevas operaciones. Las ventas y el historial existentes se conservan.",
            publish:
                "Publica información y precio público. Las fotografías y descripciones sin autorización se mantienen ocultas. Se conservan las vigencias y los tipos ocultos; los productos regulados no admiten solicitudes de adquisición.",
            unpublish:
                "Oculta la selección del catálogo público. No desactiva los productos en el sistema.",
            family: "Agrega las familias que indiques y conserva las asignadas actualmente.",
            family_remove:
                "Quita únicamente las familias que indiques. Las demás relaciones se conservan.",
            sales_group:
                "Actualiza el grupo de venta de toda la selección. No cambia las familias, precios ni existencias.",
        };
        modalBody.append(node("p", explanations[kind]));
        const preview = node("ul", null, "pc-bulk-preview");
        preview.tabIndex = 0;
        preview.setAttribute(
            "aria-label",
            "Vista previa de productos seleccionados",
        );
        for (const row of [...selected.values()].slice(0, 5))
            preview.append(node("li", row.name));
        if (selected.size > 5)
            preview.append(node("li", `Y ${selected.size - 5} productos más.`));
        modalBody.append(preview);
        const f = node("form", null, "pc-bulk-form");
        modalBody.append(f);
        if (["family", "family_remove"].includes(kind)) {
            const fs = node("fieldset");
            fs.append(
                node(
                    "legend",
                    kind === "family"
                        ? "Familias que se agregarán (se conservan las actuales)"
                        : "Solo se quitarán las familias marcadas; las demás se conservan",
                ),
            );
            for (const family of options.families) {
                const i = node("input");
                i.type = "checkbox";
                i.name = "family_ids";
                i.value = family.id;
                const l = node("label", null, "pc-column-option");
                l.append(i, node("span", family.name));
                fs.append(l);
            }
            f.append(fs);
        }
        if (kind === "sales_group") {
            const s = node("select");
            s.name = "sales_group";
            for (const [id, name] of [
                ["", "Selecciona un grupo"],
                ...salesGroups,
            ]) {
                const o = node("option", name);
                o.value = id;
                s.append(o);
            }
            label("Grupo de venta para los seleccionados", s, f);
        }
        if (["publish", "unpublish"].includes(kind)) {
            const reference = node("textarea");
            reference.name = "authorization_reference";
            reference.required = true;
            reference.minLength = 5;
            reference.maxLength = 500;
            reference.rows = 2;
            reference.placeholder =
                "Ejemplo: Revisión de publicación para temporada 2026";
            label("Referencia de revisión o autorización", reference, f);
            const confirm = node("input");
            confirm.type = "checkbox";
            confirm.name = "publication_confirmed";
            confirm.required = true;
            const l = node("label", null, "pc-column-option");
            l.append(
                confirm,
                node(
                    "span",
                    kind === "publish"
                        ? "Revisé la selección y autorizo su publicación informativa."
                        : "Confirmo que deseo retirar esta selección del catálogo público.",
                ),
            );
            f.append(l);
        }
        const feedback = node("p");
        feedback.setAttribute("role", "alert");
        f.append(feedback);
        const verb =
            {
                activate: "Activar",
                deactivate: "Desactivar",
                publish: "Publicar",
                unpublish: "Retirar",
            }[kind] || "Aplicar a";
        const submit = node(
            "button",
            `${verb} ${selected.size} ${selected.size === 1 ? "producto" : "productos"}`,
            "pc-button pc-primary",
        );
        submit.type = "submit";
        f.append(submit);
        f.addEventListener("submit", async (e) => {
            e.preventDefault();
            if (working || pending) return;
            const body = {
                request_id: crypto.randomUUID(),
                action: kind,
                product_ids: [...selected.keys()],
                versions: Object.fromEntries(
                    [...selected].map(([id, r]) => [id, r.version]),
                ),
            };
            if (kind === "sales_group") {
                body.sales_group = f.elements.sales_group.value;
                if (!body.sales_group) {
                    feedback.textContent = "Selecciona un grupo de venta.";
                    return;
                }
            }
            if (["family", "family_remove"].includes(kind)) {
                body.family_ids = [...f.querySelectorAll("input:checked")].map(
                    (i) => Number(i.value),
                );
                if (!body.family_ids.length) {
                    feedback.textContent = "Selecciona al menos una familia.";
                    return;
                }
            }
            if (["publish", "unpublish"].includes(kind)) {
                body.authorization_reference =
                    f.elements.authorization_reference.value.trim();
                body.publication_confirmed =
                    f.elements.publication_confirmed.checked;
                if (
                    body.authorization_reference.length < 5 ||
                    !body.publication_confirmed
                ) {
                    feedback.textContent =
                        "Registra la revisión y confirma la acción antes de continuar.";
                    return;
                }
            }
            pending = structuredClone(body);
            await sendBulk(feedback, submit, f);
        });
    }
    async function sendBulk(feedback, submit, form) {
        if (working) return;
        working = true;
        close.disabled = true;
        submit.disabled = true;
        for (const i of form.querySelectorAll("input,select,textarea"))
            i.disabled = true;
        feedback.textContent = "Aplicando cambios…";
        try {
            const result = await api(
                "products/admin-table/bulk",
                "POST",
                pending,
            );
            pending = null;
            selected.clear();
            working = false;
            modal.close();
            await controller.run(query());
            try {
                await refreshOptions();
                const count = result.data.updated,
                    plural = count === 1 ? "" : "s";
                status.textContent = `${count} producto${plural} ${result.data.action === "publish" ? "publicado" + plural + " en el catálogo público" : result.data.action === "unpublish" ? "retirado" + plural + " del catálogo público" : "actualizado" + plural}.`;
            } catch (e) {
                options.summary = null;
                renderSummary();
                status.textContent =
                    `${result.data.updated} productos actualizados. No se pudieron actualizar los indicadores: ` +
                    e.message;
                action(
                    "Actualizar indicadores",
                    async () => {
                        await refreshOptions();
                        status.textContent = "Indicadores actualizados.";
                    },
                    status,
                );
            }
        } catch (e) {
            feedback.textContent = e.message;
            if (e.status >= 400 && e.status < 500) {
                pending = null;
                for (const i of form.querySelectorAll("input,select,textarea"))
                    i.disabled = false;
                submit.disabled = false;
            } else {
                feedback.textContent +=
                    " No hay confirmación. Reintenta la misma operación.";
                action(
                    "Reintentar misma operación",
                    () => sendBulk(feedback, submit, form),
                    form,
                );
            }
        } finally {
            working = false;
            close.disabled = !!pending;
            refreshSelection();
        }
    }
    const beforeUnload = (e) => {
        if (pending) {
            e.preventDefault();
            e.returnValue = "";
        }
    };
    window.addEventListener("beforeunload", beforeUnload);
    const query = () =>
        new URLSearchParams(
            Object.entries(filters).filter(([, v]) => v !== ""),
        ).toString();
    async function setFilter(key, value) {
        const restoreFocus = chips.contains(document.activeElement);
        filters[key] = value;
        filters.page = "1";
        selected.clear();
        if (key === "q") search.value = value;
        else if (filterControls.has(key)) filterControls.get(key).value = value;
        await controller.run(query());
        if (restoreFocus) (chips.querySelector("button") || search).focus();
    }
    function renderSummary() {
        indicators.hidden = !options.summary;
        if (!options.summary) return;
        if (!indicators.childElementCount)
            indicators.append(node("span", "Catálogo", "pc-indicator-label"));
        for (const [key, text, value] of [
            ["total", "Total", ""],
            ["active", "Activos", "1"],
            ["inactive", "Inactivos", "0"],
        ]) {
            let b = indicators.querySelector(
                "[data-catalog-indicator=" + key + "]",
            );
            if (!b) {
                b = action("", () => setFilter("active", value), indicators);
                b.dataset.catalogIndicator = key;
            }
            b.textContent = text + ": " + options.summary[key];
            b.setAttribute(
                "aria-pressed",
                String((filters.active || "") === value),
            );
            b.title = "Cantidad global, sin filtros. Filtrar estado: " + text;
        }
    }
    function renderChips() {
        chips.replaceChildren();
        for (const [key, text] of [
            ["q", "Búsqueda"],
            ["sales_group", "Grupo de venta"],
            ["family_id", "Familia"],
            ["active", "Estado"],
            ["price_state", "Precios"],
            ["presentation_state", "Presentaciones"],
            ["stock_state", "Inventario"],
        ]) {
            if (filters[key] === undefined || filters[key] === "") continue;
            const value =
                key === "q"
                    ? filters[key]
                    : filterControls.get(key)?.selectedOptions[0]
                          ?.textContent || filters[key];
            const b = action(
                text + ": " + value + " ×",
                () => setFilter(key, ""),
                chips,
                "pc-filter-chip",
            );
            b.setAttribute(
                "aria-label",
                "Quitar filtro " + text + ": " + value,
            );
        }
        chips.hidden = !chips.childElementCount;
        if (chips.childElementCount > 1)
            action(
                "Limpiar filtros",
                () => {
                    for (const key of [
                        "q",
                        "sales_group",
                        "family_id",
                        "active",
                        "price_state",
                        "presentation_state",
                        "stock_state",
                    ]) {
                        filters[key] = "";
                        if (key === "q") search.value = "";
                        else if (filterControls.has(key))
                            filterControls.get(key).value = "";
                    }
                    filters.page = "1";
                    selected.clear();
                    return controller.run(query());
                },
                chips,
            );
    }
    let footerResult = null,
        previousPageButton = null,
        nextPageButton = null;
    function renderFooter() {
        if (!footerResult) {
            pagination.replaceChildren(perPageLabel);
            footerResult = node("span");
            footerResult.setAttribute("role", "status");
            pagination.append(footerResult);
            previousPageButton = action(
                "Anterior",
                () => {
                    filters.page = String(page.current_page - 1);
                    return controller.run(query());
                },
                pagination,
            );
            nextPageButton = action(
                "Siguiente",
                () => {
                    filters.page = String(page.current_page + 1);
                    return controller.run(query());
                },
                pagination,
            );
        }
        const from =
                page.from ??
                (page.data.length
                    ? (page.current_page - 1) * Number(filters.per_page) + 1
                    : 0),
            to = page.to ?? (from ? from + page.data.length - 1 : 0);
        footerResult.textContent = `${from}–${to} de ${page.total} resultados · Página ${page.current_page} de ${page.last_page}`;
        previousPageButton.disabled = !page.prev_page_url || loading;
        nextPageButton.disabled = !page.next_page_url || loading;
    }
    let currentScroll = null,
        overflowFrame = null;
    const queueOverflow = () => {
        if (overflowFrame !== null) cancelAnimationFrame(overflowFrame);
        overflowFrame = requestAnimationFrame(() => {
            overflowFrame = null;
            updateOverflow();
        });
    };
    const scrollObserver = new ResizeObserver(queueOverflow);
    window.addEventListener("resize", queueOverflow);
    window.visualViewport?.addEventListener("resize", queueOverflow);
    function updateOverflow() {
        if (
            !currentScroll?.isConnected ||
            !currentScroll.getClientRects().length
        )
            return;
        // Keep the table height stable while the document scrolls. Reserve the
        // actual wrapped pager height instead of a fixed strip that fails at zoom.
        const documentTop = Math.max(
            0,
            currentScroll.getBoundingClientRect().top + window.scrollY,
        );
        const available =
            window.innerHeight - documentTop - pagination.getBoundingClientRect().height - 16;
        const minimum = Math.max(
            224,
            parseFloat(getComputedStyle(document.documentElement).fontSize) * 14,
        );
        const bounded =
            window.innerWidth >= 640 &&
            available >= minimum &&
            !(window.visualViewport?.scale > 1);
        const height = bounded ? `${Math.floor(available)}px` : "none";
        if (currentScroll.style.getPropertyValue("--pc-table-height") !== height)
            currentScroll.style.setProperty("--pc-table-height", height);
        const horizontal =
            currentScroll.scrollWidth > currentScroll.clientWidth + 1;
        const vertical =
            currentScroll.scrollHeight > currentScroll.clientHeight + 1;
        currentScroll.previousElementSibling.hidden = !horizontal;
        currentScroll.tabIndex = horizontal || vertical ? 0 : -1;
        currentScroll.setAttribute(
            "aria-label",
            "Tabla de productos" +
                (horizontal && vertical
                    ? "; desplázate para consultar todas las filas y columnas"
                    : horizontal
                      ? "; desplázate horizontalmente para consultar todas las columnas"
                      : vertical
                        ? "; desplázate verticalmente para consultar todas las filas"
                        : ""),
        );
    }
    function render() {
        if (!page) return;
        const sortFocus = tableHost.contains(document.activeElement)
            ? document.activeElement.dataset.sort
            : null;
        const scrollLeft = currentScroll?.scrollLeft || 0;
        scrollObserver.disconnect();
        renderSummary();
        renderChips();
        tableHost.replaceChildren();
        refreshSelection();
        renderFooter();
        if (!page.data.length) {
            tableHost.append(
                node(
                    "p",
                    "No hay productos que coincidan. Ajusta los filtros o la búsqueda.",
                    "pc-empty",
                ),
            );
            return;
        }
        tableHost.append(
            node(
                "p",
                "Desplázate horizontalmente para consultar todas las columnas.",
                "pc-scroll-hint",
            ),
        );
        const wrap = node("div", null, "pc-scroll");
        wrap.tabIndex = 0;
        wrap.setAttribute("role", "region");
        wrap.setAttribute(
            "aria-label",
            "Tabla de productos; desplázate horizontalmente para consultar todas las columnas",
        );
        const table = node("table");
        table.dataset.mobileCards = "off";
        const caption = node("caption", "Productos");
        caption.className = "sr-only";
        table.append(caption);
        wrap.append(table);
        tableHost.append(wrap);
        const cols = catalogColumns.filter(
            ([k]) =>
                preferences.columns.includes(k) &&
                (k !== "inventory" || canStock) &&
                (k !== "prices" || canPrices),
        );
        const weights = {
            product: 26,
            sales_group: 10,
            families: 9,
            presentations: 8,
            prices: 11,
            inventory: 11,
            state: 8,
            actions: 13,
        };
        const minimums = {
            product: 184,
            sales_group: 96,
            families: 104,
            presentations: 96,
            prices: 104,
            inventory: 112,
            state: 80,
            actions: 112,
        };
        table.style.minWidth =
            (44 + cols.reduce((n, [key]) => n + minimums[key], 0)) / 16 + "rem";
        const totalWeight = cols.reduce((n, [key]) => n + weights[key], 0),
            colgroup = node("colgroup"),
            selectionCol = node("col");
        selectionCol.style.width = "6%";
        colgroup.append(selectionCol);
        for (const [key] of cols) {
            const c = node("col");
            c.style.width = (94 * weights[key]) / totalWeight + "%";
            colgroup.append(c);
        }
        table.append(colgroup);
        const head = node("thead"),
            tr = node("tr");
        head.append(tr);
        table.append(head);
        const th = node("th");
        th.scope = "col";
        const all = node("input");
        all.type = "checkbox";
        all.setAttribute("aria-label", "Seleccionar productos de esta página");
        all.disabled = !canManage || loading;
        all.checked = page.data.every((r) => selected.has(r.id));
        all.indeterminate =
            !all.checked && page.data.some((r) => selected.has(r.id));
        all.addEventListener("change", () => {
            for (const row of page.data) {
                if (!all.checked) selected.delete(row.id);
                else if (selected.size < 200) selected.set(row.id, row);
            }
            render();
            tableHost.querySelector("thead input")?.focus();
        });
        const allHit = node("label", null, "pc-select-hit");
        allHit.append(all);
        th.append(allHit);
        tr.append(th);
        const sorts = {
            product: "name",
            sales_group: "sales_group",
            presentations: "presentations",
            prices: "prices",
            state: "active",
        };
        for (const [k, title] of cols) {
            const th = node("th");
            th.scope = "col";
            if (sorts[k]) {
                th.setAttribute(
                    "aria-sort",
                    filters.sort === sorts[k]
                        ? filters.direction === "asc"
                            ? "ascending"
                            : "descending"
                        : "none",
                );
                action(
                    title +
                        (filters.sort === sorts[k]
                            ? filters.direction === "asc"
                                ? " ↑"
                                : " ↓"
                            : ""),
                    () => {
                        filters.direction =
                            filters.sort === sorts[k] &&
                            filters.direction === "asc"
                                ? "desc"
                                : "asc";
                        filters.sort = sorts[k];
                        filters.page = "1";
                        return controller.run(query());
                    },
                    th,
                ).dataset.sort = sorts[k];
            } else th.textContent = title;
            tr.append(th);
        }
        const body = node("tbody");
        table.append(body);
        for (const row of page.data) {
            const tr = node("tr");
            tr.dataset.selected = String(selected.has(row.id));
            const td = node("td");
            const checkbox = node("input");
            checkbox.type = "checkbox";
            checkbox.checked = selected.has(row.id);
            checkbox.disabled = !canManage || loading;
            checkbox.setAttribute("aria-label", "Seleccionar " + row.name);
            checkbox.addEventListener("change", () => {
                if (checkbox.checked && selected.size >= 200) {
                    checkbox.checked = false;
                    status.textContent = "Máximo 200 productos por operación.";
                    return;
                }
                checkbox.checked
                    ? selected.set(row.id, row)
                    : selected.delete(row.id);
                tr.dataset.selected = String(checkbox.checked);
                refreshSelection();
                all.checked = page.data.every((r) => selected.has(r.id));
                all.indeterminate =
                    !all.checked && page.data.some((r) => selected.has(r.id));
            });
            const hit = node("label", null, "pc-select-hit");
            hit.append(checkbox);
            td.append(hit);
            tr.append(td);
            for (const [key] of cols) {
                const cell = node("td");
                tr.append(cell);
                if (key === "product") {
                    cell.className = "pc-product";
                    const media = node("div", null, "pc-identity");
                    const fallback = node(
                        "span",
                        "Sin foto",
                        "pc-photo pc-photo-fallback",
                    );
                    media.append(fallback);
                    if (row.image_url) {
                        const img = node("img", null, "pc-photo");
                        img.src = row.image_url;
                        img.alt = "";
                        img.loading = "lazy";
                        img.addEventListener(
                            "load",
                            () => (fallback.hidden = true),
                        );
                        img.addEventListener("error", () => img.remove());
                        media.append(img);
                    }
                    const text = node("div", null, "pc-product-text");
                    const open = action(
                        "",
                        () => showName(row),
                        text,
                        "pc-product-open",
                    );
                    open.title = row.name;
                    open.dataset.productName = String(row.id);
                    open.setAttribute(
                        "aria-label",
                        "Consultar nombre completo: " + row.name,
                    );
                    open.append(
                        node("span", row.name, "pc-name"),
                        node(
                            "span",
                            "SKU: " + (row.sku || "Pendiente"),
                            "pc-sku",
                        ),
                    );
                    if (canManage && !String(row.sku ?? '').trim()) {
                        const operation = skuGenerator.state(row.id);
                        const generate = action(operation?.busy ? 'Generando…' : operation ? 'Reintentar SKU' : 'Generar SKU', () => generateRowSku(row, generate), text, 'pc-generate-sku');
                        generate.dataset.generateSku = String(row.id);
                        generate.setAttribute('aria-label', 'Generar SKU para '+row.name);
                        generate.disabled = loading || working || !!pending || !!operation?.busy;
                    }
                    if (canManage && row.presentation_count === 0) {
                        const operation = presentationCreator.state(row.id);
                        const create = action(operation?.busy ? 'Creando…' : operation ? 'Reintentar presentación pza' : 'Crear presentación pza', () => createRowPresentation(row, create), text, 'pc-create-presentation');
                        create.dataset.basicPresentation = String(row.id);
                        create.setAttribute('aria-label', 'Crear presentación pza para '+row.name);
                        create.disabled = loading || working || !!pending || !!operation?.busy;
                    }
                    media.append(text);
                    cell.append(media);
                } else if (key === "sales_group")
                    cell.textContent =
                        salesGroups.find(
                            ([value]) => value === row.sales_group,
                        )?.[1] || "Sin clasificar";
                else if (key === "families") {
                    if (!row.families.length) {
                        cell.textContent = "—";
                        cell.classList.add("pc-missing");
                        cell.setAttribute(
                            "aria-label",
                            "Sin familias asignadas",
                        );
                    } else if (row.families.length > 2) {
                        const b = action(
                            row.families[0].name +
                                " +" +
                                (row.families.length - 1),
                            () => {
                                open("Familias del producto");
                                modalBody.append(
                                    node(
                                        "p",
                                        row.families
                                            .map((f) => f.name)
                                            .join(" · "),
                                    ),
                                );
                            },
                            cell,
                            "pc-clamp",
                        );
                        b.setAttribute(
                            "aria-label",
                            "Consultar " +
                                row.families.length +
                                " familias del producto",
                        );
                    } else
                        cell.append(
                            node(
                                "span",
                                row.families.map((f) => f.name).join(" · "),
                                "pc-clamp",
                            ),
                        );
                } else if (key === "presentations") {
                    const text = row.presentation_count
                        ? `${row.presentation_count}`
                        : "0";
                    if (canManage)
                        editLink(row, "presentations", text, cell).setAttribute(
                            "aria-label",
                            text + " presentaciones registradas",
                        );
                    else cell.textContent = text;
                } else if (key === "prices") {
                    const text = !row.price_applicable
                        ? "No aplica · no vendible"
                        : ({
                              complete: "Completos",
                              partial: "Parciales",
                              unconfigured: "Sin configurar",
                          }[row.price_state] || "Sin permiso") +
                          (row.zero_prices
                              ? " · " + row.zero_prices + " en cero"
                              : "");
                    if (canManage) editLink(row, "prices", text, cell);
                    else cell.textContent = text;
                } else if (key === "inventory") {
                    if (row.inventory === null)
                        cell.textContent = "Restringido";
                    else if (!row.inventory.length) {
                        cell.textContent = "—";
                        cell.setAttribute(
                            "aria-label",
                            "Sin referencias de inventario",
                        );
                        cell.classList.add("pc-missing");
                    } else if (row.inventory.length === 1)
                        cell.textContent = stockLabel(row.inventory[0]);
                    else {
                        const details = node("details");
                        details.append(
                            node(
                                "summary",
                                row.inventory.length + " referencias físicas",
                            ),
                        );
                        for (const s of row.inventory)
                            details.append(
                                node(
                                    "p",
                                    (s.sku || "Sin SKU") + ": " + stockLabel(s),
                                ),
                            );
                        cell.append(details);
                    }
                } else if (key === "state") {
                    const s = node(
                        "span",
                        row.active ? "Activo" : "Inactivo",
                        "pc-state",
                    );
                    s.dataset.active = String(row.active);
                    cell.append(s);
                    const publication = node(
                        "small",
                        row.publication_state === "published"
                            ? row.public_visible
                                ? "Público: publicado"
                                : "Público: oculto por vigencia o configuración"
                            : "Público: no publicado",
                        "pc-publication-state",
                    );
                    cell.append(publication);
                } else if (key === "actions") {
                    const actions = node("div", null, "pc-row-actions");
                    if (canManage) editLink(row, "general", "Editar", actions);
                    action("Más", () => showMenu(row), actions).setAttribute(
                        "aria-label",
                        "Más acciones de " + row.name,
                    );
                    cell.append(actions);
                }
            }
            body.append(tr);
        }
        currentScroll = wrap;
        wrap.scrollLeft = scrollLeft;
        scrollObserver.observe(wrap);
        scrollObserver.observe(pagination);
        queueOverflow();
        if (sortFocus)
            tableHost.querySelector('[data-sort="' + sortFocus + '"]')?.focus();
    }
    const controller = createLiveSearch({
        request: (q) => api("products/admin-table?" + q),
        apply: (data) => {
            page = data;
            loading = false;
            render();
            status.textContent = "";
        },
        busy: (value) => {
            loading = value;
            host.setAttribute("aria-busy", String(value));
            if (value) {
                status.textContent = "Cargando productos…";
                for (const control of tableHost.querySelectorAll(
                    "button,input",
                ))
                    control.disabled = true;
                for (const b of pagination.querySelectorAll("button"))
                    b.disabled = true;
            } else if (page) render();
            refreshSelection();
        },
        error: (e) => {
            status.textContent = "No se pudo actualizar la tabla: " + e.message;
            action(
                "Reintentar consulta",
                () => controller.run(query()),
                status,
            );
            onError(e);
        },
    });
    search.addEventListener("input", () => {
        filters.q = search.value.trim();
        filters.page = "1";
        selected.clear();
        controller.schedule(query());
    });
    search.addEventListener("keydown", (e) => {
        if (e.key === "Enter") {
            e.preventDefault();
            void controller.run(query() + "&record_miss=1");
        }
    });
    const menus = () => [
        filterDetails,
        columnMenu,
        ...selectionBar.querySelectorAll("details"),
    ];
    const outside = (e) => {
        for (const menu of menus())
            if (!menu.contains(e.target)) menu.open = false;
    };
    const escape = (e) => {
        if (e.key === "Escape") {
            const menu = menus().find((m) => m.open);
            if (menu) {
                menu.open = false;
                menu.querySelector("summary").focus();
                e.preventDefault();
            }
        }
    };
    document.addEventListener("pointerdown", outside);
    host.addEventListener("keydown", escape);
    for (const menu of [filterDetails, columnMenu])
        menu.addEventListener("toggle", () => {
            if (menu.open)
                for (const other of menus())
                    if (other !== menu) other.open = false;
        });

    async function refreshOptions() {
        options = (await api("products/admin-table/options")).data;
        const value = familyFilter.value;
        familyFilter.replaceChildren();
        for (const f of [{ id: "", name: "Todas" }, ...options.families]) {
            const o = node(
                "option",
                f.name + (f.active === false ? " (inactiva)" : ""),
            );
            o.value = f.id;
            familyFilter.append(o);
        }
        familyFilter.value = value;
        renderSummary();
    }
    await controller.run(query());
    return {
        refreshOptions,
        async refresh() {
            await refreshOptions();
            await controller.run(query());
        },
        dispose() {
            if (overflowFrame !== null) cancelAnimationFrame(overflowFrame);
            scrollObserver.disconnect();
            window.removeEventListener("resize", queueOverflow);
            window.visualViewport?.removeEventListener("resize", queueOverflow);
            document.removeEventListener("pointerdown", outside);
            host.removeEventListener("keydown", escape);
            controller.dispose();
            window.removeEventListener("beforeunload", beforeUnload);
            modal.remove();
        },
        selected,
    };
}

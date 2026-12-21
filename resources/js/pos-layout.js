// Presentation only: these calculations never touch prices, quantities or payment state.
export function posCatalogColumns({
    width,
    density = "normal",
    textScale = 1,
    columns = 0,
}) {
    if (density === "list") return 1;
    const gap = density === "compact" ? 10 : 14;
    const minimum =
        ({ compact: 170, normal: 200, accessible: 290 }[density] || 200) *
        Math.max(1, textScale);
    const cap = Math.max(
        1,
        Math.min(6, Math.floor((Math.max(0, width) + gap) / (minimum + gap))),
    );
    return Math.max(1, Math.min(Number(columns) || cap, cap));
}
export function watchCatalogWidth(element, changed) {
    if (!element) return () => {};
    let frame = null,
        disposed = false,
        lastWidth = -1,
        lastScale = -1;
    const update = () => {
        frame = null;
        if (disposed) return;
        const width = element.getBoundingClientRect().width;
        const scale =
            parseFloat(getComputedStyle(document.documentElement).fontSize) /
            16;
        if (Math.abs(width - lastWidth) < 0.5 && scale === lastScale) return;
        lastWidth = width;
        lastScale = scale;
        changed(width, scale);
    };
    // Applying reactive columns inside ResizeObserver delivery can resize the
    // observed grid again. Batch the write into the following animation frame.
    const schedule = () => {
        if (!disposed && frame === null) frame = requestAnimationFrame(update);
    };
    const observer = new ResizeObserver(schedule);
    observer.observe(element);
    observer.observe(document.documentElement);
    schedule();
    return () => {
        disposed = true;
        observer.disconnect();
        if (frame !== null) cancelAnimationFrame(frame);
    };
}

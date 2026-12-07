export function inventoryStockValue(row, key) {
    if (['physical_stock', 'available_stock'].includes(key)) {
        if (row.stock_registration === 'unknown') return 'Sin registro';
        if (row.stock_registration === 'partial') return `Parcial: ${row[key] ?? 0}`;
    }
    return row[key] ?? 0;
}

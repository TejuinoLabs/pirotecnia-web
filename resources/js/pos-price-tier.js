// Selection keys identify UI options; only the canonical rate belongs in price_tier.
export function posPriceTier(row) {
    const value = row.price_tier || row.key || 'unit';
    const match = /^presentation:([1-9]\d*):(unit|package|wholesale_package|distributor)$/.exec(value);
    return match && String(row.presentation_id) === match[1] ? match[2] : value;
}

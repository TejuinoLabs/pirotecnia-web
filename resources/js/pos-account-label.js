// Presentation only: account numbers remain stable identifiers for history and shortcuts.
export function accountDisplayName(account = {}) {
    const customer = String(account.customer_name || '').trim();
    if (customer && !/^(?:venta al p[uú]blico|p[uú]blico general)$/iu.test(customer)) return customer;
    const alias = String(account.alias || '').trim();
    return 'Cuenta ' + String(account.number || '…').padStart(2, '0') + (alias ? ' · ' + alias : '');
}

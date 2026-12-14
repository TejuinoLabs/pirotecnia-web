/** Transport is injected. This module never imports a cart/order/payment service. */
export class ProductResolver {
    constructor(lookup) { this.lookup = lookup; }
    async resolve(code, signal, format = 'exact') {
        if (typeof code !== 'string' || !code.length || code.length > 255 || /[\u0000-\u001f]/.test(code)) throw new Error('El código debe ser texto de 1 a 255 caracteres, sin caracteres de control.');
        const result = await this.lookup(code, signal, format);
        if (result.status === 'recognized' && (!result.identity || typeof result.product?.sku !== 'string' || typeof result.product?.name !== 'string')) throw new Error('La respuesta de identificación está incompleta.');
        return result;
    }
}

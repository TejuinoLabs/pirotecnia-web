// Lazy-loaded only after opening the scanner. The WASM binary is bundled by Vite, never fetched from a CDN.
import {prepareZXingModule, readBarcodes} from 'zxing-wasm/reader';
import wasmUrl from 'zxing-wasm/reader/zxing_reader.wasm?url';

const moduleOptions = {overrides: {locateFile: (path, prefix) => path.endsWith('.wasm') ? wasmUrl : prefix + path}, fireImmediately: true};

let retryInitialization = false;

export async function javascriptDecoder() {
    try {
        await prepareZXingModule({...moduleOptions, ...(retryInitialization ? {equalityFn: () => false} : {})});
        retryInitialization = false;
    } catch {
        retryInitialization = true;
        const error = new Error('No se pudo cargar el lector local.'); error.name = 'DecoderLoadError'; throw error;
    }
    const formats = new Map();
    return {
        formatFor: code => formats.get(code) || '',
        name: 'ZXing-C++',
        async detectCandidates(canvas) {
            const image = canvas.getContext('2d', {willReadFrequently: true}).getImageData(0, 0, canvas.width, canvas.height);
            const results = await readBarcodes(image, {
                formats: ['QRCode', 'Code39', 'Code128', 'EAN13', 'EAN8', 'UPCA', 'UPCE', 'DataMatrix'],
                textMode: 'Plain', returnErrors: false, maxNumberOfSymbols: 2,
            });
            formats.clear();
            return results.filter(result => result.isValid).map(result => {
                let text = result.text;
                // ZXing-C++ exposes UPC-E's compact digits in metadata; its text is expanded EAN-13.
                if (result.format === 'UPCE') {
                    try { const compact = JSON.parse(result.extra || '{}').UPCE; if (/^[0-9]{8}$/.test(compact)) text = compact; } catch { /* Invalid metadata cannot navigate or execute anything. */ }
                }
                formats.set(text, {EAN13: 'ean_13', UPCA: 'upc_a', UPCE: 'upc_e'}[result.format] || 'exact');
                return {code: text, format: formats.get(text), symbology: result.format === 'QRCode' ? 'qr_code' : result.format, points: Object.values(result.position)};
            });
        },
        async detect(canvas) { return (await this.detectCandidates(canvas)).map(result => result.code); },
    };
}

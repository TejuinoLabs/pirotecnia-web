// This entire module (including ZXing) is lazy-loaded after the user opens the camera.
import {BrowserMultiFormatReader} from '@zxing/browser';
import {BarcodeFormat, DecodeHintType, NotFoundException, ChecksumException, FormatException} from '@zxing/library';

export function javascriptDecoder() {
    const hints = new Map([[DecodeHintType.POSSIBLE_FORMATS, [BarcodeFormat.CODE_39, BarcodeFormat.CODE_128, BarcodeFormat.EAN_13, BarcodeFormat.EAN_8, BarcodeFormat.QR_CODE]]]);
    const reader = new BrowserMultiFormatReader(hints);
    return {
        name: 'ZXing',
        async detect(canvas) {
            try { return [reader.decodeFromCanvas(canvas).getText()]; }
            catch (error) {
                if (error instanceof NotFoundException || error instanceof ChecksumException || error instanceof FormatException) return [];
                throw error;
            }
        },
    };
}

"""Test-only dependencies: pymupdf, numpy, zxing-cpp. Never accesses application data."""
import json, sys
from pathlib import Path
import pymupdf as fitz
import numpy as np
import zxingcpp

root = Path(sys.argv[1] if len(sys.argv) > 1 else '/private/tmp/psr-qr-render')
plans = json.loads((root / 'plans.json').read_text())
results = []
for name, plan in plans.items():
    c, layout = plan['configuration'], plan['layout']
    pdf = fitz.open(root / f'{name}.pdf')
    vector = fitz.open(root / f'{name}.svg')
    preview = fitz.open(stream=vector.convert_to_pdf(), filetype='pdf')
    for source, document in [('pdf', pdf), ('svg', preview)]:
        assert abs(document[0].rect.width / 72 * 25.4 - layout['paper_width']) < .01
        assert abs(document[0].rect.height / 72 * 25.4 - layout['paper_height']) < .01
        for dpi in [203, 300, 600]:
            for cell in plan['cells']:
                x = cell['x']
                y = cell['y'] + (layout['guide_height'] if c['mode'] == 'external' else 0)
                rect = fitz.Rect(x, y, x+c['label_width'], y+c['label_height']) * (72/25.4)
                pix = document[cell['page']].get_pixmap(clip=rect, dpi=dpi, alpha=False)
                pixels = np.frombuffer(pix.samples, dtype=np.uint8).reshape(pix.height, pix.width, 3)
                kind = zxingcpp.BarcodeFormat.QRCode if cell['format'] == 'qr' else zxingcpp.BarcodeFormat.Code128
                code = zxingcpp.read_barcode(pixels, formats=kind)
                assert code and code.text == cell['code'], (name, source, dpi, cell, code)
                if name.startswith('qr-'):
                    # A version-1 numeric symbol occupies 21 modules + 4 quiet modules on each side.
                    zone = int(c['qr_size'] / 29 * 4 * dpi / 25.4) - 1
                    for edge in [pixels[:zone], pixels[-zone:], pixels[:, :zone], pixels[:, -zone:]]:
                        assert edge.min() > 245, (name, source, dpi, 'quiet zone contaminated')
            results.append({'label': name, 'source': source, 'dpi': dpi, 'decoded': len(plan['cells']), 'physical_mm': True, 'sku_exact': True})
    pdf[0].get_pixmap(dpi=100, alpha=False).save(root / f'{name}-pdf.png')
(root / 'validation.json').write_text(json.dumps(results, indent=2))
print(f'{len(results)} combinaciones de PDF/SVG y DPI válidas; SKU exacto y zona libre conservados.')

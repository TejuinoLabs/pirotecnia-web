"""Synthetic standards fixtures. Test-only dependency: zxing-cpp."""
from pathlib import Path
import zxingcpp as z

root = Path(__file__).resolve().parents[1] / 'Fixtures' / 'barcodes'
for name, kind, value in [
    ('datamatrix', z.BarcodeFormat.DataMatrix, '0523480123'),
    ('ean13', z.BarcodeFormat.EAN13, '5901234123457'),
    ('ean8', z.BarcodeFormat.EAN8, '96385074'),
    ('upca', z.BarcodeFormat.UPCA, '012345678905'),
    ('upce', z.BarcodeFormat.UPCE, '01234565'),
]:
    symbol = z.create_barcode(value, kind)
    (root / f'{name}.svg').write_text(z.write_barcode_to_svg(symbol))

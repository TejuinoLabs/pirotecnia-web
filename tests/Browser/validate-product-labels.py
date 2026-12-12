# Test-only dependencies: pymupdf, numpy, zxing-cpp. Render fixtures first.
import pymupdf as fitz, json, numpy as np, zxingcpp
from pathlib import Path
p=Path('docs/implementacion/M07-etiquetas/evidencia'); plans=json.loads((p/'planos.json').read_text()); out=[]
for mode,plan in plans.items():
 doc=fitz.open(p/(mode+'.pdf')); c=plan['configuration']; l=plan['layout']; expected=[code for code in plan['codes'] for _ in range(plan['copies'])]
 assert len(doc)==l['pages']
 for dpi in [203,300]:
  for n,code in enumerate(expected):
   page=n//l['labels_per_page']; slot=n%l['labels_per_page']; x=c['margin_left']+(slot%l['columns'])*(c['label_width']+c['gap_x']); y=c['margin_top']+(slot//l['columns'])*(l['cell_height']+c['gap_y'])+(l['guide_height'] if c['mode']=='external' else 0)
   rect=fitz.Rect(x,y,x+c['label_width'],y+c['label_height'])* (72/25.4)
   pix=doc[page].get_pixmap(clip=rect,dpi=dpi,alpha=False)
   arr=np.frombuffer(pix.samples,dtype=np.uint8).reshape(pix.height,pix.width,3)
   result=zxingcpp.read_barcode(arr,formats=zxingcpp.BarcodeFormat.Code39)
   assert result and result.text==code,(mode,dpi,n,code,result)
  out.append({'mode':mode,'dpi':dpi,'decoded':len(expected),'pages':len(doc),'exact_codes':True})
 doc[0].get_pixmap(dpi=120,alpha=False).save(p/(mode+'-pdf.png'))
 text=''.join(page.get_text() for page in doc)
 assert ('Cañón Bebé' in text)==(c['mode']!='barcode'),(mode,text[:150])
(p/'validacion-lectura.json').write_text(json.dumps(out,indent=2))
print(out)

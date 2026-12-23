import assert from 'node:assert/strict';
import { mkdtemp, writeFile, rm } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { promisify } from 'node:util';
import { execFile } from 'node:child_process';

// Separate fixture: preserves the modal regression suite and uses no backend.
const directory = await mkdtemp(join(tmpdir(), 'psr-form-errors-'));
try {
    const fixture = join(directory, 'form.html');
    const moduleUrl = new URL('../../resources/js/public-form-feedback.js', import.meta.url).href;
    await writeFile(fixture, `<!doctype html><form id="form">
        <label>Nombre<input name="name" value="María" aria-describedby="help"></label><span id="help">Tu nombre</span>
        <details><summary>Opcional</summary><label>Invitados<input name="guests"></label></details>
        <label>Fotos<input type="file" name="photos[]"></label></form><output id="result">PENDING</output>
        <script type="module">
        import {showFormErrors} from '${moduleUrl}';
        const check=(value,message)=>{if(!value)throw Error(message)};
        try {
            showFormErrors(form,{guests:['Revisa los invitados.'],name:['<img src=x onerror=alert(1)>'],photos:['Formato no admitido.']});
            check(document.activeElement.name==='guests','Primer error enfocado');
            check(document.querySelector('details').open,'Sección opcional abierta');
            check(form.elements.name.value==='María','Captura conservada');
            check(document.querySelectorAll('[aria-invalid=true]').length===3,'Campos asociados');
            check(!document.querySelector('[data-field-feedback] img'),'Mensaje escapado');
            check(form.elements.name.getAttribute('aria-describedby').startsWith('help '),'Ayuda conservada');
            showFormErrors(form);
            check(form.elements.name.getAttribute('aria-describedby')==='help','Ayuda tras reintento');
            check(!document.querySelector('[aria-invalid=true]'),'Estado limpio');
            check(!document.querySelector('[data-field-feedback]'),'Mensajes limpios');
            result.textContent='PASS';
        } catch(error) {result.textContent='FAIL: '+error.message;}
        </script>`);
    const { stdout } = await promisify(execFile)(process.env.CHROME_BIN || '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome', [
        '--headless', '--no-first-run', '--no-default-browser-check', '--disable-background-networking',
        '--allow-file-access-from-files', `--user-data-dir=${join(directory, 'profile')}`,
        '--virtual-time-budget=1000', '--dump-dom', `file://${fixture}`,
    ], { timeout: 20000, maxBuffer: 1024 * 1024 });
    assert.match(stdout, /<output id="result">PASS<\/output>/);
    console.log('PASS: nine public form feedback checks in Chrome; no network or business data');
} finally {
    await rm(directory, { recursive: true, force: true, maxRetries: 10, retryDelay: 100 });
}

import { spawn } from 'node:child_process';
import { mkdtemp, rm, writeFile } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join } from 'node:path';

const profile = await mkdtemp(join(tmpdir(), 'pirotecnia-rules-'));
const chrome = process.env.CHROME_BIN || '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome';
const browser = spawn(chrome, ['--headless', '--disable-gpu', '--disable-background-networking', '--allow-file-access-from-files', '--remote-debugging-port=0', `--user-data-dir=${profile}`, 'about:blank']);
let socket;
try {
    const endpoint = await new Promise((resolve, reject) => {
        let log = '';
        const timer = setTimeout(() => reject(new Error('Chrome no inició en 10 segundos.')), 10000);
        browser.stderr.on('data', chunk => { log += chunk; const match = log.match(/DevTools listening on (ws:\/\/[^\s]+)/); if (match) { clearTimeout(timer); resolve(match[1]); } });
        browser.on('error', reject);
        browser.on('exit', code => { clearTimeout(timer); reject(new Error(`Chrome terminó antes de iniciar (${code}).`)); });
    });
    socket = new WebSocket(endpoint);
    await new Promise((resolve, reject) => { socket.addEventListener('open', resolve); socket.addEventListener('error', reject); });
    let sequence = 0;
    const pending = new Map();
    socket.addEventListener('message', event => {
        const message = JSON.parse(event.data);
        if (pending.has(message.id)) { const { resolve, reject } = pending.get(message.id); pending.delete(message.id); message.error ? reject(new Error(message.error.message)) : resolve(message.result); }
    });
    const command = (method, params = {}, sessionId) => new Promise((resolve, reject) => {
        const id = ++sequence; pending.set(id, { resolve, reject }); socket.send(JSON.stringify({ id, method, params, ...(sessionId ? { sessionId } : {}) }));
    });
    const { targetId } = await command('Target.createTarget', { url: new URL(process.argv[2] || './inventory-constraints.html', import.meta.url).href });
    const { sessionId } = await command('Target.attachToTarget', { targetId, flatten: true });
    const viewport = /^(\d+)x(\d+)$/.exec(process.argv[3] || '');
    if (viewport) await command('Emulation.setDeviceMetricsOverride', {width: Number(viewport[1]), height: Number(viewport[2]), deviceScaleFactor: 1, mobile: false}, sessionId);
    if (process.argv[3] === 'mobile') await command('Emulation.setDeviceMetricsOverride', { width: 390, height: 844, deviceScaleFactor: 1, mobile: true }, sessionId);
    const deadline = Date.now() + 15000;
    let result = '';
    while (Date.now() < deadline) {
        const response = await command('Runtime.evaluate', { expression: 'document.getElementById("result")?.textContent', returnByValue: true }, sessionId);
        result = response.result.value || '';
        if (result.startsWith('FAIL') || result.startsWith('PASS')) break;
        await new Promise(resolve => setTimeout(resolve, 100));
    }
    if (!result.startsWith('PASS')) throw new Error(result || 'La prueba de navegador no terminó.');
    if (process.argv[4]) {
        const screenshot = await command('Page.captureScreenshot', { format: 'png', captureBeyondViewport: true }, sessionId);
        await writeFile(process.argv[4], Buffer.from(screenshot.data, 'base64'));
    }
    console.log(result);
} finally {
    socket?.close(); browser.kill('SIGTERM');
    await new Promise(resolve => { if (browser.exitCode !== null) resolve(); else { browser.once('exit', resolve); setTimeout(resolve, 3000); } });
    await rm(profile, { recursive: true, force: true, maxRetries: 5, retryDelay: 200 });
}

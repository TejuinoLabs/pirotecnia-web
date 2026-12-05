import { spawn } from 'node:child_process';
import { mkdir } from 'node:fs/promises';

const output = process.argv[2] || '/tmp/psr-pos-redesign-after';
const viewports = ['1920x1080', '1440x900', '1366x768', '1194x834', '1024x768', '834x1194', '390x844'];
await mkdir(output, { recursive: true });
for (const viewport of viewports) {
    for (const mode of ['standard', 'accessible', 'xl']) {
        const result = await new Promise((resolve, reject) => {
            let outputText = '';
            const child = spawn(process.execPath, [
                'tests/Browser/run-inventory-constraints.mjs',
                `./cashier-accessibility.html?mode=${mode}`,
                viewport,
                `${output}/${viewport}-${mode}.png`,
            ], { stdio: ['ignore', 'pipe', 'pipe'] });
            child.stdout.on('data', chunk => { outputText += chunk; });
            child.stderr.on('data', chunk => { outputText += chunk; });
            child.on('error', reject);
            child.on('exit', code => code === 0
                ? resolve(outputText.trim())
                : reject(new Error(`${viewport} ${mode}: ${outputText}`)));
        });
        console.log(viewport, mode, result);
    }
}

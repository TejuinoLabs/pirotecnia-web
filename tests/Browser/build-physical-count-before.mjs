import {build} from 'esbuild';
import {resolve,basename,dirname} from 'node:path';
const directory=resolve('tests/Browser/fixtures/physical-count-before');
await build({entryPoints:[directory+'/inventory-panel.js'],bundle:true,loader:{'.wasm':'file'},format:'esm',outfile:'/private/tmp/psr-physical-count/legacy-count.js',plugins:[{name:'legacy-only-fixture',setup(b){b.onResolve({filter:/^\.\//},args=>{if(dirname(args.importer)!==directory)return;const name=basename(args.path);return {path:resolve(name==='inventory-workspace.js'?directory:'resources/js',name)};});}}]});
console.log('Built legacy physical-count fixture only.');

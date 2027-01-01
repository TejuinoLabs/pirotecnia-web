import {seeded} from './particles.js';
export const SAMPLE_RATE=22050;
export function synthesize(c,rate=SAMPLE_RATE){
 if(!Number.isFinite(c.duration_ms)||c.duration_ms<100||c.duration_ms>15000||c.pulses<1||c.pulses>80)throw Error('Configuración sonora fuera de límites.');
 const length=Math.round(c.duration_ms/1000*rate),samples=new Float32Array(length);let phase=0,filtered=0,previous=0;
 const cutoff=Math.min(rate*.45,c.cutoff),a=1-Math.exp(-2*Math.PI*cutoff/rate);
 for(let n=0;n<length;n++){
  const t=n/length,f=c.frequency_start*Math.pow(c.frequency_end/c.frequency_start,t);phase=(phase+f/rate)%1;
  let oscillator=c.waveform==='square'?(phase<.5?1:-1):c.waveform==='sawtooth'?phase*2-1:c.waveform==='triangle'?1-4*Math.abs(phase-.5):c.waveform==='noise'?0:Math.sin(phase*Math.PI*2);
  const noise=seeded(c.seed,n,15)*2-1;
  let signal=c.waveform==='noise'?noise:oscillator*(1-c.noise)+noise*c.noise;
  const pulseIndex=Math.min(c.pulses-1,Math.floor(t*c.pulses)),local=t*c.pulses-pulseIndex,jitter=seeded(c.seed,pulseIndex,11)*c.pulse_jitter*.25;
  const attack=Math.max(.0001,c.attack_ms/c.duration_ms*c.pulses),pulse=Math.max(0,local-jitter);
  const envelope=local<jitter?0:Math.min(1,pulse/attack)*Math.exp(-pulse*c.decay)*(c.pulses>1?.6+seeded(c.seed,pulseIndex,14)*.4:1);
  filtered+=a*(signal-filtered);if(c.filter==='highpass'){const high=signal-filtered;previous=high;}else previous=filtered;
  samples[n]=Math.max(-1,Math.min(1,previous*envelope*c.volume*Math.min(1,(1-t)*80)));
 }
 return {samples,sampleRate:rate};
}
export function decodePcmWav(buffer){
 const view=new DataView(buffer);const text=p=>String.fromCharCode(...new Uint8Array(buffer,p,4));
 if(buffer.byteLength<44||text(0)!=='RIFF'||text(8)!=='WAVE')throw Error('El audio procesado no es WAV.');
 let at=12,rate=0,format=0,channels=0,bits=0,start=0,size=0;
 while(at+8<=buffer.byteLength){const id=text(at),n=view.getUint32(at+4,true);at+=8;if(n>buffer.byteLength-at)throw Error('El WAV está incompleto.');if(id==='fmt '){format=view.getUint16(at,true);channels=view.getUint16(at+2,true);rate=view.getUint32(at+4,true);bits=view.getUint16(at+14,true);}if(id==='data'){start=at;size=n;break;}at+=n+(n%2);}
 if(format!==1||channels!==1||bits!==16||rate!==SAMPLE_RATE||!size||size/2>rate*60)throw Error('El formato PCM no es compatible.');
 const samples=new Float32Array(size/2);for(let i=0;i<samples.length;i++)samples[i]=view.getInt16(start+i*2,true)/32768;
 return {samples,sampleRate:rate};
}
export function editAudio(audio,e){
 const rate=audio.sampleRate,start=Math.round(e.trim_start_ms/1000*rate),end=Math.min(audio.samples.length,Math.round(e.trim_end_ms/1000*rate));
 const length=Math.max(1,Math.round((end-start)/e.speed)),total=length*e.repeats;
 if(total<rate*.02||total>rate*60||start<0||end<=start||!Number.isFinite(total))throw Error('El audio editado supera 60 segundos o tiene un recorte inválido.');
 const result=new Float32Array(total),pitch=Math.pow(2,e.pitch_semitones/12),sample=position=>{const p=start+position;if(p<start||p>=end-1)return 0;const n=Math.floor(p),f=p-n;return audio.samples[n]*(1-f)+audio.samples[n+1]*f;};
 let unit=new Float32Array(length);
 if(Math.abs(pitch-1)<1e-6&&Math.abs(e.speed-1)<1e-6){for(let n=0;n<length;n++)unit[n]=sample(n*e.speed);}
 else {
  // Windowed overlap-add: independent digital pitch and time, suited to short effects.
  const grain=Math.round(rate*.04),hop=Math.floor(grain/2),weights=new Float32Array(length);
  for(let at=-grain;at<length;at+=hop){const center=(at+grain/2)*e.speed;for(let n=0;n<grain;n++){const target=at+n;if(target<0||target>=length)continue;const window=.5-.5*Math.cos(2*Math.PI*n/(grain-1));unit[target]+=sample(center+(n-grain/2)*pitch)*window;weights[target]+=window;}}
  for(let n=0;n<length;n++)if(weights[n]>0)unit[n]/=weights[n];
 }
 let peak=0;for(const n of unit)peak=Math.max(peak,Math.abs(n));const gain=(e.normalize&&peak>0?.9/peak:1)*e.gain;
 for(let repeat=0;repeat<e.repeats;repeat++)for(let n=0;n<length;n++){const fade=Math.min(1,e.fade_in_ms?n/(rate*e.fade_in_ms/1000):1,e.fade_out_ms?(length-1-n)/(rate*e.fade_out_ms/1000):1);result[repeat*length+n]=e.muted?0:Math.max(-1,Math.min(1,unit[n]*gain*Math.max(0,fade)));}
 return {samples:result,sampleRate:rate};
}
export function waveform(audio,bins=256){const peaks=new Array(bins).fill(0);for(let n=0;n<audio.samples.length;n++){const bin=Math.min(bins-1,Math.floor(n/audio.samples.length*bins));peaks[bin]=Math.max(peaks[bin],Math.abs(audio.samples[n]));}return peaks;}
export function encodeWav(audio){const bytes=new ArrayBuffer(44+audio.samples.length*2),v=new DataView(bytes),word=(at,s)=>{for(let i=0;i<s.length;i++)v.setUint8(at+i,s.charCodeAt(i));};word(0,'RIFF');v.setUint32(4,36+audio.samples.length*2,true);word(8,'WAVE');word(12,'fmt ');v.setUint32(16,16,true);v.setUint16(20,1,true);v.setUint16(22,1,true);v.setUint32(24,audio.sampleRate,true);v.setUint32(28,audio.sampleRate*2,true);v.setUint16(32,2,true);v.setUint16(34,16,true);word(36,'data');v.setUint32(40,audio.samples.length*2,true);for(let i=0;i<audio.samples.length;i++)v.setInt16(44+i*2,Math.round(Math.max(-1,Math.min(1,audio.samples[i]))*32767),true);return bytes;}

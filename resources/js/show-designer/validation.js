export function assertVisual(doc){
    const finite=(value,min,max)=>Number.isFinite(Number(value))&&Number(value)>=min&&Number(value)<=max;
    const bounds={width:[320,3840],height:[240,2160],horizon:[0,1],grid_step:[.005,.25],time_snap_ms:[10,10000],zoom:[.25,4],pan_x:[-4000,4000],pan_y:[-4000,4000],timeline_zoom:[10,200]};
    if(!doc?.settings||!Array.isArray(doc.items)||!Array.isArray(doc.tracks)||!doc.tracks.length||doc.tracks.length>16||doc.items.length>240||!finite(doc.duration_ms,100,3600000))throw Error('Revisa la duración, las pistas y el número de instancias.');
    for(const [field,[min,max]] of Object.entries(bounds))if(!finite(doc.settings[field],min,max))throw Error(`El ajuste ${field} debe estar entre ${min} y ${max}.`);
    for(const item of doc.items){if(item.gain!==undefined&&!finite(item.gain,0,2))throw Error('El volumen de la instancia debe estar entre 0 y 2.');for(const key of ['x','y','anchor_x','anchor_y','opacity'])if(!finite(item[key],0,1))throw Error('Posiciones, anclajes y opacidad usan valores de 0 a 1.');if(!finite(item.scale,.01,10)||!finite(item.rotation,-3600,3600)||!finite(item.z_index,-10000,10000)||!finite(item.start_ms,0,3600000)||!finite(item.duration_ms,20,3600000)||item.start_ms+item.duration_ms>doc.duration_ms)throw Error('Revisa escala, rotación, orden y tiempos de los bloques.');}
    return doc;
}

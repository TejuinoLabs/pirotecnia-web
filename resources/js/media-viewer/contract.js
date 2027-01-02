// Read-only browser adapter. Authorization remains at the existing server projection/file route.
export function safeUrl(value, {image = false, localPreview = false} = {}) {
    if (!value || typeof value !== 'string' || /[\u0000-\u0020<>"']/.test(value)) return null;
    try {
        const url = new URL(value, location.href);
        if (url.username || url.password || (url.protocol !== 'https:' && !(url.origin === location.origin && (url.protocol === 'http:' || (localPreview && url.protocol === 'blob:'))))) return null;
        if (!image && url.origin !== location.origin && url.port) return null;
        return url;
    } catch { return null; }
}
function fileAllowed(url) {
    let hosts = [];try { hosts = JSON.parse(document.querySelector('meta[name=media-video-hosts]')?.content || '[]'); } catch { /* Missing configuration denies external files. */ }
    return url.origin === location.origin || (hosts.includes(url.hostname) && /\.(mp4|webm)$/i.test(url.pathname));
}
export function resolveVideo(video, options = {}) {
    if (!video) return null;
    const original = safeUrl(video.url, options), embed = safeUrl(video.embed, options);
    if (!original) return null;
    if (video.provider === 'file' && embed && fileAllowed(original) && fileAllowed(embed)) return {provider:'file', url:original.href, embed:embed.href};
    if (video.provider === 'youtube' && embed?.hostname === 'www.youtube-nocookie.com' && /^\/embed\/[\w-]{11}$/.test(embed.pathname) && ['www.youtube.com','youtube.com','youtu.be'].includes(original.hostname)) return {provider:video.provider,url:original.href,embed:embed.href};
    if (video.provider === 'vimeo' && embed?.hostname === 'player.vimeo.com' && /^\/video\/\d{5,12}$/.test(embed.pathname) && ['vimeo.com','www.vimeo.com'].includes(original.hostname)) return {provider:video.provider,url:original.href,embed:embed.href};
    if (video.provider === 'external' && ['photos.app.goo.gl','facebook.com','www.facebook.com','m.facebook.com'].includes(original.hostname)) return {provider:'external',embed:null,url:original.href};
    return null;
}
export function mediaItem(source, index = 0) {
    const options={localPreview:source.local_preview===true};
    const video = resolveVideo(source.video,options), image = safeUrl(source.image, {image:true,...options});
    const width = positive(source.width ?? source.video?.width), height = positive(source.height ?? source.video?.height);
    const ratio = positive(source.aspect_ratio ?? source.video?.aspect_ratio) || (width && height ? width / height : null);
    return {id:String(source.id ?? source.key ?? index),kind:source.video || source.kind === 'video' ? 'video':'image',title:String(source.title || source.alt || 'Recurso multimedia'),description:String(source.description || ''),alt:String(source.alt || source.title || 'Recurso multimedia'),src:image?.href || null,video,poster:safeUrl(source.poster || source.video?.thumbnail, {image:true})?.href || null,width,height,ratio:ratio && ratio >= .05 && ratio <= 20 ? ratio:null,duration:positive(source.duration),available:source.available !== false};
}
function positive(value) { const n=Number(value);return Number.isFinite(n)&&n>0?n:null; }

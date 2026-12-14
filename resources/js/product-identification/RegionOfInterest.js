/** Map the visible guide through object-fit: cover to native video pixels. */
export class RegionOfInterest {
    static source({width, height, viewport, guide, mirrored = false}) {
        if (![width, height, viewport.width, viewport.height, guide.width, guide.height].every(n => Number.isFinite(n) && n > 0)) return null;
        const scale = Math.max(viewport.width / width, viewport.height / height);
        const offsetX = (width * scale - viewport.width) / 2, offsetY = (height * scale - viewport.height) / 2;
        let x = (guide.left - viewport.left + offsetX) / scale;
        const y = (guide.top - viewport.top + offsetY) / scale;
        const w = guide.width / scale, h = guide.height / scale;
        if (mirrored) x = width - x - w;
        if (x < 0 || y < 0 || x + w > width + .01 || y + h > height + .01) return null;
        return {x, y, width: w, height: h};
    }
    constructor(video, guide, {mirrored = false} = {}) { Object.assign(this, {video, guide, mirrored}); }
    crop(canvas) {
        const source = RegionOfInterest.source({width: this.video.videoWidth, height: this.video.videoHeight,
            viewport: this.video.getBoundingClientRect(), guide: this.guide.getBoundingClientRect(), mirrored: this.mirrored});
        if (!source) return null;
        // Preserve native resolution, including small QR modules. Reuse the buffer between frames.
        const width = Math.round(source.width), height = Math.round(source.height);
        if (canvas.width !== width) canvas.width = width;
        if (canvas.height !== height) canvas.height = height;
        canvas.getContext('2d', {willReadFrequently: true}).drawImage(this.video, source.x, source.y, source.width, source.height, 0, 0, width, height);
        return {width, height};
    }
    static inside(candidate, {width, height}, margin = 3) {
        if (candidate.symbology === 'qr_code' && candidate.points?.length >= 4) {
            const xs = candidate.points.map(p => p.x), ys = candidate.points.map(p => p.y);
            // QR quiet zone: reserve four modules using the smallest (21-module) symbol.
            margin = Math.max(margin, Math.max(Math.max(...xs) - Math.min(...xs), Math.max(...ys) - Math.min(...ys)) * 4 / 21);
        }
        return candidate.points?.length >= 4 && candidate.points.every(p => Number.isFinite(p.x) && Number.isFinite(p.y) && p.x >= margin && p.y >= margin && p.x <= width - margin && p.y <= height - margin);
    }
}

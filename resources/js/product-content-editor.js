import {openMediaViewer} from './media-viewer.js';
export function productContentEditor() {
    return {
        mediaScope: '', mediaDrag: null, mediaBusy: false, mediaProgress: '', mediaUploads: [],
        libraryOpen: false, libraryRows: [], libraryQuery: '', libraryPage: 1, libraryLastPage: 1,
        videoForm: null, videoPreview: null, videoError: '', videoGeneration: 0,
        contentRows() { return this.sections.multimedia.items.filter(row => String(row.presentation_id || '') === String(this.mediaScope)); },
        contentCover() { const rows = this.contentRows(); return rows.find(row => (row.admin_media_id || row.asset_id) && row.is_cover) || rows.find(row => row.admin_media_id || row.asset_id); },
        contentPresentation() { return this.sections.multimedia.presentations.find(row => String(row.id) === String(this.mediaScope)); },
        mediaKey(row) { return row.id || row.local_id; },
        async uploadContentFiles(files) {
            if (this.locked || this.mediaBusy) return;
            if (this.sections.multimedia.items.length + files.length > 60) { this.error = 'Puedes conservar hasta 60 recursos por producto.'; return; }
            for (const file of files) {
                if (!['image/jpeg', 'image/png', 'image/webp'].includes(file.type) || file.size > 10 * 1024 * 1024) {
                    this.error = 'Selecciona fotografías JPG, PNG o WebP de hasta 10 MB.'; return;
                }
                this.mediaUploads.push({id: crypto.randomUUID(), file, done: false, scope: this.mediaScope});
            }
            await this.retryContentUploads();
        },
        async retryContentUploads() {
            if (this.mediaBusy || this.locked) return;
            this.mediaBusy = true;
            try {
                const pending = this.mediaUploads.filter(row => !row.done);
                for (const [index, upload] of pending.entries()) {
                    this.mediaProgress = `Cargando fotografía ${index + 1} de ${pending.length}…`;
                    const form = new FormData(); form.append('file', upload.file); form.append('upload_id', upload.id);
                    const result = await this.api('authoring/media', 'POST', form, {raw: true});
                    this.addContentPhoto({admin_media_id: result.id, image: result.url, title: upload.file.name}, upload.scope);
                    upload.done = true;
                }
                this.mediaProgress = 'Fotografías listas. Guarda la sección para asociarlas al producto.';
            } catch (error) { this.error = error.message; this.mediaProgress = 'La carga quedó pendiente. Reintenta sin volver a seleccionar los archivos.'; }
            finally { this.mediaBusy = false; }
        },
        addContentPhoto(asset, scope = this.mediaScope) {
            const first = !this.sections.multimedia.items.some(row => (row.admin_media_id || row.asset_id) && String(row.presentation_id || '') === String(scope));
            this.sections.multimedia.items.push({local_id: crypto.randomUUID(), id: null,
                admin_media_id: asset.admin_media_id || null, asset_id: asset.asset_id || null,
                image: asset.image, title: asset.title || '', description: '', alt: asset.alt || this.sections.general.name || 'Fotografía de producto',
                presentation_id: scope ? Number(scope) : null, video_url: null,
                is_cover: first, is_public: false, rights_confirmed: false});
        },
        importContentPrimary() {
            const match = (this.sections.general.image_url || '').match(/\/admin\/media\/([a-f0-9-]{36})(?:\?|$)/i);
            if (match) this.addContentPhoto({admin_media_id: match[1], image: this.preview || this.sections.general.image_url}, '');
        },
        selectContentCover(row) {
            for (const other of this.sections.multimedia.items) {
                if (String(other.presentation_id || '') === String(row.presentation_id || '')) other.is_cover = other === row;
            }
        },
        removeContentMedia(row) {
            const items = this.sections.multimedia.items;
            const index = items.indexOf(row); if (index < 0) return;
            items.splice(index, 1);
            if (row.is_cover) {
                const next = items.find(other => (other.admin_media_id || other.asset_id) && String(other.presentation_id || '') === String(row.presentation_id || ''));
                if (next) next.is_cover = true;
            }
        },
        moveContentMedia(row, delta) {
            const rows = this.contentRows(), target = rows[rows.indexOf(row) + delta];
            if (!target) return;
            this.dropContentMedia(row, target);
        },
        dropContentMedia(source, target) {
            if (!source || source === target || String(source.presentation_id || '') !== String(target.presentation_id || '')) return;
            const rows = this.sections.multimedia.items, start = rows.indexOf(source), end = rows.indexOf(target);
            if (start < 0 || end < 0) return;
            rows.splice(start, 1); rows.splice(end, 0, source); this.mediaDrag = null;
        },
        async replaceContentPhoto(row, file) {
            if (!file || this.locked || this.mediaBusy) return;
            this.mediaBusy = true;
            try {
                const form = new FormData(); form.append('file', file); form.append('upload_id', crypto.randomUUID());
                const result = await this.api('authoring/media', 'POST', form, {raw: true});
                Object.assign(row, {admin_media_id: result.id, asset_id: null, image: result.url, rights_confirmed: false});
                this.mediaProgress = 'Reemplazo preparado. El archivo anterior se conserva para sus otros usos.';
            } catch (error) { this.error = error.message; }
            finally { this.mediaBusy = false; }
        },
        async openContentLibrary(page = 1) {
            if (this.mediaBusy || !this.context.can_media_library) return;
            this.libraryOpen = true; this.mediaBusy = true;
            try {
                const result = await this.api('authoring/library?kind=image&page=' + page + '&q=' + encodeURIComponent(this.libraryQuery));
                this.libraryRows = result.data; this.libraryPage = result.current_page; this.libraryLastPage = result.last_page;
                this.$nextTick(() => { this.$refs.contentLibraryRegion?.focus(); this.$refs.contentLibraryRegion?.scrollIntoView({block:'start',behavior:'smooth'}); });
            } catch (error) { this.error = error.message; }
            finally { this.mediaBusy = false; }
        },
        chooseContentAsset(asset) {
            this.addContentPhoto({...asset, asset_id: asset.id}); this.libraryOpen = false;
        },
        editContentVideo(row = null) {
            this.videoForm = {key: row ? this.mediaKey(row) : null, url: row?.video_url || '', title: row?.title || '', description: row?.description || ''};
            this.videoPreview = row?.video || null; this.videoError = '';
            this.$nextTick(() => this.$refs.contentVideoUrl?.focus());
        },
        async previewContentVideo() {
            const generation = ++this.videoGeneration, url = this.videoForm?.url;
            this.videoPreview = null; this.videoError = '';
            if (!url?.trim()) return;
            try {
                const result = await this.api('authoring/video-preview', 'POST', {url});
                if (generation === this.videoGeneration && this.videoForm?.url === url) this.videoPreview = result;
            } catch (error) { if (generation === this.videoGeneration) this.videoError = error.message; }
        },
        saveContentVideo() {
            if (!this.videoPreview || !this.videoForm) return;
            let row = this.sections.multimedia.items.find(item => this.mediaKey(item) === this.videoForm.key);
            if (!row) {
                row = {local_id: crypto.randomUUID(), id: null, presentation_id: this.mediaScope ? Number(this.mediaScope) : null,
                    admin_media_id: null, alt: '', is_cover: false, is_public: false, rights_confirmed: false};
                this.sections.multimedia.items.push(row);
            }
            const changed = row.video_url !== this.videoPreview.url;
            Object.assign(row, {video_url: this.videoPreview.url, video: {...this.videoPreview}, title: this.videoForm.title, description: this.videoForm.description});
            if (changed) row.rights_confirmed = false;
            this.videoForm = null; this.videoPreview = null; ++this.videoGeneration;
        },
        openContentPlayer(video,title='Video demostrativo') {
            if(!video)return;openMediaViewer([{video,title}],{trigger:document.activeElement,label:'Vista previa privada del producto'});
        },
        enlargeContentPhoto(row){
            const rows=this.contentRows().filter(r=>r.image||r.video),index=rows.indexOf(row);
            openMediaViewer(rows.map(r=>({...r,title:r.alt||r.title||'Contenido del producto'})),{index:Math.max(0,index),trigger:document.activeElement,label:'Vista previa privada del producto'});
        },
    };
}

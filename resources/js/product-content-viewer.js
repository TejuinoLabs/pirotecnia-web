const boundViews = new WeakSet();

export function bindProductContentViews(root = document) {
    for (const view of root.querySelectorAll('[data-product-content-view]')) {
        if (boundViews.has(view)) continue;
        const dialog = view.querySelector('[data-product-view-dialog]');
        const target = dialog?.querySelector('[data-product-view-target]');
        if (!dialog || !target) continue;
        boundViews.add(view);
        let trigger;
        view.addEventListener('click', event => {
            const button = event.target.closest('[data-product-photo],[data-product-video]');
            if (!button || typeof dialog.showModal !== 'function') return;
            event.preventDefault();
            if (dialog.open) return;
            trigger = button;
            target.replaceChildren();
            const title = button.dataset.productAlt || button.dataset.productTitle || 'Contenido del producto';
            dialog.querySelector('h2').textContent = title;
            const provider = dialog.querySelector('[data-product-provider-link]');
            const notice = dialog.querySelector('[data-product-video-notice]');
            if (provider) {
                provider.hidden = !button.dataset.productUrl;
                if (button.dataset.productUrl) provider.href = button.dataset.productUrl;
                else provider.removeAttribute('href');
            }
            if (notice) notice.hidden = !button.dataset.productVideo;
            if (button.dataset.productPhoto) {
                const image = document.createElement('img');
                image.src = button.dataset.productPhoto; image.alt = title;
                target.append(image);
            } else if(button.dataset.productProvider==='external'){
                const message=document.createElement('p');message.textContent='Este video se consulta en la página del proveedor. Usa el enlace para abrirlo en otra pestaña.';target.append(message);
            } else if (button.dataset.productProvider === 'file') {
                const video = document.createElement('video');
                video.controls = true; video.preload = 'metadata'; video.src = button.dataset.productVideo;
                target.append(video);
            } else {
                const frame = document.createElement('iframe');
                frame.title = title; frame.src = button.dataset.productVideo;
                frame.allowFullscreen = true; frame.referrerPolicy = 'strict-origin-when-cross-origin';
                target.append(frame);
            }
            dialog.showModal();
            dialog.querySelector('[data-product-view-close]').focus();
        });
        dialog.querySelector('[data-product-view-close]').addEventListener('click', () => dialog.close());
        dialog.addEventListener('close', () => {
            target.replaceChildren();
            if (trigger?.isConnected) trigger.focus();
        });
    }
}

bindProductContentViews();

<aside class="web-preview-notice" aria-label="Vista previa privada">
    <div class="web-shell">
        <strong>Vista previa privada · {{ \App\Services\Website\PublicWebsiteService::SECTIONS[$previewContent->section] }} · Revisión {{ $previewContent->revision }}</strong>
        <p>Así se integra esta revisión en el sitio. No se ha publicado; las demás secciones conservan su versión pública.</p>
        <a class="web-text-link" href="{{ route('settings.website.index', ['section'=>$previewContent->section,'edit'=>$previewContent->id]) }}">← Volver al editor</a>
    </div>
</aside>

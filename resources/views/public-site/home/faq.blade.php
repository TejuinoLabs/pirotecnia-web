        <section class="web-section web-faq" id="preguntas" aria-labelledby="faq-heading"><div class="web-shell web-editorial-grid"><div><p class="web-eyebrow web-eyebrow--dark">Preguntas frecuentes</p><h2 id="faq-heading">Antes de iluminar la noche.</h2><p>Si tienes otra pregunta, comunícate con nosotros.</p></div><div class="web-faq-list">
            @forelse ($faqs as $faq)
                <details><summary>{{ $faq['title'] }}<span aria-hidden="true">+</span></summary><div><p>{{ $faq['body'] }}</p></div></details>
            @empty
                <details><summary>¿Qué información conviene compartir sobre mi evento?<span aria-hidden="true">+</span></summary><div><p>Comparte la fecha, el municipio, el tipo de celebración y la información del lugar. Esos datos ayudan a iniciar la conversación sobre lo que tienes en mente.</p></div></details>
                <details><summary>¿Puedo confirmar una fecha desde este sitio?<span aria-hidden="true">+</span></summary><div><p>No. La disponibilidad, las condiciones y los requisitos del evento se revisan directamente antes de cualquier confirmación.</p></div></details>
            @endforelse
        </div></div></section>

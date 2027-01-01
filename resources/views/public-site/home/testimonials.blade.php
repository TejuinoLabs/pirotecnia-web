        @if (count($testimonials))
            <section class="web-section web-testimonials" aria-labelledby="testimonials-heading"><div class="web-shell"><p class="web-eyebrow web-eyebrow--dark">Testimonios</p><h2 id="testimonials-heading">En sus palabras.</h2><div class="web-testimonial-grid">@foreach ($testimonials as $testimonial)<figure><blockquote><p>“{{ $testimonial['body'] }}”</p></blockquote><figcaption>{{ $testimonial['author'] ?: $testimonial['title'] }}</figcaption></figure>@endforeach</div></div></section>
        @endif

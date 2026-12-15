@php($offers = app(\App\Services\Promotions\PromotionEligibilityService::class)->publicOffers($placement ?? 'section'))
@if (count($offers))
    <section class="web-section" data-promotion-placement="{{ $placement ?? 'section' }}"
        aria-label="Promociones disponibles">
        <div class="web-shell web-stack">
            <h2>Promociones para ti</h2>
            <div class="web-service-grid">
                @foreach ($offers as $offer)
                    <article class="web-surface">
                        <h3>{{ $offer['title'] }}</h3>
                        <p>{{ $offer['description'] }}</p>
                        @if ($offer['image'])
                            <img src="{{ $offer['image'] }}" alt="{{ $offer['title'] }}" loading="lazy" width="480"
                                height="320" style="max-width:100%;object-fit:contain">
                        @endif
                        <p>
                            {{ $offer['personalized'] ? 'Verifica tu correo para confirmar si este beneficio aplica a tu pedido.' : 'Consulta los artículos y condiciones disponibles al preparar tu pedido.' }}
                        </p><a class="web-text-link web-text-link--dark" href="/promociones#verificar">Consultar
                            beneficios</a>
                    </article>
                @endforeach
            </div>
            <p>Aplican únicamente a artículos y servicios no regulados elegibles. El beneficio se verifica antes de
                confirmar la venta.</p>
        </div>
    </section>
@endif

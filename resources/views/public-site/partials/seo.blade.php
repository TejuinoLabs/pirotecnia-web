<title>{{ $seo['title'] }}</title>
<meta name="description" content="{{ $seo['description'] }}">
<meta name="theme-color" content="#0D1736">
<meta name="robots" content="{{ ($seo['noindex'] ?? false) ? 'noindex, nofollow' : 'index, follow' }}">
<link rel="canonical" href="{{ $seo['canonical'] }}">
<meta property="og:type" content="website">
<meta property="og:locale" content="es_MX">
<meta property="og:site_name" content="Pirotecnia San Rafael">
<meta property="og:title" content="{{ $seo['title'] }}">
<meta property="og:description" content="{{ $seo['description'] }}">
<meta property="og:url" content="{{ $seo['canonical'] }}">
<meta property="og:image" content="{{ $seo['image'] }}">
@if(!empty($seo['image_width'])&&!empty($seo['image_height']))
<meta property="og:image:width" content="{{ $seo['image_width'] }}">
<meta property="og:image:height" content="{{ $seo['image_height'] }}">
@endif
<meta property="og:image:alt" content="{{ $seo['image_alt'] }}">
<meta name="twitter:card" content="summary_large_image">
<script type="application/ld+json">{!! json_encode($seo['structured'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) !!}</script>

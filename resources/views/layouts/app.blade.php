<!doctype html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <title>@yield('title', 'دليل الأماكن')</title>
    <meta name="description" content="@yield('description', 'اعرف أقرب الأماكن لك: مطاعم وصيدليات وخدمات، بالمسافة والعنوان ورقم الهاتف.')">
    <link rel="canonical" href="{{ url()->current() }}">
    <meta property="og:type" content="website">
    <meta property="og:site_name" content="دليل الأماكن">
    <meta property="og:title" content="@yield('title', 'دليل الأماكن')">
    <meta property="og:description" content="@yield('description', 'اعرف أقرب الأماكن لك: مطاعم وصيدليات وخدمات، بالمسافة والعنوان ورقم الهاتف.')">
    <meta property="og:url" content="{{ url()->current() }}">
    <meta property="og:locale" content="ar_EG">
    <meta name="twitter:card" content="summary">
    <meta name="twitter:title" content="@yield('title', 'دليل الأماكن')">
    <meta name="twitter:description" content="@yield('description', 'اعرف أقرب الأماكن لك: مطاعم وصيدليات وخدمات، بالمسافة والعنوان ورقم الهاتف.')">
    <meta name="theme-color" content="#0f766e">
    <link rel="manifest" href="/manifest.webmanifest">
    <link rel="icon" href="/icons/icon.svg" type="image/svg+xml">
    <link rel="apple-touch-icon" href="/icons/icon.svg">
    <link rel="stylesheet" href="/css/app.css">
    @stack('head')
</head>
<body>
<header class="top">
    <a class="brand" href="/"><span class="dot"></span>دليل الأماكن</a>
    <nav>
        <a href="/nearby">الأقرب لك</a>
        <a href="/owner">لصاحب مكان</a>
    </nav>
</header>
<main class="wrap">@yield('content')</main>
<footer class="foot">
    @php($legalLinks = app(\App\Services\LegalTextService::class)->publicDocuments())
    @if($legalLinks !== [])
        <nav class="foot-links">
            @foreach($legalLinks as $legalLink)
                <a href="{{ $legalLink['route'] }}">{{ $legalLink['title'] }}</a>
            @endforeach
        </nav>
    @endif
    <span>بيانات تجريبية في هذه النسخة. دليل الأماكن</span>
</footer>
<script>if ('serviceWorker' in navigator) navigator.serviceWorker.register('/sw.js');</script>
<script src="/js/badge.js"></script>
<script src="/js/featured-click.js" defer></script>
@stack('scripts')
</body>
</html>

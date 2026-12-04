<!doctype html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <title>@yield('title', 'دليل الأماكن')</title>
    <meta name="description" content="@yield('description', 'اعرف أقرب الأماكن ليك: مطاعم وصيدليات وخدمات، بالمسافة والعنوان ورقم التليفون.')">
    <link rel="canonical" href="{{ url()->current() }}">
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
        <a href="/nearby">الأقرب ليا</a>
        <a href="/owner">لصاحب مكان</a>
    </nav>
</header>
<main class="wrap">@yield('content')</main>
<footer class="foot">بيانات تجريبية في هذه النسخة. دليل الأماكن</footer>
<script>if ('serviceWorker' in navigator) navigator.serviceWorker.register('/sw.js');</script>
<script src="/js/badge.js"></script>
@stack('scripts')
</body>
</html>

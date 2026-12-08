<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    @include('partials.seo')
    <script src="https://cdn.tailwindcss.com"></script>
</head>
<body class="bg-gray-100 text-gray-800">

    @php
        $menuHtml = (string) render_menu('topbar');
        if (trim($menuHtml) === '') {
            $menuHtml = (string) render_menu('main');
        }
        if (trim($menuHtml) === '') {
            $menuHtml = (string) render_menu('header');
        }
    @endphp

    <nav class="bg-white shadow p-4">
        <div class="container mx-auto flex items-center justify-between gap-4">
            <div class="flex items-center space-x-8">
            <a href="/" class="font-bold text-lg">PankhCMS</a>
            {!! $menuHtml !!}
            </div>

            <form action="/search" method="GET" class="flex gap-2">
                <input
                    type="text"
                    name="q"
                    placeholder="Search..."
                    class="border p-2 rounded"
                    required>
                <button class="bg-gray-900 text-white px-4 rounded" type="submit">
                    Search
                </button>
            </form>
        </div>
    </nav>

    @yield('hero')

    <main class="container mx-auto p-4">
        @yield('content')
    </main>


{{-- View beacon: cached pages never reach PHP rendering, so the
     layout ships a tiny sendBeacon ping to POST /_v (handled
     pre-bootstrap in public/index.php). Browsers only. The URL
     carries the APP_URL base path so subdirectory installs reach
     the app. --}}
<script>
(function () {
    if (/bot|crawl|spider|slurp|curl|wget|headless/i.test(navigator.userAgent)) { return; }
    try {
        navigator.sendBeacon(@json(app_url_path('/_v')), new URLSearchParams({ p: location.pathname }));
    } catch (e) { /* analytics must never break the page */ }
})();
</script>
</body>
</html>

{{--
    Public site shell.

    Provides the document head (title, description, CSRF meta, favicon), loads
    the shared css/app.css and exposes the styles/scripts stacks. Pages extend
    this layout and fill title, description, body_class and content; page CSS
    and JS are pushed onto the stacks instead of being loaded globally.
--}}
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>@yield('title', 'SakayTacloban – Commute with Clarity')</title>
    <meta name="description" content="@yield('description', 'Plan jeepney and multicab journeys around Tacloban City with clear routes, transfer points, fare estimates and step-by-step directions.')">
    <meta property="og:type" content="website">
    <meta property="og:site_name" content="SakayTacloban">
    <meta property="og:title" content="@yield('title', 'SakayTacloban – Commute with Clarity')">
    <meta property="og:description" content="@yield('description', 'Plan jeepney and multicab journeys around Tacloban City with clear routes, transfer points, fare estimates and step-by-step directions.')">
    <meta property="og:image" content="{{ asset('images/social-preview.png') }}">
    <meta property="og:image:width" content="1200">
    <meta property="og:image:height" content="630">
    <meta property="og:url" content="{{ url()->current() }}">
    <meta name="twitter:card" content="summary_large_image">
    <meta name="twitter:title" content="@yield('title', 'SakayTacloban – Commute with Clarity')">
    <meta name="twitter:description" content="@yield('description', 'Plan jeepney and multicab journeys around Tacloban City with clear routes, transfer points, fare estimates and step-by-step directions.')">
    <meta name="twitter:image" content="{{ asset('images/social-preview.png') }}">
    <meta name="theme-color" content="#243B8B">
    <meta name="application-name" content="SakayTacloban">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
    <meta name="apple-mobile-web-app-title" content="SakayTacloban">
    <link rel="icon" href="{{ asset('icons/icon.svg') }}" type="image/svg+xml">
    <link rel="icon" href="{{ asset('favicon.ico') }}" sizes="any">
    <link rel="manifest" href="{{ asset('manifest.webmanifest') }}">
    <link rel="apple-touch-icon" href="{{ asset('icons/icon-192.png') }}">
    <link rel="preconnect" href="https://unpkg.com">
    <link rel="stylesheet" href="{{ asset('css/app.css') }}">
    @stack('styles')
    <script>
        // Resolve the saved appearance before first paint so switching to the
        // dark theme never flashes the sand background. Kept in sync with
        // public/js/preferences.js, which owns the preference afterwards.
        (function () {
            try {
                var saved = JSON.parse(window.localStorage.getItem('sakay.preferences') || '{}');
                var theme = saved.theme === 'light' || saved.theme === 'dark' ? saved.theme : null;

                if (theme === null && window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches) {
                    theme = 'dark';
                }

                if (theme !== null) {
                    document.documentElement.dataset.theme = theme;
                }
            } catch (error) {
                // Private browsing can block storage; the light theme is the default.
            }
        })();
    </script>
</head>
<body class="@yield('body_class') has-mobile-nav">
    @yield('content')

    @include('partials.mobile-nav')
    @include('partials.settings-dialog')

    <script src="{{ asset('js/preferences.js') }}"></script>
    @stack('scripts')
</body>
</html>

{{--
    TOMECO dashboard shell used by every /admin page.

    Renders the sticky header, role-aware navigation with active-state
    highlighting, the signed-in name/role and a sign-out form. Body sections
    provide heading/subheading/actions/content. Flash status messages and
    validation errors are shown above the content. Leaflet, app.css and
    admin.css are loaded here; page scripts go to the scripts stack.
--}}
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>@yield('title', 'TOMECO Dashboard') · SakayTacloban</title>
    <link rel="icon" href="{{ asset('icons/icon.svg') }}" type="image/svg+xml">
    <link rel="icon" href="{{ asset('favicon.ico') }}" sizes="any">
    <link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css"
          integrity="sha256-p4NxAoJBhIIN+hmNHrzRCf9tD/miZyoHS5obTRR9BMY=" crossorigin="">
    <link rel="stylesheet" href="{{ asset('css/app.css') }}">
    <link rel="stylesheet" href="{{ asset('css/admin.css') }}">
    @stack('styles')
    <script>
        // Resolve the commuter appearance preference before first paint so the
        // workspace never flashes the sand theme. public/js/admin-theme.js owns
        // the toggle afterwards and writes the same "sakay.preferences" entry
        // the commuter site reads.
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

                if (saved.reduceMotion === true) {
                    document.documentElement.classList.add('reduce-motion');
                }
            } catch (error) {
                // Private browsing can block storage; the light theme is the default.
            }
        })();
    </script>
</head>
<body class="admin-body">
    @php($adminUser = auth()->user())
    <div class="admin-app">
    <aside class="admin-sidebar" id="admin-sidebar" aria-label="TOMECO administration">
        <div class="admin-sidebar__brand">
            <a class="admin-brand" href="{{ route('admin.dashboard') }}">
                <span class="brand-mark" aria-hidden="true">S</span>
                <span>
                    <strong>SakayTacloban</strong>
                    <small>TOMECO dashboard</small>
                </span>
            </a>
        </div>

        <nav class="admin-nav" id="admin-nav" aria-label="Administrative sections">
            <a href="{{ route('admin.dashboard') }}" @class(['is-active' => request()->routeIs('admin.dashboard')])>Overview</a>
            <a href="{{ route('admin.routes.index') }}" @class(['is-active' => request()->routeIs('admin.routes.index', 'admin.routes.create', 'admin.routes.edit')])>Routes</a>
            <a href="{{ route('admin.map.index') }}" @class(['is-active' => request()->routeIs('admin.map.*', 'admin.routes.editor')])>Map routes</a>
            <a href="{{ route('admin.stops.index') }}" @class(['is-active' => request()->routeIs('admin.stops.*')])>Points</a>
            <a href="{{ route('admin.loading-points.index') }}" @class(['is-active' => request()->routeIs('admin.loading-points.*')])>Loading points</a>
            <a href="{{ route('admin.landmarks.index') }}" @class(['is-active' => request()->routeIs('admin.landmarks.*')])>Landmarks</a>
            <a href="{{ route('admin.fares.index') }}" @class(['is-active' => request()->routeIs('admin.fares.*')])>Fares</a>
            <a href="{{ route('admin.schedules.index') }}" @class(['is-active' => request()->routeIs('admin.schedules.*')])>Schedules</a>
            <a href="{{ route('admin.restrictions.index') }}" @class(['is-active' => request()->routeIs('admin.restrictions.*')])>Restrictions</a>
            <a href="{{ route('admin.reroutes.index') }}" @class(['is-active' => request()->routeIs('admin.reroutes.*')])>Reroutes</a>
            <a href="{{ route('admin.history.index') }}" @class(['is-active' => request()->routeIs('admin.history.*')])>History</a>
            <a href="{{ route('admin.data.index') }}" @class(['is-active' => request()->routeIs('admin.data.*')])>Data</a>
        </nav>

        <div class="admin-sidebar__foot">
            <div class="admin-user">
                @if ($adminUser)
                    <div>
                        <strong>{{ $adminUser->name }}</strong>
                        <small>{{ $adminUser->roleLabel() }}</small>
                    </div>
                @endif
                <form method="POST" action="{{ route('admin.logout') }}">
                    @csrf
                    <button type="submit" class="btn btn-ghost btn-small">Sign out</button>
                </form>
            </div>
        </div>
    </aside>

    <div class="admin-workspace">
    <header class="admin-topbar">
        <button type="button" class="admin-nav-toggle" id="admin-nav-toggle"
                aria-expanded="false" aria-controls="admin-sidebar">
            Menu
        </button>
        <div class="admin-topbar__context">
            <strong>TOMECO workspace</strong>
            <span>Routes, schedules and map data</span>
        </div>
        <button type="button" class="admin-theme-toggle" id="admin-theme-toggle" aria-pressed="false"
                title="Switch between light and dark appearance">
            <span class="admin-theme-toggle__icon" aria-hidden="true">◐</span>
            <span class="admin-theme-toggle__text">Dark mode</span>
        </button>
        <a class="btn btn-ghost btn-small admin-topbar__link" href="{{ route('landing') }}">Commuter site</a>
    </header>

    <main class="admin-main">
        <div class="admin-page-head">
            <div>
                <h1>@yield('heading', 'Dashboard')</h1>
                <p class="muted">@yield('subheading', 'Maintain verified Tacloban City transportation information.')</p>
            </div>
            <div class="admin-page-actions">@yield('actions')</div>
        </div>

        <div class="sample-banner" role="note">
            <strong>Prototype notice.</strong>
            Transportation, schedule and fare records in this build are sample data. Verify every route with TOMECO, LTFRB Regional Office VIII and field inspection before publishing.
        </div>

        @if (session('status'))
            <div class="alert alert-success" role="status">{{ session('status') }}</div>
        @endif

        @if ($errors->any())
            <div class="alert alert-error" role="alert">
                <strong>Please fix the following:</strong>
                <ul>
                    @foreach ($errors->all() as $error)
                        <li>{{ $error }}</li>
                    @endforeach
                </ul>
            </div>
        @endif

        @yield('content')
    </main>
    </div>
    </div>

    <div class="admin-backdrop" id="admin-backdrop" hidden></div>

    <script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js"
            integrity="sha256-20nQCchB9co0qIjJZRGuk2/Z9VM+kNiyxNV1lvTlZBo=" crossorigin=""></script>
    <script>
        (function () {
            var toggle = document.getElementById('admin-nav-toggle');
            var sidebar = document.getElementById('admin-sidebar');
            var backdrop = document.getElementById('admin-backdrop');

            if (!toggle || !sidebar) {
                return;
            }

            function setOpen(open) {
                sidebar.classList.toggle('is-open', open);
                toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
                if (backdrop) {
                    backdrop.hidden = !open;
                    backdrop.classList.toggle('is-open', open);
                }
            }

            toggle.addEventListener('click', function () {
                setOpen(!sidebar.classList.contains('is-open'));
            });

            if (backdrop) {
                backdrop.addEventListener('click', function () { setOpen(false); });
            }

            sidebar.addEventListener('click', function (event) {
                if (event.target.closest('a')) {
                    setOpen(false);
                }
            });

            document.addEventListener('keydown', function (event) {
                if (event.key === 'Escape') {
                    setOpen(false);
                    toggle.focus();
                }
            });
        })();

        // Give every table cell its column label so the phone layout can show
        // each row as a readable card instead of a sideways-scrolling table.
        (function () {
            Array.prototype.forEach.call(document.querySelectorAll('table.data-table'), function (table) {
                var headers = Array.prototype.map.call(
                    table.querySelectorAll('thead th'),
                    function (header) { return header.textContent.trim(); }
                );

                if (!headers.length) {
                    return;
                }

                Array.prototype.forEach.call(table.querySelectorAll('tbody tr'), function (row) {
                    Array.prototype.forEach.call(row.children, function (cell, index) {
                        if (cell.tagName === 'TD') {
                            cell.setAttribute('data-label', headers[index] || '');
                        }
                    });
                });
            });
        })();
    </script>
    <script src="{{ asset('js/admin-theme.js') }}"></script>
    <script src="{{ asset('js/map-theme.js') }}"></script>
    @stack('scripts')
</body>
</html>

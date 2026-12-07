/*
 * Theme-aware base map tiles.
 *
 * Light mode keeps the standard OpenStreetMap layer; dark mode uses Esri's
 * World Dark Gray Canvas so the map matches the surrounding interface. The
 * layer is swapped whenever the document's data-theme attribute changes, which
 * covers both the commuter settings dialog and the admin theme toggle.
 *
 * Loaded after Leaflet and before any page-specific map script. Every map calls
 * Sakay.MapTiles.attach(map) instead of creating its own tile layer.
 */
window.Sakay = window.Sakay || {};

Sakay.MapTiles = (function () {
    'use strict';

    var LIGHT_URL = 'https://tile.openstreetmap.org/{z}/{x}/{y}.png';
    var DARK_URL = 'https://server.arcgisonline.com/ArcGIS/rest/services/Canvas/World_Dark_Gray_Base/MapServer/tile/{z}/{y}/{x}';
    var LIGHT_ATTRIBUTION = '&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a> contributors';
    var DARK_ATTRIBUTION = 'Tiles &copy; <a href="https://www.esri.com/">Esri</a> — Esri, HERE, Garmin, &copy; OpenStreetMap contributors';

    /** True when the page is currently rendered in the dark theme. */
    function isDark() {
        return document.documentElement.dataset.theme === 'dark';
    }

    /** Build the tile layer for one theme with the required attribution. */
    function layerFor(theme) {
        var dark = theme === 'dark';

        return L.tileLayer(dark ? DARK_URL : LIGHT_URL, dark ? {
            maxZoom: 19,
            // The canvas has native tiles to zoom 16; deeper zooms are scaled.
            maxNativeZoom: 16,
            attribution: DARK_ATTRIBUTION
        } : {
            maxZoom: 19,
            attribution: LIGHT_ATTRIBUTION
        });
    }

    /**
     * Attach a theme-aware tile layer to a Leaflet map and keep it in sync with
     * the document theme. Returns the currently active layer.
     */
    function attach(map) {
        var current = null;
        var theme = null;

        function sync() {
            var next = isDark() ? 'dark' : 'light';

            if (next === theme) {
                return;
            }

            theme = next;

            if (current) {
                map.removeLayer(current);
            }

            current = layerFor(theme).addTo(map);
        }

        sync();

        // preferences.js and admin-theme.js write data-theme directly rather
        // than emitting an event, so observe the attribute instead.
        if (window.MutationObserver) {
            new MutationObserver(sync).observe(document.documentElement, {
                attributes: true,
                attributeFilter: ['data-theme']
            });
        }

        return current;
    }

    return { attach: attach };
})();

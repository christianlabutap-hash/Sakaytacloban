/*
 * Public route directory map.
 *
 * Draws one published direction at a time: the stored road path plus numbered
 * stops in travel order. No geometry is invented here.
 */
(function () {
    'use strict';

    var configNode = document.getElementById('route-map-config');
    var mapNode = document.getElementById('route-map');

    if (!configNode || !mapNode || typeof L === 'undefined') {
        return;
    }

    // The Blade view embeds the map payload as JSON in a <script> tag. If it
    // is missing or malformed, leave the page without a map rather than throw.
    var config;

    try {
        config = JSON.parse(configNode.textContent);
    } catch (error) {
        return;
    }

    var variants = config.variants || [];

    if (variants.length === 0) {
        return;
    }

    var COLORS = {
        jeepney: '#d99a16',
        multicab: '#2f7fbb',
        default: '#269DD6'
    };

    var center = config.center || { lat: 11.2404, lng: 125.0030 };

    var map = L.map(mapNode, {
        center: [center.lat, center.lng],
        zoom: config.zoom || 13,
        zoomControl: true
    });

    Sakay.MapTiles.attach(map);

    // Everything is redrawn into one layer so switching direction starts clean.
    var layer = L.layerGroup().addTo(map);
    var bounds = null;

    /** Remove the previous path and stop markers. */
    function clear() {
        layer.clearLayers();
        bounds = null;
    }

    /** A small numbered circle used for each stop, in travel order. */
    function stopIcon(number) {
        return L.divIcon({
            html: '<div class="route-stop-marker">' + number + '</div>',
            className: '',
            iconSize: [26, 26],
            iconAnchor: [13, 13]
        });
    }

    /**
     * Draw one direction: the stored polyline plus numbered stop markers.
     *
     * Coordinates come from GeoJSON, which stores [longitude, latitude];
     * Leaflet expects [latitude, longitude], hence the swap below. The map
     * only ever fits to stored data, so nothing is invented here.
     */
    function draw(variant) {
        clear();

        var coordinates = variant.coordinates || [];

        if (coordinates.length < 2) {
            return;
        }

        var latlngs = coordinates.map(function (pair) {
            return [pair[1], pair[0]];
        });

        var line = L.polyline(latlngs, {
            color: COLORS.default,
            weight: 6,
            opacity: 0.9,
            lineJoin: 'round',
            lineCap: 'round'
        }).addTo(layer);

        line.bindPopup(
            '<strong>' + (variant.label || 'Route path') + '</strong><br>' +
            latlngs.length + ' path points'
        );

        bounds = L.latLngBounds(latlngs);

        (variant.stops || []).forEach(function (stop, index) {
            if (typeof stop.lat !== 'number' || typeof stop.lng !== 'number') {
                return;
            }

            var marker = L.marker([stop.lat, stop.lng], {
                icon: stopIcon(index + 1),
                keyboard: false
            }).addTo(layer);

            marker.bindTooltip(
                (index + 1) + '. ' + (stop.name || 'Stop'),
                { direction: 'top', offset: [0, -14] }
            );

            bounds.extend([stop.lat, stop.lng]);
        });

        if (bounds.isValid()) {
            map.fitBounds(bounds.pad(0.12), { maxZoom: 16 });
        }
    }

    var buttons = Array.prototype.slice.call(
        document.querySelectorAll('[data-variant]')
    );

    /**
     * Show the direction matching an id and update the toolbar's pressed state.
     *
     * Buttons use data-variant attributes; the matching payload entry supplies
     * the coordinates and stops.
     */
    function select(id) {
        var variant = null;

        for (var i = 0; i < variants.length; i += 1) {
            if (String(variants[i].id) === String(id)) {
                variant = variants[i];
                break;
            }
        }

        if (!variant) {
            return;
        }

        buttons.forEach(function (button) {
            button.setAttribute(
                'aria-pressed',
                button.getAttribute('data-variant') === String(id) ? 'true' : 'false'
            );
        });

        draw(variant);
    }

    buttons.forEach(function (button) {
        button.addEventListener('click', function () {
            select(button.getAttribute('data-variant'));
        });
    });

    select(buttons.length > 0 ? buttons[0].getAttribute('data-variant') : variants[0].id);

    // Leaflet needs a nudge when the container becomes visible after layout.
    setTimeout(function () {
        map.invalidateSize();
    }, 0);
})();

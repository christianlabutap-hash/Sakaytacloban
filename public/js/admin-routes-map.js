/*
 * Unified Route Management map preview.
 *
 * Draws every stored route loop faintly, then highlights the route chosen with
 * a Preview button. It only reads the embedded config; no data is written.
 */
(function () {
    'use strict';

    var configElement = document.getElementById('routes-map-config');
    var mapElement = document.getElementById('route-preview-map');

    if (!configElement || !mapElement || !window.L) {
        return;
    }

    var config = JSON.parse(configElement.textContent);
    var routes = config.routes || [];
    var title = document.getElementById('route-preview-title');
    var count = document.getElementById('route-preview-count');

    var map = L.map('route-preview-map', {
        center: [config.center.lat, config.center.lng],
        zoom: 13,
        zoomControl: true,
        scrollWheelZoom: false
    });

    Sakay.MapTiles.attach(map);

    /** Convert GeoJSON [lng, lat] pairs into Leaflet [lat, lng]. */
    function toLatLngs(pairs) {
        return (pairs || []).map(function (pair) {
            return [pair[1], pair[0]];
        });
    }

    var routeLayers = {};
    var selectedId = null;
    var bounds = L.latLngBounds([]);

    routes.forEach(function (route) {
        var layer = L.layerGroup();

        (route.variants || []).forEach(function (variant) {
            var latlngs = toLatLngs(variant.coordinates);

            if (latlngs.length < 2) {
                return;
            }

            var line = L.polyline(latlngs, {
                color: route.vehicle_type === 'multicab' ? '#a35b16' : '#269DD6',
                weight: 3,
                opacity: 0.35,
                dashArray: variant.direction === 'return' ? '5 5' : null
            }).addTo(layer);

            bounds.extend(line.getBounds());

            if (route.variants.length === 1) {
                L.circleMarker(latlngs[0], {
                    radius: 5,
                    color: '#7a5a0c',
                    fillColor: '#f5b942',
                    fillOpacity: 1,
                    weight: 2
                }).addTo(layer);
            }
        });

        layer.addTo(map);
        routeLayers[route.id] = { layer: layer, route: route };
    });

    /** Highlight one route and zoom to it; all other loops stay faint. */
    function selectRoute(routeId, fit) {
        selectedId = routeId;

        Object.keys(routeLayers).forEach(function (id) {
            var entry = routeLayers[id];
            var isSelected = id === routeId;

            entry.layer.eachLayer(function (child) {
                if (child.setStyle) {
                    child.setStyle({
                        color: isSelected
                            ? '#c2410c'
                            : (entry.route.vehicle_type === 'multicab' ? '#a35b16' : '#269DD6'),
                        weight: isSelected ? 6 : 3,
                        opacity: isSelected ? 0.95 : 0.35
                    });
                }
            });
        });

        var entry = routeLayers[routeId];

        if (!entry) {
            return;
        }

        if (title) {
            title.textContent = entry.route.code + ' · ' + entry.route.name;
        }

        if (fit) {
            var layerBounds = L.latLngBounds([]);
            entry.layer.eachLayer(function (child) {
                if (child.getBounds) {
                    layerBounds.extend(child.getBounds());
                }
            });

            if (layerBounds.isValid()) {
                map.fitBounds(layerBounds.pad(0.2));
            }
        }
    }

    if (count) {
        count.textContent = routes.length + ' on map';
    }

    document.querySelectorAll('[data-preview-route]').forEach(function (button) {
        button.addEventListener('click', function () {
            selectRoute(button.dataset.previewRoute, true);
        });
    });

    if (bounds.isValid()) {
        map.fitBounds(bounds.pad(0.12));
    }

    // Select the first drawn route so the panel is never empty.
    var firstDrawn = routes.find(function (route) {
        return (route.variants || []).some(function (variant) {
            return (variant.coordinates || []).length >= 2;
        });
    });

    if (firstDrawn) {
        selectRoute(firstDrawn.id, false);
    }
})();

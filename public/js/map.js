/*
 * Journey map.
 *
 * The base layer supplies the road network and follows the light/dark theme
 * through Sakay.MapTiles. Route lines are drawn only from stored GeoJSON
 * geometry returned by the planner; nothing is connected with made-up lines.
 */
window.Sakay = window.Sakay || {};

Sakay.MapView = (function () {
    'use strict';

    var COLORS = {
        jeepney: '#D99A16',
        multicab: '#2F7FBB',
        first: '#269DD6',
        second: '#1B6FA8',
        transfer: '#65AE50',
        walking: '#64748B',
        default: '#243B8B'
    };

    /**
     * Create the Leaflet map and return its public API (draw, clear, pin and
     * viewport helpers). All geometry comes from planner GeoJSON in [lng, lat]
     * order and is converted to Leaflet's [lat, lng] here.
     */
    function create(containerId, options) {
        var config = options || {};
        var map = L.map(containerId, {
            center: [config.lat || 11.2404, config.lng || 125.0030],
            zoom: config.zoom || 14,
            zoomControl: true
        });

        Sakay.MapTiles.attach(map);

        var layers = {
            routes: L.layerGroup().addTo(map),
            stops: L.layerGroup().addTo(map),
            walking: L.layerGroup().addTo(map),
            markers: L.layerGroup().addTo(map),
            current: L.layerGroup().addTo(map)
        };

        var highlight = null;
        var currentBounds = null;
        var pins = {};

        /** Wrap custom HTML in a Leaflet divIcon. */
        function divIcon(html, className) {
            return L.divIcon({
                html: html,
                className: '',
                iconSize: className === 'stop' ? [10, 10] : [30, 30],
                iconAnchor: className === 'stop' ? [5, 5] : [15, 15]
            });
        }

        /** Marker bubble markup for A/B/C and origin/transfer/destination kinds. */
        function markerHtml(label, kind) {
            var modifier = kind === 'transfer'
                ? ' map-marker--transfer'
                : kind === 'destination'
                    ? ' map-marker--destination'
                    : kind === 'current'
                        ? ' map-marker--current'
                        : ' map-marker--origin';

            return '<div class="map-marker' + modifier + '">' + label + '</div>';
        }

        /** Draw one leg's stored path in the route blue. */
        function drawLeg(leg, index) {
            var coordinates = leg.geometry && leg.geometry.coordinates ? leg.geometry.coordinates : [];

            if (coordinates.length < 2) {
                return;
            }

            var latlngs = coordinates.map(function (pair) {
                return [pair[1], pair[0]];
            });

            // Every leg uses the palette route blue; the itinerary names the
            // vehicle for each leg, and stops keep their vehicle tint.
            var line = L.polyline(latlngs, {
                color: COLORS.first,
                weight: 6,
                opacity: 0.9,
                lineJoin: 'round'
            });

            line.bindPopup(
                '<strong>' + (leg.route.code || '') + '</strong> ' +
                (leg.route.name || '') +
                '<br>' + (leg.board.landmark.name || '') + ' → ' + (leg.alight.landmark.name || '') +
                '<br><em>' + (leg.route.vehicle_type || 'vehicle') + ' · ' + (leg.distance_km || 0) + ' km</em>'
            );

            line.addTo(layers.routes);

            latchLegBounds(latlngs, index);
        }

        /** Keep per-leg bounds so clicking a result can zoom to that leg. */
        function latchLegBounds(latlngs, index) {
            if (!currentBounds) {
                currentBounds = L.latLngBounds(latlngs);
            } else {
                currentBounds.extend(latlngs);
            }
        }

        /** Mark a leg's boarding and alighting points. */
        function drawStop(leg) {
            ['board', 'alight'].forEach(function (side) {
                var landmark = leg[side] && leg[side].landmark;

                if (!landmark || typeof landmark.lat !== 'number') {
                    return;
                }

                // TOMECO may place a point at an exact waiting/unloading spot.
                // Use that coordinate when it exists, otherwise the landmark.
                var detail = side === 'board' ? leg[side].boarding_point : leg[side].dropoff_point;
                var lat = landmark.lat;
                var lng = landmark.lng;
                var label = landmark.name || 'Stop';

                if (detail && typeof detail.lat === 'number' && typeof detail.lng === 'number') {
                    lat = detail.lat;
                    lng = detail.lng;
                    label = detail.name || label;
                }

                L.marker([lat, lng], {
                    icon: divIcon('<div class="stop-marker"></div>', 'stop'),
                    interactive: true,
                    keyboard: false
                })
                    .bindTooltip(label, { direction: 'top', offset: [0, -6] })
                    .addTo(layers.stops);
            });
        }

        /** Draw the journey's labelled markers (A, B and C for transfers). */
        function drawMarkers(journey) {
            (journey.markers || []).forEach(function (marker) {
                if (typeof marker.lat !== 'number' || typeof marker.lng !== 'number') {
                    return;
                }

                L.marker([marker.lat, marker.lng], {
                    icon: divIcon(markerHtml(marker.label, marker.kind), 'marker'),
                    zIndexOffset: 800
                })
                    .bindPopup('<strong>' + marker.label + ' · ' + (marker.name || '') + '</strong><br>' +
                        (marker.kind === 'transfer' ? 'Transfer point' : marker.kind === 'origin' ? 'Starting point' : 'Destination'))
                    .addTo(layers.markers);
            });
        }

        /** Remove all route/marker layers but keep pins and the base map. */
        function clearLayers() {
            Object.keys(layers).forEach(function (key) {
                if (key !== 'current') {
                    layers[key].clearLayers();
                }
            });
            currentBounds = null;
        }

        /** Remove commuter pins from the map. */
        function clearPins() {
            Object.keys(pins).forEach(function (key) {
                map.removeLayer(pins[key]);
            });
            pins = {};
        }

        /** Clear both route layers and pins. */
        function clear() {
            clearLayers();
            clearPins();
        }

        /** Include pins when fitting the viewport so they are never off-screen. */
        function extendBoundsWithPins() {
            if (!currentBounds) {
                return;
            }

            Object.keys(pins).forEach(function (key) {
                currentBounds.extend(pins[key].getLatLng());
            });
        }

        /** Draw a whole journey and fit the map to its paths and markers. */
        function showJourney(journey) {
            // Route layers are redrawn on every selection; pinned spots stay
            // on the map so the walking ends remain visible.
            clearLayers();

            if (!journey) {
                return;
            }

            (journey.legs || []).forEach(drawLeg);
            (journey.legs || []).forEach(drawStop);
            drawMarkers(journey);

            if (highlight) {
                highlight.remove();
                highlight = null;
            }

            extendBoundsWithPins();

            if (currentBounds && currentBounds.isValid()) {
                map.fitBounds(currentBounds.pad(0.18), { maxZoom: 16 });
            }
        }

        /** Show the commuter's GPS position as a distinct marker. */
        function showCurrentLocation(lat, lng) {
            layers.current.clearLayers();

            L.marker([lat, lng], {
                icon: divIcon(markerHtml('★', 'current'), 'marker'),
                zIndexOffset: 900
            })
                .bindPopup('Your approximate current location')
                .addTo(layers.current);

            map.setView([lat, lng], Math.max(map.getZoom(), 15));
        }

        /**
         * A dashed, straight line between a pinned spot and the stop the planner
         * resolved it to. It is deliberately a straight line: no walking path is
         * invented, and the popup says the distance is an estimate.
         */
        /** Draw a dashed walking hint with its straight-line distance. */
        function showWalkHint(fromLat, fromLng, toLat, toLng, metres) {
            if (typeof toLat !== 'number' || typeof toLng !== 'number') {
                return;
            }

            var line = L.polyline([[fromLat, fromLng], [toLat, toLng]], {
                color: COLORS.walking,
                weight: 3,
                opacity: 0.85,
                dashArray: '6 7',
                interactive: true
            });

            line.bindTooltip(
                'Walk about ' + (metres || 0) + ' m (straight-line estimate)',
                { sticky: true }
            );

            line.addTo(layers.walking);

            if (currentBounds) {
                currentBounds.extend([[fromLat, fromLng], [toLat, toLng]]);
            }
        }

        /** Place/replace the origin or destination pin and optionally recenter. */
        function showPin(lat, lng, label, slot, focus) {
            var key = slot === 'destination' ? 'destination' : 'origin';
            var isDestination = key === 'destination';

            if (pins[key]) {
                map.removeLayer(pins[key]);
            }

            pins[key] = L.circleMarker([lat, lng], {
                radius: 9,
                color: isDestination ? '#3F7A2E' : '#8A5B00',
                weight: 3,
                fillColor: isDestination ? '#65AE50' : '#E3A64E',
                fillOpacity: 1
            })
                .bindPopup(label || 'Your pinned spot')
                .addTo(map);

            extendBoundsWithPins();

            if (focus !== false) {
                map.setView([lat, lng], Math.max(map.getZoom(), 15));
            }
        }

        /** Register a map-click handler (used to drop pins). */
        function onClick(handler) {
            map.on('click', function (event) {
                handler(event.latlng.lat, event.latlng.lng);
            });
        }

        /** Recenter on the current location marker, if one is shown. */
        function recenter() {
            map.setView([config.lat || 11.2404, config.lng || 125.0030], config.zoom || 14);
        }

        /** Fit the viewport to the whole journey (or its selected leg). */
        function fitJourney() {
            if (currentBounds && currentBounds.isValid()) {
                map.fitBounds(currentBounds.pad(0.18), { maxZoom: 16 });
            } else {
                recenter();
            }
        }

        /** Show/hide an optional layer such as stops or walking hints. */
        function setLayerVisible(key, visible) {
            if (key === 'walking') {
                if (visible) {
                    map.addLayer(layers.walking);
                } else {
                    map.removeLayer(layers.walking);
                }
                return;
            }

            if (!layers[key]) {
                return;
            }

            if (visible) {
                layers[key].addTo(map);
            } else {
                layers[key].removeFrom(map);
            }
        }

        return {
            map: map,
            showJourney: showJourney,
            showCurrentLocation: showCurrentLocation,
            showPin: showPin,
            showWalkHint: showWalkHint,
            clearPins: clearPins,
            onClick: onClick,
            clear: clear,
            recenter: recenter,
            fitJourney: fitJourney,
            setLayerVisible: setLayerVisible
        };
    }

    return { create: create };
})();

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
        // Each ride leg gets its own colour: first blue, then violet, then teal.
        legs: ['#269DD6', '#7C4DBE', '#0F9D8A', '#D9467B'],
        // Other journeys the planner returned, drawn beneath the chosen one.
        alternative: '#94A3B8',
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
            landmarks: L.layerGroup().addTo(map),
            network: L.layerGroup().addTo(map),
            alternatives: L.layerGroup().addTo(map),
            routes: L.layerGroup().addTo(map),
            stops: L.layerGroup().addTo(map),
            walking: L.layerGroup().addTo(map),
            markers: L.layerGroup().addTo(map),
            signage: L.layerGroup().addTo(map),
            current: L.layerGroup().addTo(map)
        };

        var highlight = null;
        var currentBounds = null;
        var pins = {};
        var landmarkClickHandler = null;
        var networkRoutes = [];
        var networkLines = {};
        var signageMarkers = [];
        // Null means "no journey is selected", so every sign is equal.
        var activeRouteIds = null;
        var networkDimmed = false;

        /** Escape text that comes from stored data before building marker HTML. */
        function escapeHtml(value) {
            return String(value === undefined || value === null ? '' : value)
                .replace(/&/g, '&amp;')
                .replace(/</g, '&lt;')
                .replace(/>/g, '&gt;')
                .replace(/"/g, '&quot;')
                .replace(/'/g, '&#39;');
        }

        /** Readable vehicle noun used on route signs. */
        function vehicleName(vehicleType) {
            if (vehicleType === 'jeepney') {
                return 'Jeepney';
            }
            if (vehicleType === 'multicab') {
                return 'Multicab';
            }

            return 'Vehicle';
        }

        /** Wrap custom HTML in a Leaflet divIcon. */
        function divIcon(html, className) {
            var size = className === 'stop' ? [10, 10] : className === 'direction' ? [18, 18] : [30, 30];

            return L.divIcon({
                html: html,
                className: '',
                iconSize: size,
                iconAnchor: [size[0] / 2, size[1] / 2]
            });
        }

        /** Marker bubble markup for A/B/C and origin/transfer/destination kinds. */
        function markerHtml(label, kind, transferIndex) {
            var modifier = kind === 'transfer'
                ? ' map-marker--transfer map-marker--transfer-' + ((((transferIndex || 1) - 1) % 3) + 1)
                : kind === 'destination'
                    ? ' map-marker--destination'
                    : kind === 'current'
                        ? ' map-marker--current'
                        : ' map-marker--origin';

            return '<div class="map-marker' + modifier + '">' + label + '</div>';
        }

        /** Route sign markup: code, vehicle type and the stored route name. */
        function signageHtml(route) {
            var modifier = route.vehicle_type === 'multicab'
                ? ' route-signage--multicab'
                : ' route-signage--jeepney';
            var reroute = route.rerouted ? ' route-signage--rerouted' : '';

            return '<div class="route-signage' + modifier + reroute + '">' +
                '<span class="route-signage__code">' + escapeHtml(route.code) + '</span>' +
                '<span class="route-signage__meta">' + vehicleName(route.vehicle_type) +
                (route.name ? ' · ' + escapeHtml(route.name) : '') + '</span>' +
                '</div>';
        }

        /** Point at a fraction of a path's length, in [lng, lat] order. */
        function pointAlongPath(coordinates, fraction) {
            if (coordinates.length === 1) {
                return coordinates[0];
            }

            var lengths = [];
            var total = 0;

            for (var index = 1; index < coordinates.length; index += 1) {
                var dx = coordinates[index][0] - coordinates[index - 1][0];
                var dy = coordinates[index][1] - coordinates[index - 1][1];
                var segment = Math.sqrt(dx * dx + dy * dy);
                lengths.push(segment);
                total += segment;
            }

            if (total === 0) {
                return coordinates[0];
            }

            var target = total * fraction;
            var walked = 0;

            for (var point = 1; point < coordinates.length; point += 1) {
                var length = lengths[point - 1];

                if (walked + length >= target) {
                    var ratio = length === 0 ? 0 : (target - walked) / length;

                    return [
                        coordinates[point - 1][0] + (coordinates[point][0] - coordinates[point - 1][0]) * ratio,
                        coordinates[point - 1][1] + (coordinates[point][1] - coordinates[point - 1][1]) * ratio
                    ];
                }

                walked += length;
            }

            return coordinates[coordinates.length - 1];
        }

        /** True when two label rectangles would collide. */
        function overlaps(a, b) {
            return a.left < b.right && a.right > b.left && a.top < b.bottom && a.bottom > b.top;
        }

        /**
         * Spread signs along their routes so overlapping roads do not stack
         * labels. Candidate positions are tried from the middle outwards and
         * the first one that does not touch an already placed sign wins.
         */
        function placeSignage() {
            if (signageMarkers.length === 0 || !map.getContainer()) {
                return;
            }

            var placed = [];
            var width = 148;
            var height = 40;
            var fractions = [0.5, 0.33, 0.67, 0.22, 0.78, 0.42, 0.58, 0.14, 0.86];

            signageMarkers.forEach(function (marker) {
                var coordinates = marker.signageItem.coordinates || [];

                if (coordinates.length < 2) {
                    return;
                }

                var chosen = null;

                for (var index = 0; index < fractions.length; index += 1) {
                    var pair = pointAlongPath(coordinates, fractions[index]);
                    var latlng = L.latLng(pair[1], pair[0]);
                    var point = map.latLngToContainerPoint(latlng);
                    var rect = {
                        left: point.x - width / 2,
                        right: point.x + width / 2,
                        top: point.y - height / 2,
                        bottom: point.y + height / 2
                    };

                    if (!placed.some(function (other) { return overlaps(other, rect); })) {
                        chosen = { latlng: latlng, rect: rect };
                        break;
                    }
                }

                if (chosen === null) {
                    var middle = pointAlongPath(coordinates, 0.5);
                    chosen = {
                        latlng: L.latLng(middle[1], middle[0]),
                        rect: null
                    };
                }

                marker.setLatLng(chosen.latlng);

                if (chosen.rect) {
                    placed.push(chosen.rect);
                }
            });
        }

        /** Emphasise the selected journey's signs and fade the rest. */
        function applySignageEmphasis(routeIds) {
            activeRouteIds = routeIds && routeIds.length ? routeIds : null;

            signageMarkers.forEach(function (marker) {
                var element = marker.getElement();
                var sign = element ? element.querySelector('.route-signage') : null;
                var active = activeRouteIds === null
                    || activeRouteIds.indexOf(marker.signageItem.route_id) !== -1;

                if (sign) {
                    sign.classList.toggle('is-active', activeRouteIds !== null && active);
                    sign.classList.toggle('is-muted', activeRouteIds !== null && !active);
                }

                marker.setZIndexOffset(activeRouteIds !== null && active ? 700 : 300);
            });
        }

        /** Dim the base route lines while one journey's paths are highlighted. */
        function setNetworkDimmed(dimmed) {
            networkDimmed = Boolean(dimmed);

            Object.keys(networkLines).forEach(function (routeId) {
                var active = activeRouteIds === null || activeRouteIds.indexOf(routeId) !== -1;

                networkLines[routeId].forEach(function (line) {
                    line.setStyle({
                        opacity: networkDimmed ? (active ? 0 : 0.14) : 0.35
                    });
                });
            });
        }

        /**
         * Draw the stored route network with one sign per route direction.
         * The payload comes from the route records, so editing a route changes
         * its code, vehicle or name here without separate signage records.
         */
        function setRouteNetwork(items) {
            networkRoutes = items || [];
            networkLines = {};
            signageMarkers = [];
            layers.network.clearLayers();
            layers.signage.clearLayers();

            var bounds = null;

            networkRoutes.forEach(function (route) {
                var coordinates = route.coordinates || [];

                if (coordinates.length < 2) {
                    return;
                }

                var latlngs = coordinates.map(function (pair) {
                    return [pair[1], pair[0]];
                });
                var color = route.vehicle_type === 'multicab' ? COLORS.multicab : COLORS.jeepney;
                var description = route.code + ' · ' + vehicleName(route.vehicle_type)
                    + (route.name ? ' · ' + route.name : '')
                    + (route.rerouted ? ' · temporary reroute in effect' : '');

                var line = L.polyline(latlngs, {
                    color: color,
                    weight: 4,
                    opacity: 0.35,
                    lineJoin: 'round',
                    lineCap: 'round',
                    bubblingMouseEvents: false
                })
                    .bindTooltip(description, { sticky: true })
                    .addTo(layers.network);

                if (!networkLines[route.route_id]) {
                    networkLines[route.route_id] = [];
                }
                networkLines[route.route_id].push(line);

                var anchor = pointAlongPath(coordinates, 0.5);
                var marker = L.marker([anchor[1], anchor[0]], {
                    icon: L.divIcon({
                        html: signageHtml(route),
                        className: 'route-signage-icon',
                        iconSize: [138, 34],
                        iconAnchor: [69, 17]
                    }),
                    keyboard: false,
                    zIndexOffset: 300,
                    bubblingMouseEvents: false
                });

                marker.signageItem = route;
                marker.bindTooltip(description + ' · ' + (route.direction_label || route.direction || ''));
                marker.addTo(layers.signage);
                signageMarkers.push(marker);

                bounds = bounds === null ? L.latLngBounds(latlngs) : bounds.extend(latlngs);
            });

            activeRouteIds = null;
            setNetworkDimmed(false);
            applySignageEmphasis(null);
            placeSignage();

            if (bounds && bounds.isValid() && !currentBounds) {
                map.fitBounds(bounds.pad(0.08), { maxZoom: 14 });
            }
        }

        /**
         * Draw a journey the commuter has not chosen as a muted path, so the
         * selected route stands out while the other options stay visible.
         */
        function drawAlternative(journey) {
            (journey.legs || []).forEach(function (leg) {
                var coordinates = leg.geometry && leg.geometry.coordinates ? leg.geometry.coordinates : [];

                if (coordinates.length < 2) {
                    return;
                }

                L.polyline(coordinates.map(function (pair) {
                    return [pair[1], pair[0]];
                }), {
                    color: COLORS.alternative,
                    weight: 5,
                    opacity: 0.4,
                    lineJoin: 'round',
                    interactive: false,
                    bubblingMouseEvents: false
                }).addTo(layers.alternatives);
            });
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
            var palette = COLORS.legs;
            var line = L.polyline(latlngs, {
                color: palette[index % palette.length],
                weight: 6,
                opacity: 0.9,
                lineJoin: 'round',
                // Tapping a drawn route opens its popup; it must not also be
                // read as "move my destination pin here".
                bubblingMouseEvents: false
            });

            line.bindPopup(
                '<strong>' + (leg.route.code || '') + '</strong> ' +
                (leg.route.name || '') +
                '<br>' + (leg.board.landmark.name || 'Boarding point') + ' → ' + (leg.alight.landmark.name || 'Drop-off point') +
                '<br><em>' + (leg.route.vehicle_type || 'vehicle') + ' · ' + (leg.distance_km || 0) + ' km</em>'
            );

            line.addTo(layers.routes);
            drawDirectionArrow(latlngs, palette[index % palette.length]);

            latchLegBounds(latlngs, index);
        }

        /** A small arrow on a leg, showing the direction the vehicle travels. */
        function drawDirectionArrow(latlngs, color) {
            if (latlngs.length < 2) {
                return;
            }

            var index = Math.floor(latlngs.length * 0.55);
            index = Math.min(index, latlngs.length - 2);

            var from = latlngs[index];
            var to = latlngs[index + 1];
            var dx = (to[1] - from[1]) * Math.cos(from[0] * Math.PI / 180);
            var dy = to[0] - from[0];
            var angle = Math.atan2(dy, dx) * 180 / Math.PI;

            L.marker([(from[0] + to[0]) / 2, (from[1] + to[1]) / 2], {
                icon: divIcon(
                    '<div class="route-direction" style="transform: rotate(' + angle + 'deg); background:' + color + '">➤</div>',
                    'direction'
                ),
                interactive: false,
                keyboard: false,
                zIndexOffset: 450
            }).addTo(layers.routes);
        }

        /**
         * Draw walking segments (to the first route, between routes and to the
         * final destination) as dashed lines. When the planner measured a
         * pedestrian route the drawn line follows that footpath; otherwise it
         * is the direct line between the two points and is labelled as an
         * estimate.
         */
        function drawWalkLegs(journey) {
            (journey.walk_legs || []).forEach(function (walk) {
                if (!walk.from || !walk.to
                    || typeof walk.from.lat !== 'number' || typeof walk.from.lng !== 'number'
                    || typeof walk.to.lat !== 'number' || typeof walk.to.lng !== 'number') {
                    return;
                }

                var latlngs = [
                    [walk.from.lat, walk.from.lng],
                    [walk.to.lat, walk.to.lng]
                ];

                if (Array.isArray(walk.path) && walk.path.length >= 2) {
                    latlngs = walk.path.map(function (point) {
                        return [point[1], point[0]];
                    });
                }

                var kind = walk.measured ? 'measured walking route' : 'estimated walking distance';

                L.polyline(latlngs, {
                    color: COLORS.walking,
                    weight: 3,
                    opacity: 0.9,
                    dashArray: '6 7',
                    interactive: true,
                    bubblingMouseEvents: false
                })
                    .bindTooltip(
                        (walk.label || 'Walk') + ' · about ' + (walk.metres || 0) + ' m (' + kind + ')',
                        { sticky: true }
                    )
                    .addTo(layers.walking);

                latchLegBounds(latlngs, 0);
            });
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
            var transferIndex = 0;

            (journey.markers || []).forEach(function (marker) {
                if (typeof marker.lat !== 'number' || typeof marker.lng !== 'number') {
                    return;
                }

                if (marker.kind === 'transfer') {
                    transferIndex += 1;
                }

                var point = L.marker([marker.lat, marker.lng], {
                    icon: divIcon(markerHtml(marker.label, marker.kind, transferIndex), 'marker'),
                    zIndexOffset: 800
                })
                    .bindPopup('<strong>' + marker.label + ' · ' + (marker.name || '') + '</strong><br>' +
                        (marker.kind === 'transfer' ? 'Transfer point' : marker.kind === 'origin' ? 'Starting point' : 'Destination'));

                // The name stays on the map, like a navigation app, so the
                // commuter never has to click a marker to know which end it is.
                // An unnamed landmark would only add an empty pill.
                if (marker.name) {
                    point.bindTooltip(marker.name, {
                        permanent: true,
                        direction: 'right',
                        offset: [16, 0],
                        className: 'journey-marker-label'
                    });
                }

                point.addTo(layers.markers);
            });
        }

        /** Remove all route/marker layers but keep pins and the base map. */
        function clearLayers() {
            Object.keys(layers).forEach(function (key) {
                // Landmarks, route signage and the GPS dot are background
                // reference layers, not part of one journey, so a new search
                // leaves them in place.
                if (key !== 'current' && key !== 'landmarks' && key !== 'network' && key !== 'signage') {
                    layers[key].clearLayers();
                }
            });
            currentBounds = null;
        }

        /** Remove one commuter pin from the map. */
        function removePin(slot) {
            var key = slot === 'destination' ? 'destination' : 'origin';

            if (pins[key]) {
                map.removeLayer(pins[key]);
                delete pins[key];
            }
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
            applySignageEmphasis(null);
            setNetworkDimmed(false);
        }

        /** Clear the drawn journey but keep the commuter's pins and signage. */
        function clearJourney() {
            clearLayers();
            applySignageEmphasis(null);
            setNetworkDimmed(false);
        }

        /**
         * Draw saved landmarks as small reference dots.
         *
         * They are context, not a menu: any point on the map can still be
         * picked, and the dots never intercept a tap.
         */
        function setLandmarks(items) {
            layers.landmarks.clearLayers();

            (items || []).forEach(function (landmark) {
                if (typeof landmark.lat !== 'number' || typeof landmark.lng !== 'number') {
                    return;
                }

                var dot = L.circleMarker([landmark.lat, landmark.lng], {
                    radius: 3.5,
                    color: '#0f766e',
                    weight: 1.5,
                    fillColor: '#14b8a6',
                    fillOpacity: 0.6,
                    bubblingMouseEvents: false
                })
                    .bindTooltip(landmark.name || 'Saved landmark', { direction: 'top', offset: [0, -4] });

                // Tapping a labelled reference dot selects that landmark; the
                // dot never blocks a tap on the map around it.
                dot.on('click', function () {
                    if (typeof landmarkClickHandler === 'function') {
                        landmarkClickHandler(landmark);
                    }
                });

                dot.addTo(layers.landmarks);
            });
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

        /**
         * Draw a whole journey and fit the map to its paths and markers.
         *
         * When the planner returned several options, every other journey is
         * drawn faintly first, so switching cards visibly moves the highlight
         * instead of replacing an otherwise empty map.
         */
        function showJourney(journey, options) {
            // Route layers are redrawn on every selection; pinned spots stay
            // on the map so the walking ends remain visible.
            clearLayers();

            if (!journey) {
                return;
            }

            (options || []).forEach(function (option) {
                if (option !== journey) {
                    drawAlternative(option);
                }
            });

            (journey.legs || []).forEach(drawLeg);
            (journey.legs || []).forEach(drawStop);
            drawWalkLegs(journey);
            drawMarkers(journey);

            // The chosen journey's signage stays bright while the rest of the
            // network and its signs recede into the background.
            var routeIds = (journey.legs || []).map(function (leg) {
                return leg.route && leg.route.id;
            }).filter(Boolean);

            applySignageEmphasis(routeIds);
            setNetworkDimmed(routeIds.length > 0);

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
                interactive: true,
                bubblingMouseEvents: false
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

        /**
         * Place/replace the origin or destination pin and optionally recenter.
         *
         * The marker is draggable so the commuter can reposition the chosen
         * spot before searching. When they drop it, onMove receives the new
         * coordinates so the form fields stay in step with the pin.
         */
        function showPin(lat, lng, label, slot, focus, onMove) {
            var key = slot === 'destination' ? 'destination' : 'origin';
            var isDestination = key === 'destination';

            if (pins[key]) {
                map.removeLayer(pins[key]);
            }

            var marker = L.marker([lat, lng], {
                icon: L.divIcon({
                    html: '<div class="map-pin ' +
                        (isDestination ? 'map-pin--destination' : 'map-pin--origin') +
                        '">' + (isDestination ? 'B' : 'A') + '</div>',
                    className: '',
                    iconSize: [30, 30],
                    iconAnchor: [15, 15]
                }),
                draggable: true,
                autoPan: true,
                keyboard: false,
                zIndexOffset: 1200,
                title: isDestination ? 'Your pinned destination' : 'Your pinned starting spot'
            });

            if (label) {
                marker.bindPopup(label);
            }

            if (typeof onMove === 'function') {
                marker.on('dragend', function () {
                    var position = marker.getLatLng();
                    onMove(position.lat, position.lng);
                });
            }

            marker.addTo(map);
            pins[key] = marker;

            extendBoundsWithPins();

            if (focus !== false) {
                map.setView([lat, lng], Math.max(map.getZoom(), 15));
            }
        }

        /** Register a handler for taps on a saved-landmark dot. */
        function onLandmarkClick(handler) {
            landmarkClickHandler = handler;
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
            // The network, alternatives and their signage are one route picture,
            // so they follow the same "Routes" toggle.
            if (key === 'routes') {
                [layers.alternatives, layers.network, layers.signage].forEach(function (group) {
                    if (visible) {
                        group.addTo(map);
                    } else {
                        group.removeFrom(map);
                    }
                });

                setNetworkDimmed(networkDimmed);
            }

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

        // Signs spread out again when the zoom level changes their spacing.
        map.on('zoomend resize', placeSignage);

        return {
            map: map,
            setRouteNetwork: setRouteNetwork,
            showJourney: showJourney,
            showCurrentLocation: showCurrentLocation,
            showPin: showPin,
            setLandmarks: setLandmarks,
            onLandmarkClick: onLandmarkClick,
            showWalkHint: showWalkHint,
            removePin: removePin,
            clearPins: clearPins,
            onClick: onClick,
            clear: clear,
            clearJourney: clearJourney,
            recenter: recenter,
            fitJourney: fitJourney,
            setLayerVisible: setLayerVisible
        };
    }

    return { create: create };
})();

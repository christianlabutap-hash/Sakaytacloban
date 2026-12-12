/*
 * Map-based reroute drawing.
 *
 * Selecting a route renders its stored original path. The administrator then
 * clicks along the alternative roads; the proposed line is drawn in a
 * different colour. Saving stores only the new geometry and links it to the
 * existing route, so the original path stays available for restoration.
 */
(function () {
    'use strict';

    var configElement = document.getElementById('reroute-map-config');
    var mapElement = document.getElementById('reroute-map');

    if (!configElement || !mapElement || !window.L) {
        return;
    }

    var config = JSON.parse(configElement.textContent);
    var routes = config.routes || [];
    var form = document.getElementById('reroute-form');
    var coordinateInput = document.getElementById('reroute-coordinates');
    var routeSelect = document.getElementById('route_id');
    var directionSelect = document.getElementById('direction');
    var statusBox = document.getElementById('reroute-status');
    var pointCount = document.getElementById('reroute-point-count');
    var directionLabel = document.getElementById('reroute-direction-label');
    var startButton = document.getElementById('reroute-start');
    var undoButton = document.getElementById('reroute-undo');
    var clearButton = document.getElementById('reroute-clear');
    var fitButton = document.getElementById('reroute-fit');
    var saveButton = document.getElementById('reroute-save');

    var map = L.map('reroute-map', {
        center: [config.mapCenter.lat, config.mapCenter.lng],
        zoom: 13,
        zoomControl: true
    });

    Sakay.MapTiles.attach(map);

    var originalLayer = L.layerGroup().addTo(map);
    var proposedLayer = L.layerGroup().addTo(map);
    var markerLayer = L.layerGroup().addTo(map);

    var proposed = (config.editingCoordinates || []).slice();
    var drawing = false;
    var proposedLine = L.polyline([], {
        color: '#ea580c',
        weight: 6,
        opacity: 0.92
    }).addTo(map);

    var isEditingActive = ['approved', 'published'].indexOf(
        (document.getElementById('status') || {}).value
    ) !== -1;

    if (isEditingActive && proposed.length >= 2) {
        proposedLine.setStyle({ color: '#15803d' });
    }

    function toLatLng(pair) {
        return [pair[1], pair[0]];
    }

    function fromLatLng(latlng) {
        return [Number(latlng.lng.toFixed(6)), Number(latlng.lat.toFixed(6))];
    }

    function setStatus(message, state) {
        statusBox.textContent = message;
        statusBox.className = 'editor-status' + (state ? ' is-' + state : '');
    }

    function selectedRoute() {
        var id = routeSelect.value;

        return routes.find(function (route) {
            return route.id === id;
        }) || null;
    }

    /** Draw the selected route's stored paths behind the drawing layer. */
    function renderOriginal() {
        originalLayer.clearLayers();

        var route = selectedRoute();
        var bounds = L.latLngBounds([]);

        if (!route) {
            setStatus('Select an existing route to see its current path, then draw the alternative.', 'error');
            return;
        }

        if (!route.variants || route.variants.length === 0) {
            setStatus(
                route.code + ' has no drawn path yet. Draw its normal loop in Route management first so commuters have a route to return to.',
                'error'
            );
            return;
        }

        var chosen = directionSelect.value;

        route.variants.forEach(function (variant) {
            var latlngs = (variant.coordinates || []).map(toLatLng);

            if (latlngs.length < 2) {
                return;
            }

            var primary = variant.direction === chosen;

            L.polyline(latlngs, {
                color: primary ? '#1d4ed8' : '#64748b',
                weight: primary ? 5 : 3,
                opacity: primary ? 0.85 : 0.45,
                dashArray: primary ? null : '6 6'
            }).bindTooltip(route.code + ' · ' + variant.direction, { sticky: true }).addTo(originalLayer);

            bounds.extend(L.latLngBounds(latlngs));
        });

        if (bounds.isValid()) {
            map.fitBounds(bounds.pad(0.2));
            setStatus('Original path shown. Press “Start drawing”, then click along the alternative roads.');
        }
    }

    function renderMarkers() {
        markerLayer.clearLayers();

        if (proposed.length === 0) {
            return;
        }

        L.circleMarker(toLatLng(proposed[0]), {
            radius: 7,
            color: '#9a3412',
            fillColor: '#fdba74',
            fillOpacity: 1,
            weight: 3
        }).bindTooltip('Alternative start').addTo(markerLayer);

        if (proposed.length > 1) {
            L.circleMarker(toLatLng(proposed[proposed.length - 1]), {
                radius: 7,
                color: '#9a3412',
                fillColor: '#ea580c',
                fillOpacity: 1,
                weight: 3
            }).bindTooltip('Alternative end').addTo(markerLayer);
        }
    }

    function sync() {
        proposedLine.setLatLngs(proposed.map(toLatLng));
        coordinateInput.value = JSON.stringify(proposed);
        pointCount.textContent = String(proposed.length);
        directionLabel.textContent = (directionSelect.value || '').replace(/^./, function (c) { return c.toUpperCase(); });

        undoButton.disabled = proposed.length === 0;
        clearButton.disabled = proposed.length === 0;
        fitButton.disabled = proposed.length < 2;
        saveButton.disabled = proposed.length < 2;

        renderMarkers();
    }

    function startDrawing() {
        drawing = true;
        map.getContainer().style.cursor = 'crosshair';
        startButton.disabled = true;
        startButton.textContent = 'Drawing…';
        setStatus('Drawing alternative: click along the roads the vehicle will use.');
    }

    function stopDrawing() {
        drawing = false;
        map.getContainer().style.cursor = '';
        startButton.disabled = false;
        startButton.textContent = proposed.length === 0 ? 'Start drawing' : 'Add more points';
    }

    routeSelect.addEventListener('change', function () {
        renderOriginal();
        sync();
    });

    directionSelect.addEventListener('change', function () {
        renderOriginal();
        sync();
    });

    map.on('click', function (event) {
        if (!drawing) {
            setStatus('Press “Start drawing” first, then click along the alternative roads.', 'error');
            return;
        }

        if (!selectedRoute()) {
            setStatus('Select the existing route this reroute belongs to first.', 'error');
            return;
        }

        proposed.push(fromLatLng(event.latlng));
        sync();
    });

    startButton.addEventListener('click', startDrawing);

    undoButton.addEventListener('click', function () {
        proposed.pop();
        sync();
        setStatus('Removed the last alternative point.');
    });

    clearButton.addEventListener('click', function () {
        if (!window.confirm('Clear the alternative path? Nothing is saved until you submit the form.')) {
            return;
        }

        proposed = [];
        proposedLine.setLatLngs([]);
        stopDrawing();
        sync();
        setStatus('Alternative path cleared. The original route is untouched.');
    });

    fitButton.addEventListener('click', function () {
        if (proposed.length >= 2) {
            map.fitBounds(proposedLine.getBounds().pad(0.2));
        }
    });

    form.addEventListener('submit', function (event) {
        if (!selectedRoute()) {
            event.preventDefault();
            setStatus('Select the existing route this reroute belongs to.', 'error');
            return;
        }

        if (proposed.length < 2) {
            event.preventDefault();
            setStatus('Draw at least two points along the alternative roads before saving.', 'error');
            return;
        }

        coordinateInput.value = JSON.stringify(proposed);
    });

    renderOriginal();
    sync();
})();

/*
 * Map-based loop route builder.
 *
 * The administrator clicks along the roads; each click adds a point to one
 * continuous path. The final point must return near the first so the route is
 * a usable loop. Optional OSRM snapping can move the drawn points onto roads,
 * and a direction arrow shows the travel order.
 */
(function () {
    'use strict';

    var configElement = document.getElementById('route-builder-config');
    var mapElement = document.getElementById('builder-map');

    if (!configElement || !mapElement || !window.L) {
        return;
    }

    var config = JSON.parse(configElement.textContent);
    var form = document.getElementById('route-create-form');
    var coordinateInput = document.getElementById('route-coordinates');
    var statusBox = document.getElementById('builder-status');
    var pointCount = document.getElementById('builder-point-count');
    var lengthLabel = document.getElementById('builder-length');
    var loopLabel = document.getElementById('builder-loop');
    var startButton = document.getElementById('builder-start');
    var undoButton = document.getElementById('builder-undo');
    var closeButton = document.getElementById('builder-close');
    var clearButton = document.getElementById('builder-clear');
    var fitButton = document.getElementById('builder-fit');
    var snapButton = document.getElementById('builder-snap');
    var saveButton = document.getElementById('builder-save');

    var map = L.map('builder-map', {
        center: [config.mapCenter.lat, config.mapCenter.lng],
        zoom: 14,
        zoomControl: true
    });

    Sakay.MapTiles.attach(map);

    var coordinates = [];
    var drawing = false;
    var markerLayer = L.layerGroup().addTo(map);
    var arrowLayer = L.layerGroup().addTo(map);
    var suggestionLayer = L.layerGroup().addTo(map);

    var polyline = L.polyline([], {
        color: '#c2410c',
        weight: 5,
        opacity: 0.9
    }).addTo(map);

    /** GeoJSON [lng, lat] to Leaflet [lat, lng]. */
    function toLatLng(pair) {
        return [pair[1], pair[0]];
    }

    /** Leaflet [lat, lng] to stored GeoJSON [lng, lat]. */
    function fromLatLng(latlng) {
        return [Number(latlng.lng.toFixed(6)), Number(latlng.lat.toFixed(6))];
    }

    function setStatus(message, state) {
        statusBox.textContent = message;
        statusBox.className = 'editor-status' + (state ? ' is-' + state : '');
    }

    /** Great-circle distance between two [lng, lat] pairs, in metres. */
    function metresBetween(a, b) {
        var radius = 6371000;
        var toRad = Math.PI / 180;
        var latA = a[1] * toRad;
        var latB = b[1] * toRad;
        var dLat = (b[1] - a[1]) * toRad;
        var dLng = (b[0] - a[0]) * toRad;
        var value = Math.sin(dLat / 2) * Math.sin(dLat / 2)
            + Math.cos(latA) * Math.cos(latB) * Math.sin(dLng / 2) * Math.sin(dLng / 2);

        return 2 * radius * Math.asin(Math.min(1, Math.sqrt(value)));
    }

    function totalLength() {
        var total = 0;

        for (var i = 1; i < coordinates.length; i++) {
            total += metresBetween(coordinates[i - 1], coordinates[i]);
        }

        return total;
    }

    function isClosed() {
        if (coordinates.length < 3) {
            return false;
        }

        var first = coordinates[0];
        var last = coordinates[coordinates.length - 1];

        return metresBetween(first, last) <= config.loopCloseMetres;
    }

    function formatDistance(metres) {
        if (metres >= 1000) {
            return (metres / 1000).toFixed(2) + ' km';
        }

        return Math.round(metres) + ' m';
    }

    /** Bearing in degrees between two [lng, lat] pairs, for arrow rotation. */
    function bearing(a, b) {
        var toRad = Math.PI / 180;
        var y = Math.sin((b[0] - a[0]) * toRad) * Math.cos(b[1] * toRad);
        var x = Math.cos(a[1] * toRad) * Math.sin(b[1] * toRad)
            - Math.sin(a[1] * toRad) * Math.cos(b[1] * toRad) * Math.cos((b[0] - a[0]) * toRad);

        return (Math.atan2(y, x) * 180 / Math.PI + 360) % 360;
    }

    /** Draw start/end dots and a few direction arrows along the loop. */
    function renderMarkers() {
        markerLayer.clearLayers();
        arrowLayer.clearLayers();

        if (coordinates.length === 0) {
            return;
        }

        L.circleMarker(toLatLng(coordinates[0]), {
            radius: 8,
            color: '#7a5a0c',
            fillColor: '#f5b942',
            fillOpacity: 1,
            weight: 3
        }).bindTooltip('Loop start', { direction: 'top' }).addTo(markerLayer);

        if (coordinates.length > 1) {
            L.circleMarker(toLatLng(coordinates[coordinates.length - 1]), {
                radius: 7,
                color: '#14507f',
                fillColor: '#2f7fbb',
                fillOpacity: 0.95,
                weight: 3
            }).bindTooltip(isClosed() ? 'Loop end (closed)' : 'Last point', { direction: 'top' }).addTo(markerLayer);
        }

        if (coordinates.length < 2) {
            return;
        }

        var step = Math.max(1, Math.floor((coordinates.length - 1) / 3));

        for (var i = step; i < coordinates.length; i += step) {
            var angle = bearing(coordinates[i - 1], coordinates[i]);

            L.marker(toLatLng(coordinates[i]), {
                interactive: false,
                icon: L.divIcon({
                    className: '',
                    html: '<span class="route-arrow" style="transform: rotate(' + angle + 'deg)">➤</span>',
                    iconSize: [18, 18],
                    iconAnchor: [9, 9]
                }),
                zIndexOffset: 300
            }).addTo(arrowLayer);
        }
    }

    /** Mirror coordinates into the form and refresh the live summary. */
    function sync() {
        polyline.setLatLngs(coordinates.map(toLatLng));
        coordinateInput.value = JSON.stringify(coordinates);
        pointCount.textContent = String(coordinates.length);
        lengthLabel.textContent = formatDistance(totalLength());
        loopLabel.textContent = isClosed() ? 'Closed' : 'Not closed';
        loopLabel.className = isClosed() ? 'is-ok' : 'is-warning';
        undoButton.disabled = coordinates.length === 0;
        clearButton.disabled = coordinates.length === 0;
        closeButton.disabled = coordinates.length < 3 || isClosed();
        fitButton.disabled = coordinates.length < 2;
        saveButton.disabled = coordinates.length < 3;

        renderMarkers();
    }

    function startDrawing() {
        drawing = true;
        map.getContainer().style.cursor = 'crosshair';
        startButton.disabled = true;
        startButton.textContent = 'Drawing…';
        setStatus('Drawing: click each road bend. Use “Close loop” to return to the start, then save.');
    }

    function stopDrawing() {
        drawing = false;
        map.getContainer().style.cursor = '';
        startButton.disabled = false;
        startButton.textContent = coordinates.length === 0 ? 'Start drawing' : 'Add more points';
    }

    map.on('click', function (event) {
        if (!drawing) {
            setStatus('Press “Start drawing” first, then click along the roads.', 'error');
            return;
        }

        coordinates.push(fromLatLng(event.latlng));
        sync();
    });

    startButton.addEventListener('click', startDrawing);

    undoButton.addEventListener('click', function () {
        coordinates.pop();
        sync();
        setStatus('Removed the last point.');
    });

    closeButton.addEventListener('click', function () {
        if (coordinates.length < 3) {
            return;
        }

        coordinates.push(coordinates[0].slice());
        sync();
        setStatus('Loop closed back to the starting point. Adjust points if the closing line does not follow a road.', 'ok');
    });

    clearButton.addEventListener('click', function () {
        if (!window.confirm('Clear the drawn loop? Nothing is saved until you submit the form.')) {
            return;
        }

        coordinates = [];
        stopDrawing();
        sync();
        setStatus('Loop cleared.');
    });

    fitButton.addEventListener('click', function () {
        if (coordinates.length >= 2) {
            map.fitBounds(polyline.getBounds().pad(0.2));
        }
    });

    if (snapButton) {
        snapButton.addEventListener('click', async function () {
            if (coordinates.length < 2) {
                setStatus('Draw at least two points before snapping to roads.', 'error');
                return;
            }

            snapButton.disabled = true;
            setStatus('Asking the road service to follow the streets…');

            try {
                var response = await fetch(config.snapUrl, {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'Accept': 'application/json',
                        'X-CSRF-TOKEN': config.csrf
                    },
                    body: JSON.stringify({ coordinates: coordinates })
                });
                var data = await response.json();

                if (!response.ok || !data.available) {
                    setStatus(data.message || 'Road snapping is unavailable. Keep drawing along the roads.', 'error');
                    return;
                }

                if (!window.confirm('Replace the drawn points with the road-followed path? Review the result before saving.')) {
                    return;
                }

                suggestionLayer.clearLayers();
                coordinates = data.coordinates.slice();
                sync();
                setStatus('Road-followed path applied. Review it and close the loop if needed.', 'ok');
            } catch (error) {
                setStatus('Road snapping could not be reached. Manual drawing still works.', 'error');
            } finally {
                snapButton.disabled = false;
            }
        });
    }

    form.addEventListener('submit', function (event) {
        if (coordinates.length < 3) {
            event.preventDefault();
            setStatus('Draw at least three points along the roads.', 'error');
            return;
        }

        if (!isClosed()) {
            var close = window.confirm(
                'This route does not return to its start. Close the loop now? The last point will be connected back to the first.'
            );

            if (!close) {
                event.preventDefault();
                setStatus('A loop route must return to its starting area. Use “Close loop” before saving.', 'error');
                return;
            }

            coordinates.push(coordinates[0].slice());
            sync();
        }

        coordinateInput.value = JSON.stringify(coordinates);
    });

    sync();
})();

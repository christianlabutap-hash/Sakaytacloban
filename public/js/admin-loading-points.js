/*
 * Admin map for pinning loading and unloading points.
 *
 * Clicking the map records the exact curbside coordinates. Existing points and
 * landmarks are drawn only to help personnel place a new pin; nothing here calls
 * the transportation data store directly.
 */
(function () {
    'use strict';

    var configElement = document.getElementById('loading-points-config');

    if (!configElement || !window.L) {
        return;
    }

    var config = JSON.parse(configElement.textContent);

    var mapElement = document.getElementById('loading-point-map');
    var form = document.getElementById('loading-point-form');
    var nameInput = document.getElementById('lp-name');
    var kindInput = document.getElementById('lp-kind');
    var landmarkInput = document.getElementById('lp-landmark');
    var latInput = document.getElementById('lp-lat');
    var lngInput = document.getElementById('lp-lng');
    var hint = document.getElementById('loading-point-hint');
    var useLandmark = document.getElementById('loading-point-use-landmark');

    if (!mapElement || !form || !latInput || !lngInput) {
        return;
    }

    var COLOURS = {
        loading: '#d99a16',
        unloading: '#2f7fbb',
        both: '#155447'
    };

    var map = L.map(mapElement, {
        center: [config.center.lat, config.center.lng],
        zoom: 14,
        zoomControl: true
    });

    Sakay.MapTiles.attach(map);

    var picking = L.layerGroup().addTo(map);
    var landmarksLayer = L.layerGroup().addTo(map);
    var pointsLayer = L.layerGroup().addTo(map);

    /** Rough distance in metres, used to suggest the nearest landmark. */
    function metres(fromLat, fromLng, toLat, toLng) {
        var earthRadius = 6371000;
        var latDelta = (toLat - fromLat) * Math.PI / 180;
        var lngDelta = (toLng - fromLng) * Math.PI / 180;
        var a = Math.sin(latDelta / 2) * Math.sin(latDelta / 2) +
            Math.cos(fromLat * Math.PI / 180) * Math.cos(toLat * Math.PI / 180) *
            Math.sin(lngDelta / 2) * Math.sin(lngDelta / 2);

        return 2 * earthRadius * Math.asin(Math.min(1, Math.sqrt(a)));
    }

    /** Closest landmark to a clicked point, or null when none are configured. */
    function nearestLandmark(lat, lng) {
        var best = null;

        (config.landmarks || []).forEach(function (landmark) {
            if (typeof landmark.lat !== 'number' || typeof landmark.lng !== 'number') {
                return;
            }

            var distance = metres(lat, lng, landmark.lat, landmark.lng);

            if (!best || distance < best.metres) {
                best = { landmark: landmark, metres: distance };
            }
        });

        return best;
    }

    /** Show the clicked coordinates and nearest landmark in the on-page hint. */
    function setHint(lat, lng) {
        var nearest = nearestLandmark(lat, lng);

        if (!hint) {
            return;
        }

        hint.textContent = 'Pinned ' + lat.toFixed(6) + ', ' + lng.toFixed(6) +
            (nearest
                ? ' — about ' + Math.round(nearest.metres) + ' m from ' + nearest.landmark.name + '.'
                : '.');
    }

    /**
     * Write a picked point into the hidden lat/lng fields, move the pin and
     * optionally recenter. This is what the form submits.
     */
    function setPicked(lat, lng, focus) {
        latInput.value = lat.toFixed(6);
        lngInput.value = lng.toFixed(6);
        picking.clearLayers();

        L.circleMarker([lat, lng], {
            radius: 9,
            color: '#7a3d0c',
            weight: 3,
            fillColor: '#f2803c',
            fillOpacity: 1
        }).bindPopup('New pinned point').addTo(picking);

        if (focus !== false) {
            map.setView([lat, lng], Math.max(map.getZoom(), 15));
        }

        setHint(lat, lng);
    }

    map.on('click', function (event) {
        setPicked(event.latlng.lat, event.latlng.lng);
    });

    // Landmarks give personnel a starting position when the exact curb is easier
    // to describe from a known building or terminal.
    (config.landmarks || []).forEach(function (landmark) {
        if (typeof landmark.lat !== 'number' || typeof landmark.lng !== 'number') {
            return;
        }

        L.circleMarker([landmark.lat, landmark.lng], {
            radius: 4,
            color: '#5b6b61',
            weight: 1,
            fillColor: '#9aa79f',
            fillOpacity: 0.9
        })
            .bindTooltip(landmark.name + (landmark.barangay ? ' · ' + landmark.barangay : ''), {
                direction: 'top',
                offset: [0, -4]
            })
            .on('click', function () {
                if (landmarkInput) {
                    landmarkInput.value = landmark.id;
                }

                setPicked(landmark.lat, landmark.lng);
                hint.textContent = 'Starting from ' + landmark.name +
                    '. Tap the exact curbside spot where vehicles stop.';
            })
            .addTo(landmarksLayer);
    });

    (config.points || []).forEach(function (point) {
        if (typeof point.lat !== 'number' || typeof point.lng !== 'number') {
            return;
        }

        L.circleMarker([point.lat, point.lng], {
            radius: 8,
            color: COLOURS[point.kind] || COLOURS.both,
            weight: 3,
            fillColor: COLOURS[point.kind] || COLOURS.both,
            fillOpacity: 0.35
        })
            .bindPopup(
                '<strong>' + (point.name || 'Loading point') + '</strong><br>' +
                (config.kinds[point.kind] || 'Loading and unloading') +
                (point.barangay ? '<br>' + point.barangay : '') +
                (point.description ? '<br><em>' + point.description + '</em>' : '')
            )
            .addTo(pointsLayer);
    });

    if (useLandmark) {
        useLandmark.addEventListener('click', function () {
            if (!landmarkInput || !landmarkInput.value) {
                hint.textContent = 'Choose a landmark first.';
                return;
            }

            var option = landmarkInput.options[landmarkInput.selectedIndex];
            var lat = parseFloat(option.dataset.lat);
            var lng = parseFloat(option.dataset.lng);

            if (!isFinite(lat) || !isFinite(lng)) {
                hint.textContent = 'That landmark has no saved coordinates. Tap the map instead.';
                return;
            }

            setPicked(lat, lng);
            hint.textContent = 'Starting from ' + option.textContent.trim() +
                '. Tap the exact curbside spot where vehicles stop.';
        });
    }

    if (landmarkInput) {
        landmarkInput.addEventListener('change', function () {
            var option = landmarkInput.options[landmarkInput.selectedIndex];
            var lat = parseFloat(option.dataset.lat);
            var lng = parseFloat(option.dataset.lng);

            if (isFinite(lat) && isFinite(lng)) {
                setPicked(lat, lng);
            }
        });
    }

    if (latInput.value && lngInput.value) {
        var savedLat = parseFloat(latInput.value);
        var savedLng = parseFloat(lngInput.value);

        if (isFinite(savedLat) && isFinite(savedLng)) {
            setPicked(savedLat, savedLng);
        }
    }
})();

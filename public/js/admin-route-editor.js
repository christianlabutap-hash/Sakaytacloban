/*
 * TOMECO route map editor.
 *
 * Manual drawing is the primary tool: click along the actual road, drag points
 * to adjust, undo, and save a draft. Optional OSRM snapping only suggests a
 * path; personnel must accept or reject it and then verify the route.
 */
(function () {
    'use strict';

    var configElement = document.getElementById('editor-config');

    if (!configElement || !window.L) {
        return;
    }

    var config = JSON.parse(configElement.textContent);
    var mapElement = document.getElementById('editor-map');

    if (!mapElement) {
        return;
    }

    var coordinateInput = document.getElementById('coordinates-input');
    var countElement = document.getElementById('coordinate-count');
    var statusBox = document.getElementById('editor-status');
    var form = document.getElementById('geometry-form');
    var stopsInputs = document.getElementById('stops-inputs');
    var stopList = document.getElementById('stop-order-list');
    var stopPicker = document.getElementById('stop-picker');
    var addStopButton = document.getElementById('add-stop');
    var stopOrderEmpty = document.getElementById('stop-order-empty');
    var stopOrder = (config.initialStops || []).slice();
    var allLandmarks = config.allLandmarks || [];
    var stopLandmarks = config.stopLandmarks || [];
    var landmarkNames = {};
    var landmarkById = {};

    allLandmarks.concat(stopLandmarks).forEach(function (landmark) {
        landmarkNames[landmark.id] = landmark.name;
        landmarkById[landmark.id] = landmark;
    });

    var map = L.map('editor-map', {
        center: [config.mapCenter.lat, config.mapCenter.lng],
        zoom: 14,
        zoomControl: true
    });

    Sakay.MapTiles.attach(map);

    var coordinates = Array.isArray(config.initialCoordinates) ? config.initialCoordinates.slice() : [];
    var drawing = false;
    var suggestion = null;

    // Every mapped landmark stays visible so TOMECO can click the places the
    // vehicle serves without hunting through the stop picker.
    var landmarkLayer = L.layerGroup().addTo(map);
    var stopMarkerLayer = L.layerGroup().addTo(map);
    var landmarkDots = {};

    allLandmarks.forEach(function (landmark) {
        if (typeof landmark.lat !== 'number' || typeof landmark.lng !== 'number') {
            return;
        }

        var dot = L.circleMarker([landmark.lat, landmark.lng], {
            radius: 6,
            color: '#269DD6',
            weight: 2,
            fillColor: '#ffffff',
            fillOpacity: 0.95
        })
            .bindTooltip(landmark.name + (landmark.barangay ? ' · ' + landmark.barangay : ''), {
                direction: 'top',
                offset: [0, -4]
            })
            .addTo(landmarkLayer);

        dot.on('click', function (event) {
            L.DomEvent.stopPropagation(event);
            toggleStop(landmark.id);
        });

        landmarkDots[landmark.id] = dot;
    });

    var polyline = L.polyline(toLatLngs(coordinates), {
        color: '#269DD6',
        weight: 5,
        opacity: 0.9
    }).addTo(map);

    /** Convert stored GeoJSON [lng, lat] pairs to Leaflet [lat, lng]. */
    function toLatLngs(pairs) {
        return pairs.map(function (pair) {
            return [pair[1], pair[0]];
        });
    }

    /** Convert Leaflet [lat, lng] back to GeoJSON [lng, lat] for saving. */
    function fromLatLngs(latlngs) {
        return latlngs.map(function (latlng) {
            return [Number(latlng.lng.toFixed(6)), Number(latlng.lat.toFixed(6))];
        });
    }

    /** Update the editor's status line (state controls its styling). */
    function setStatus(message, state) {
        statusBox.textContent = message;
        statusBox.className = 'editor-status' + (state ? ' is-' + state : '');
    }

    /**
     * Mirror the current coordinates into the hidden form field, redraw the
     * polyline and update the point counter. It does not toggle the save
     * button; too-short paths are caught by the submit-time guard instead.
     */
    function sync() {
        polyline.setLatLngs(toLatLngs(coordinates));
        coordinateInput.value = JSON.stringify(coordinates);
        countElement.textContent = String(coordinates.length);

        if (coordinates.length > 0) {
            polyline.addTo(map);
        } else {
            polyline.remove();
        }

        if (coordinates.length >= 2) {
            var bounds = polyline.getBounds();
            if (bounds.isValid()) {
                // Keep the current view; fitting is available through the zoom button.
            }
        }
    }

    /**
     * Rebuild the hidden "stops[]" inputs in travel order. The view always
     * submits a "stops_submitted" marker alongside them, which is what tells
     * the backend an empty list was intentional rather than omitted.
     */
    function syncStops() {
        stopsInputs.innerHTML = '';

        stopOrder.forEach(function (stopId) {
            var input = document.createElement('input');
            input.type = 'hidden';
            input.name = 'stops[]';
            input.value = stopId;
            stopsInputs.appendChild(input);
        });
    }

    /** Build a small button for reordering or removing a stop. */
    function stopControl(label, title, handler) {
        var button = document.createElement('button');
        button.type = 'button';
        button.className = 'stop-order-button';
        button.textContent = label;
        button.title = title;
        button.setAttribute('aria-label', title);
        button.addEventListener('click', handler);

        return button;
    }

    /** Add a landmark to the stop order, or remove it when already present. */
    function toggleStop(stopId) {
        if (drawing || pointMode) {
            setStatus('Finish drawing or placing points before changing the stop order.', 'error');
            return;
        }

        var index = stopOrder.indexOf(stopId);

        if (index === -1) {
            stopOrder.push(stopId);
        } else {
            stopOrder.splice(index, 1);
        }

        renderStops();
        setStatus((index === -1 ? 'Added ' : 'Removed ') + (landmarkNames[stopId] || stopId) +
            ' in the stop order. Drag or click arrows to set the travel order, then save.', 'ok');
    }

    /** Redraw the numbered stop markers on the map in travel order. */
    function renderStopMarkers() {
        stopMarkerLayer.clearLayers();

        stopOrder.forEach(function (stopId, index) {
            var landmark = landmarkById[stopId] || stopLandmarks.find(function (item) {
                return item.id === stopId;
            });

            if (!landmark || typeof landmark.lat !== 'number' || typeof landmark.lng !== 'number') {
                return;
            }

            L.marker([landmark.lat, landmark.lng], {
                icon: L.divIcon({
                    html: '<span class="stop-number">' + (index + 1) + '</span>',
                    className: '',
                    iconSize: [22, 22],
                    iconAnchor: [11, 11]
                }),
                zIndexOffset: 600
            })
                .bindTooltip('Stop ' + (index + 1) + ' · ' + (landmark.name || stopId) + ' — click the landmark dot to remove', {
                    direction: 'top',
                    offset: [0, -8]
                })
                .addTo(stopMarkerLayer);
        });

        allLandmarks.forEach(function (landmark) {
            var dot = landmarkDots[landmark.id];

            if (!dot) {
                return;
            }

            var active = stopOrder.indexOf(landmark.id) !== -1;
            dot.setStyle({
                radius: active ? 7 : 6,
                color: active ? '#7a5a0c' : '#269DD6',
                fillColor: active ? '#f5b942' : '#ffffff'
            });
        });
    }

    /**
     * Render the ordered stop list with drag handles and move/remove buttons,
     * then refresh hidden inputs, numbered map markers and the empty hint.
     */
    function renderStops() {
        if (!stopList) {
            return;
        }

        stopList.innerHTML = '';

        stopOrder.forEach(function (stopId, index) {
            var name = landmarkNames[stopId] || stopId;
            var item = document.createElement('li');
            item.className = 'stop-order-item';
            item.draggable = true;
            item.dataset.index = String(index);

            var handle = document.createElement('span');
            handle.className = 'stop-order-handle';
            handle.textContent = '⠿';
            handle.setAttribute('aria-hidden', 'true');

            var label = document.createElement('span');
            label.className = 'stop-order-name';
            label.textContent = name;
            label.appendChild(document.createTextNode(''));

            var position = document.createElement('small');
            position.textContent = 'stop ' + (index + 1);
            position.className = 'stop-order-position';
            label.appendChild(position);

            var controls = document.createElement('span');
            controls.className = 'stop-order-controls';
            controls.appendChild(stopControl('↑', 'Move ' + name + ' earlier', function () {
                moveStop(index, -1);
            }));
            controls.appendChild(stopControl('↓', 'Move ' + name + ' later', function () {
                moveStop(index, 1);
            }));
            controls.appendChild(stopControl('✕', 'Remove ' + name, function () {
                stopOrder.splice(index, 1);
                renderStops();
            }));

            item.appendChild(handle);
            item.appendChild(label);
            item.appendChild(controls);
            stopList.appendChild(item);
        });

        if (stopOrderEmpty) {
            stopOrderEmpty.style.display = stopOrder.length === 0 ? 'block' : 'none';
        }

        syncStops();
        renderStopMarkers();
    }

    /** Move a stop one position earlier (-1) or later (+1). */
    function moveStop(index, offset) {
        var target = index + offset;

        if (target < 0 || target >= stopOrder.length) {
            return;
        }

        var moved = stopOrder.splice(index, 1)[0];
        stopOrder.splice(target, 0, moved);
        renderStops();
        setStatus('Moved ' + (landmarkNames[moved] || moved) + ' to position ' + (target + 1) + '.', 'ok');
    }

    // HTML5 drag-and-drop reordering. dragIndex remembers the dragged row;
    // dropping over another row moves the stop to that position.
    if (stopList) {
        var dragIndex = null;

        stopList.addEventListener('dragstart', function (event) {
            var item = event.target.closest('li');

            if (!item) {
                return;
            }

            dragIndex = Number(item.dataset.index);
            item.classList.add('is-dragging');
            event.dataTransfer.effectAllowed = 'move';
            event.dataTransfer.setData('text/plain', String(dragIndex));
        });

        stopList.addEventListener('dragover', function (event) {
            if (dragIndex === null) {
                return;
            }

            event.preventDefault();
            event.dataTransfer.dropEffect = 'move';
        });

        stopList.addEventListener('drop', function (event) {
            event.preventDefault();
            var item = event.target.closest('li');

            if (!item || dragIndex === null) {
                dragIndex = null;
                return;
            }

            var toIndex = Number(item.dataset.index);

            if (toIndex !== dragIndex) {
                var moved = stopOrder.splice(dragIndex, 1)[0];
                stopOrder.splice(toIndex, 0, moved);
                renderStops();
                setStatus('Stop order updated. Save the path to keep the new order.', 'ok');
            }

            dragIndex = null;
        });

        stopList.addEventListener('dragend', function () {
            dragIndex = null;
            Array.prototype.forEach.call(stopList.children, function (item) {
                item.classList.remove('is-dragging');
            });
        });
    }

    // "Show landmarks" toggles the dot layer only; the stop order is unchanged.
    var showLandmarks = document.getElementById('show-landmarks');

    if (showLandmarks) {
        showLandmarks.addEventListener('change', function () {
            if (showLandmarks.checked) {
                map.addLayer(landmarkLayer);
            } else {
                map.removeLayer(landmarkLayer);
            }
        });
    }

    // Add the landmark selected in the picker to the end of the stop order,
    // rejecting duplicates so a stop appears only once.
    if (addStopButton && stopPicker) {
        addStopButton.addEventListener('click', function () {
            var stopId = stopPicker.value;

            if (!stopId) {
                return;
            }

            if (stopOrder.indexOf(stopId) !== -1) {
                setStatus('That stop is already in the list. Drag it into position instead.', 'error');
                return;
            }

            stopOrder.push(stopId);
            renderStops();
            setStatus('Added ' + (landmarkNames[stopId] || stopId) + ' at the end. Drag it into position.', 'ok');
        });
    }

    // Boarding and drop-off points -----------------------------------------
    var pointMode = null;
    var pointMarker = null;
    var pointForm = document.getElementById('point-form');
    var pointTypeInput = document.getElementById('point-type');
    var pointLatInput = document.getElementById('point-lat');
    var pointLngInput = document.getElementById('point-lng');
    var pointLandmarkSelect = document.getElementById('point-landmark');
    var pointNameInput = document.getElementById('point-name');
    var pointCoordinates = document.getElementById('point-coordinates');
    var stopLandmarks = config.stopLandmarks || [];
    var landmarkById = {};

    stopLandmarks.forEach(function (landmark) {
        landmarkById[landmark.id] = landmark;
    });

    /** Approximate metres between two coordinates for the point hint. */
    function metresBetween(latA, lngA, latB, lngB) {
        var earthRadius = 6371000;
        var toRad = Math.PI / 180;
        var dLat = (latB - latA) * toRad;
        var dLng = (lngB - lngA) * toRad;
        var a = Math.sin(dLat / 2) * Math.sin(dLat / 2) +
            Math.cos(latA * toRad) * Math.cos(latB * toRad) *
            Math.sin(dLng / 2) * Math.sin(dLng / 2);

        return 2 * earthRadius * Math.asin(Math.min(1, Math.sqrt(a)));
    }

    // Show points that already exist for this direction.
    (config.existingPoints || []).forEach(function (point) {
        var landmark = landmarkById[point.landmark_id];
        var lat = typeof point.lat === 'number' ? point.lat : (landmark ? landmark.lat : null);
        var lng = typeof point.lng === 'number' ? point.lng : (landmark ? landmark.lng : null);

        if (lat === null || lng === null) {
            return;
        }

        var isBoarding = point.point_type === 'boarding';

        L.circleMarker([lat, lng], {
            radius: 7,
            color: isBoarding ? '#8a6412' : '#14507f',
            fillColor: isBoarding ? '#f5b942' : '#2f7fbb',
            fillOpacity: 0.95,
            weight: 2
        })
            .bindTooltip((isBoarding ? 'Boarding' : 'Drop-off') + ' · ' + (point.name || ''), { direction: 'top' })
            .addTo(map);
    });

    /** Leave point-placement mode and restore normal map drawing. */
    function cancelPointMode() {
        pointMode = null;

        if (pointMarker) {
            pointMarker.remove();
            pointMarker = null;
        }

        if (pointForm) {
            pointForm.style.display = 'none';
        }

        map.getContainer().style.cursor = '';
    }

    /**
     * Enter boarding/drop-off placement mode. The next map click picks the
     * coordinates and prefills the point form; nothing is saved until the form
     * is submitted.
     */
    function enterPointMode(type) {
        if (!pointForm) {
            setStatus('Save the stop list before placing points.', 'error');
            return;
        }

        // Placing a point is mutually exclusive with drawing a path.
        drawing = false;
        finishButton.disabled = true;
        startButton.disabled = false;
        pointMode = type;
        map.getContainer().style.cursor = 'crosshair';
        setStatus('Click the map where the ' + (type === 'boarding' ? 'boarding' : 'drop-off') + ' point is, then fill in the details.');
    }

    /**
     * Handle a click in point mode: prefill coordinates and the nearest stop
     * landmark of this direction, then let personnel submit the point form.
     * There is no distance cut-off here; the backend validates the landmark.
     */
    function handlePointClick(latlng) {
        var lat = Number(latlng.lat.toFixed(6));
        var lng = Number(latlng.lng.toFixed(6));
        var nearest = null;
        var nearestMetres = Infinity;

        stopLandmarks.forEach(function (landmark) {
            var metres = metresBetween(lat, lng, landmark.lat, landmark.lng);

            if (metres < nearestMetres) {
                nearestMetres = metres;
                nearest = landmark;
            }
        });

        if (!nearest) {
            setStatus('No stop landmark is available for this direction. Add stops and save the path first.', 'error');
            return;
        }

        if (pointMarker) {
            pointMarker.remove();
        }

        pointMarker = L.circleMarker([lat, lng], {
            radius: 9,
            color: '#7a5a0c',
            fillColor: pointMode === 'boarding' ? '#f5b942' : '#2f7fbb',
            fillOpacity: 1,
            weight: 3
        }).addTo(map);

        pointTypeInput.value = pointMode;
        pointLatInput.value = lat;
        pointLngInput.value = lng;

        if (pointLandmarkSelect) {
            pointLandmarkSelect.value = nearest.id;
        }

        pointNameInput.value = (pointMode === 'boarding' ? 'Boarding point near ' : 'Drop-off point near ') + nearest.name;
        pointCoordinates.textContent = 'Clicked at ' + lat.toFixed(6) + ', ' + lng.toFixed(6) +
            ' · nearest stop: ' + nearest.name + ' (' + Math.round(nearestMetres) + ' m away) — adjust the landmark if needed.';

        pointForm.style.display = 'block';
        setStatus('Fill in the point details and save.', 'ok');
    }

    var placeBoarding = document.getElementById('place-boarding');
    var placeDropoff = document.getElementById('place-dropoff');
    var pointCancel = document.getElementById('point-cancel');

    if (placeBoarding) {
        placeBoarding.addEventListener('click', function () { enterPointMode('boarding'); });
    }

    if (placeDropoff) {
        placeDropoff.addEventListener('click', function () { enterPointMode('dropoff'); });
    }

    if (pointCancel) {
        pointCancel.addEventListener('click', function () {
            cancelPointMode();
            setStatus('Point placement cancelled.');
        });
    }

    // Drawing ---------------------------------------------------------------
    var startButton = document.getElementById('start-drawing');
    var finishButton = document.getElementById('finish-drawing');

    /** Start a fresh path, discarding any unsaved points. */
    function startDrawing() {
        if (drawing) {
            return;
        }

        if (pointMode) {
            cancelPointMode();
        }

        drawing = true;
        coordinates = [];
        sync();
        map.getContainer().style.cursor = 'crosshair';
        startButton.disabled = true;
        finishButton.disabled = false;
        setStatus('Drawing mode: click along the road for each bend. Press Finish when the path is complete.');
    }

    /** End drawing and confirm the path has at least two points. */
    function finishDrawing() {
        drawing = false;
        map.getContainer().style.cursor = '';
        startButton.disabled = false;
        finishButton.disabled = true;

        if (coordinates.length < 2) {
            setStatus('A path needs at least two points. Draw again or clear the path.', 'error');
            return;
        }

        setStatus('Path drawn with ' + coordinates.length + ' points. Drag points to adjust, or save the draft.', 'ok');
    }

    map.on('click', function (event) {
        if (pointMode) {
            handlePointClick(event.latlng);
            return;
        }

        if (!drawing) {
            return;
        }

        coordinates.push([
            Number(event.latlng.lng.toFixed(6)),
            Number(event.latlng.lat.toFixed(6))
        ]);
        sync();
    });

    startButton.addEventListener('click', startDrawing);
    finishButton.addEventListener('click', finishDrawing);

    // Editing ---------------------------------------------------------------
    var editButton = document.getElementById('edit-path');
    var editing = false;

    // Toggle Leaflet.pm vertex editing; drag/add/remove events all resync the
    // coordinates through handleEdited().
    editButton.addEventListener('click', function () {
        if (!window.L.PM) {
            setStatus('The editing plugin did not load. You can still clear the path and redraw it.', 'error');
            return;
        }

        if (coordinates.length < 2) {
            setStatus('Draw at least two points before editing.', 'error');
            return;
        }

        drawing = false;
        finishButton.disabled = true;
        startButton.disabled = false;

        editing = !editing;

        if (editing) {
            polyline.pm.enable({ allowSelfIntersection: false, limitMarkersToCount: 100 });
            polyline.pm.addControls && polyline.pm.addControls();
            map.on('pm:markerdragend', handleEdited);
            map.on('pm:vertexadded', handleEdited);
            map.on('pm:vertexremoved', handleEdited);
            setStatus('Edit mode: drag the square points onto the road. Click "Drag points" again to stop editing.');
        } else {
            polyline.pm.disable();
            map.off('pm:markerdragend', handleEdited);
            map.off('pm:vertexadded', handleEdited);
            map.off('pm:vertexremoved', handleEdited);
            setStatus('Edit mode off. The path is ready to save.', 'ok');
        }
    });

    /** Read edited vertices back from Leaflet and convert them to GeoJSON. */
    function handleEdited() {
        coordinates = fromLatLngs(polyline.getLatLngs());
        sync();
    }

    /** Remove the most recently added point. */
    document.getElementById('undo-point').addEventListener('click', function () {
        if (coordinates.length === 0) {
            return;
        }

        coordinates.pop();
        sync();
        setStatus('Removed the last point. ' + coordinates.length + ' points remain.');
    });

    /** Clear the drawn path after confirmation; stored data is untouched. */
    document.getElementById('reset-path').addEventListener('click', function () {
        if (!window.confirm('Clear the drawn path? The stored path is unchanged until you save.')) {
            return;
        }

        coordinates = [];
        drawing = false;
        finishButton.disabled = true;
        startButton.disabled = false;
        polyline.remove();
        sync();
        setStatus('Path cleared. Draw a new one or reload the page to restore the stored path.');
    });

    /** Zoom to the drawn path, or back to the map centre when it is empty. */
    document.getElementById('fit-path').addEventListener('click', function () {
        if (coordinates.length >= 2) {
            map.fitBounds(polyline.getBounds().pad(0.2));
        } else {
            map.setView([config.mapCenter.lat, config.mapCenter.lng], 14);
        }
    });

    // Snapping --------------------------------------------------------------
    var snapButton = document.getElementById('request-snap');
    var acceptButton = document.getElementById('accept-snap');
    var rejectButton = document.getElementById('reject-snap');
    var snapActions = document.getElementById('snap-actions');
    var snapToggle = document.getElementById('snapping-toggle');

    /** Discard the OSRM-suggested overlay without touching the current path. */
    function removeSuggestion() {
        if (suggestion) {
            suggestion.remove();
            suggestion = null;
        }
        if (snapActions) {
            snapActions.style.display = 'none';
        }
    }

    // Ask the server-side OSRM wrapper for a suggestion. The current manual
    // path stays in place until the suggestion is explicitly accepted.
    if (snapButton) {
        snapButton.addEventListener('click', async function () {
            if (coordinates.length < 2) {
                setStatus('Draw at least two points before requesting a snapped path.', 'error');
                return;
            }

            if (snapToggle && !snapToggle.checked) {
                setStatus('Turn on "Enable snapped suggestion" first, or keep drawing manually.', 'error');
                return;
            }

            snapButton.disabled = true;
            setStatus('Requesting a suggested road-snapped path…');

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
                    setStatus(data.message || 'Road snapping is unavailable. Continue with manual drawing.', 'error');
                    return;
                }

                removeSuggestion();

                suggestion = L.polyline(toLatLngs(data.coordinates), {
                    color: '#1f7a64',
                    weight: 4,
                    dashArray: '6 6'
                }).addTo(map);

                snapActions.style.display = 'flex';
                setStatus(data.message + ' ' + data.coordinates.length + ' points suggested.', 'ok');
            } catch (error) {
                setStatus('Road snapping could not be reached. Manual drawing still works.', 'error');
            } finally {
                snapButton.disabled = false;
            }
        });
    }

    // Accepting replaces the drawn coordinates with the suggested ones; the
    // suggestion overlay is then removed and the path still needs saving.
    if (acceptButton) {
        acceptButton.addEventListener('click', function () {
            if (!suggestion) {
                return;
            }

            var latlngs = suggestion.getLatLngs();
            coordinates = fromLatLngs(latlngs);
            removeSuggestion();
            sync();
            setStatus('Suggestion accepted. Inspect the path and adjust points before saving.', 'ok');
        });
    }

    // Rejecting only discards the overlay; the manual path is unchanged.
    if (rejectButton) {
        rejectButton.addEventListener('click', function () {
            removeSuggestion();
            setStatus('Suggestion rejected. The manually drawn path is unchanged.', 'ok');
        });
    }

    // Saving ---------------------------------------------------------------
    // Client-side guard before the request: a variant needs at least two
    // points. The server re-validates the path, stops and role.
    form.addEventListener('submit', function (event) {
        if (coordinates.length < 2) {
            event.preventDefault();
            setStatus('Draw at least two points along the road before saving.', 'error');
            return;
        }

        if (editing && polyline.pm) {
            polyline.pm.disable();
        }

        sync();
        syncStops();
    });

    sync();
    renderStops();
})();

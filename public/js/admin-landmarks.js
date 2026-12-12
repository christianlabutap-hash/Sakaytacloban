/*
 * Landmark map for TOMECO personnel.
 *
 * Clicking the map places a draggable pin and fills the hidden latitude and
 * longitude fields, so coordinates are never typed by hand. The dialog then
 * asks for the name and an optional description and posts the same landmark
 * payload AdminLandmarkController already validates. Saved landmarks are drawn
 * as pins; clicking one reopens the dialog in edit mode.
 */
(function () {
    'use strict';

    var configElement = document.getElementById('landmark-map-config');

    if (!configElement || !window.L) {
        return;
    }

    var config = JSON.parse(configElement.textContent);
    var landmarks = config.landmarks || [];

    var mapElement = document.getElementById('landmark-map');
    var hint = document.getElementById('landmark-map-hint');
    var dialog = document.getElementById('landmark-dialog');
    var form = document.getElementById('landmark-form');
    var deleteForm = document.getElementById('landmark-delete-form');
    var latInput = document.getElementById('landmark-lat');
    var lngInput = document.getElementById('landmark-lng');
    var idInput = document.getElementById('landmark-id');
    var methodInput = document.getElementById('landmark-method');
    var nameInput = document.getElementById('landmark-name');
    var barangayInput = document.getElementById('landmark-barangay');
    var descriptionInput = document.getElementById('landmark-description');
    var aliasesInput = document.getElementById('landmark-aliases');
    var dialogTitle = document.getElementById('landmark-dialog-title');
    var dialogCoords = document.getElementById('landmark-dialog-coords');
    var saveButton = document.getElementById('landmark-save');
    var cancelButton = document.getElementById('landmark-cancel');

    if (!mapElement || !dialog || !form || !latInput || !lngInput || !nameInput) {
        return;
    }

    var map = L.map(mapElement, {
        center: [config.center.lat, config.center.lng],
        zoom: 14,
        zoomControl: true
    });

    Sakay.MapTiles.attach(map);

    var savedLayer = L.layerGroup().addTo(map);
    var draftMarker = null;
    var editingId = null;

    /** Rough straight-line distance in metres, for the nearest-place hint. */
    function metres(fromLat, fromLng, toLat, toLng) {
        var earthRadius = 6371000;
        var latDelta = (toLat - fromLat) * Math.PI / 180;
        var lngDelta = (toLng - fromLng) * Math.PI / 180;
        var a = Math.sin(latDelta / 2) * Math.sin(latDelta / 2) +
            Math.cos(fromLat * Math.PI / 180) * Math.cos(toLat * Math.PI / 180) *
            Math.sin(lngDelta / 2) * Math.sin(lngDelta / 2);

        return 2 * earthRadius * Math.asin(Math.min(1, Math.sqrt(a)));
    }

    /** Closest saved landmark to a point, ignoring the record being edited. */
    function nearestLandmark(lat, lng, ignoreId) {
        var best = null;

        landmarks.forEach(function (landmark) {
            if (landmark.id === ignoreId) {
                return;
            }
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

    /** Human-readable description of a pinned point, used in hints. */
    function describe(lat, lng, ignoreId) {
        var nearest = nearestLandmark(lat, lng, ignoreId);

        return lat.toFixed(6) + ', ' + lng.toFixed(6) +
            (nearest
                ? ' · about ' + Math.round(nearest.metres) + ' m from ' + nearest.landmark.name
                : '');
    }

    /** Write a picked point into the hidden fields and place the draft pin. */
    function setDraft(lat, lng, focus) {
        latInput.value = lat.toFixed(6);
        lngInput.value = lng.toFixed(6);

        if (draftMarker) {
            map.removeLayer(draftMarker);
        }

        draftMarker = L.marker([lat, lng], {
            icon: L.divIcon({
                html: '<div class="landmark-pin landmark-pin--draft"></div>',
                className: '',
                iconSize: [22, 22],
                iconAnchor: [11, 11]
            }),
            draggable: true,
            autoPan: true,
            keyboard: false,
            zIndexOffset: 1200
        }).addTo(map);

        draftMarker.on('dragend', function () {
            var position = draftMarker.getLatLng();
            setDraft(position.lat, position.lng, false);
        });

        if (dialogCoords) {
            dialogCoords.textContent = describe(lat, lng, editingId);
        }

        if (hint) {
            hint.textContent = 'Pinned ' + describe(lat, lng, editingId) +
                '. Drag the pin to adjust, then fill in the name below.';
        }

        if (focus !== false) {
            map.setView([lat, lng], Math.max(map.getZoom(), 16));
        }
    }

    /** Remove the unsaved pin when the dialog is dismissed. */
    function clearDraft() {
        if (draftMarker) {
            map.removeLayer(draftMarker);
            draftMarker = null;
        }
    }

    function openDialog(mode) {
        var isEdit = mode === 'edit';

        dialogTitle.textContent = isEdit ? 'Edit landmark' : 'Add a landmark';
        saveButton.textContent = isEdit ? 'Save changes' : 'Save landmark';
        methodInput.value = isEdit ? 'PUT' : 'POST';
        idInput.value = editingId || '';

        form.action = isEdit
            ? config.updateUrl.replace('__ID__', encodeURIComponent(editingId))
            : config.storeUrl;

        if (deleteForm) {
            if (isEdit) {
                deleteForm.hidden = false;
                deleteForm.action = config.deleteUrl.replace('__ID__', encodeURIComponent(editingId));
            } else {
                deleteForm.hidden = true;
                deleteForm.action = '';
            }
        }

        if (typeof dialog.showModal === 'function') {
            dialog.showModal();
        } else {
            dialog.setAttribute('open', '');
        }

        nameInput.focus();
    }

    /** Fill the dialog from a saved landmark and open it in edit mode. */
    function editLandmark(id) {
        var landmark = landmarks.find(function (item) { return item.id === id; });

        if (!landmark) {
            return;
        }

        editingId = landmark.id;
        nameInput.value = landmark.name || '';
        barangayInput.value = landmark.barangay || '';
        descriptionInput.value = landmark.description || '';
        aliasesInput.value = landmark.aliases || '';

        if (typeof landmark.lat === 'number' && typeof landmark.lng === 'number') {
            setDraft(landmark.lat, landmark.lng);
        }

        openDialog('edit');
    }

    /** Start a new landmark at the clicked point. */
    function addLandmark(lat, lng) {
        editingId = null;
        nameInput.value = '';
        barangayInput.value = '';
        descriptionInput.value = '';
        aliasesInput.value = '';

        setDraft(lat, lng);
        openDialog('create');
    }

    // Draw every saved landmark so personnel can see what already exists.
    landmarks.forEach(function (landmark) {
        if (typeof landmark.lat !== 'number' || typeof landmark.lng !== 'number') {
            return;
        }

        L.circleMarker([landmark.lat, landmark.lng], {
            radius: 7,
            color: '#155447',
            weight: 2,
            fillColor: '#2f9c7c',
            fillOpacity: 0.85,
            // Without this the click would also reach the map and start a new
            // landmark underneath the edit dialog.
            bubblingMouseEvents: false
        })
            .bindTooltip(
                landmark.name + (landmark.barangay ? ' · ' + landmark.barangay : ''),
                { direction: 'top', offset: [0, -6] }
            )
            .on('click', function () {
                editLandmark(landmark.id);
            })
            .addTo(savedLayer);
    });

    map.on('click', function (event) {
        addLandmark(event.latlng.lat, event.latlng.lng);
    });

    if (cancelButton) {
        cancelButton.addEventListener('click', function () {
            dialog.close();
        });
    }

    // Clicking the dimmed backdrop (the dialog element itself) closes it.
    dialog.addEventListener('click', function (event) {
        if (event.target === dialog) {
            dialog.close();
        }
    });

    dialog.addEventListener('close', function () {
        clearDraft();
        editingId = null;

        if (hint) {
            hint.textContent = 'Click anywhere on the map to place a new landmark, or click a saved pin to edit it.';
        }
    });

    // Delete and table buttons ask for confirmation before leaving the page.
    Array.prototype.forEach.call(document.querySelectorAll('form[data-confirm]'), function (node) {
        node.addEventListener('submit', function (event) {
            if (!window.confirm(node.dataset.confirm)) {
                event.preventDefault();
            }
        });
    });

    Array.prototype.forEach.call(document.querySelectorAll('[data-edit-landmark]'), function (button) {
        button.addEventListener('click', function () {
            editLandmark(button.dataset.editLandmark);
        });
    });

    // A failed validation reloads the page with the form input in the session
    // and the dialog closed. Reopen it with the icon in the database unchanged.
    if (config.hasErrors && latInput.value && lngInput.value) {
        var savedLat = parseFloat(latInput.value);
        var savedLng = parseFloat(lngInput.value);

        if (isFinite(savedLat) && isFinite(savedLng)) {
            editingId = idInput.value || null;

            if (editingId) {
                var existing = landmarks.find(function (item) { return item.id === editingId; });
                if (!existing) {
                    editingId = null;
                }
            }

            setDraft(savedLat, savedLng);
            openDialog(editingId ? 'edit' : 'create');
        }
    }
})();

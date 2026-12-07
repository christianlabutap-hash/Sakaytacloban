/*
 * Commuter planner bootstrap.
 *
 * Responsibilities: read the server-injected configuration, wire the search
 * fields, request GPS only on demand, call /api/journeys, and coordinate the
 * result list, detail panel and map.
 */
(function () {
    'use strict';

    var configElement = document.getElementById('planner-config');

    if (!configElement) {
        return;
    }

    var config = JSON.parse(configElement.textContent);
    var landmarks = config.landmarks || [];

    var form = document.getElementById('journey-form');
    var originInput = document.getElementById('origin-input');
    var originId = document.getElementById('origin-id');
    var destinationInput = document.getElementById('destination-input');
    var destinationId = document.getElementById('destination-id');
    var categoryInput = document.getElementById('category');
    var atInput = document.getElementById('at');
    var planButton = document.getElementById('plan-button');
    var statusBox = document.getElementById('planner-status');
    var noticesBox = document.getElementById('planner-notices');
    var resultsBox = document.getElementById('journey-results');
    var detailBox = document.getElementById('journey-detail');
    var sortBar = document.getElementById('journey-sort');
    var currentResults = null;
    var locationButton = document.getElementById('use-location');
    var pinButton = document.getElementById('pin-location');
    var destinationPinButton = document.getElementById('pin-destination');
    var originLatInput = document.getElementById('origin-lat');
    var originLngInput = document.getElementById('origin-lng');
    var destinationLatInput = document.getElementById('destination-lat');
    var destinationLngInput = document.getElementById('destination-lng');
    var originPin = null;
    var destinationPin = null;
    // Which end the commuter is picking on the map, or null when not pinning.
    var pinning = null;

    if (!form || !resultsBox || !detailBox) {
        return;
    }

    Sakay.Search.buildDatalist(landmarks, document.getElementById('landmark-options'));

    var originSearch = Sakay.Search.bind(originInput, originId, landmarks);
    var destinationSearch = Sakay.Search.bind(destinationInput, destinationId, landmarks);

    var mapView = null;
    if (window.L && document.getElementById('journey-map')) {
        mapView = Sakay.MapView.create('journey-map', {
            lat: config.mapCenter.lat,
            lng: config.mapCenter.lng,
            zoom: config.mapZoom
        });
    }

    /** Show a status line above the results (state drives its styling). */
    function setStatus(message, state) {
        statusBox.textContent = message;
        statusBox.className = 'planner-status' + (state ? ' is-' + state : '');
    }

    // Rush-hour and one-way road advisories come from the server with each
    // search. They are cleared on every new search so stale alerts never stay.
    /** Render rush-hour / one-way advisories returned with the plan. */
    function renderNotices(notices) {
        if (!noticesBox) {
            return;
        }

        noticesBox.innerHTML = '';

        (notices || []).forEach(function (notice) {
            var box = document.createElement('div');
            box.className = 'planner-notice planner-notice--' +
                (notice.kind === 'one_way' ? 'road' : 'rush');

            var title = document.createElement('strong');
            title.textContent = notice.title || '';

            var detail = document.createElement('p');
            detail.textContent = notice.detail || '';

            box.appendChild(title);
            box.appendChild(detail);
            noticesBox.appendChild(box);
        });
    }

    /** Remove a map pin and its hidden coordinate fields for one end. */
    function clearPin(target) {
        if (target === 'origin') {
            originPin = null;

            if (originLatInput) {
                originLatInput.value = '';
            }
            if (originLngInput) {
                originLngInput.value = '';
            }

            return;
        }

        destinationPin = null;

        if (destinationLatInput) {
            destinationLatInput.value = '';
        }
        if (destinationLngInput) {
            destinationLngInput.value = '';
        }
    }

    /**
     * Store a pin, update its hidden inputs, draw it on the map and label the
     * accuracy when the point came from GPS.
     */
    function setPin(target, lat, lng, accuracy, focus) {
        var isOrigin = target === 'origin';
        var pin = {
            lat: Number(lat.toFixed(6)),
            lng: Number(lng.toFixed(6)),
            accuracy: accuracy || null
        };
        var idInput = isOrigin ? originId : destinationId;
        var textInput = isOrigin ? originInput : destinationInput;
        var latInput = isOrigin ? originLatInput : destinationLatInput;
        var lngInput = isOrigin ? originLngInput : destinationLngInput;
        var nearest = Sakay.Location.nearest(pin.lat, pin.lng, landmarks);

        if (isOrigin) {
            originPin = pin;
        } else {
            destinationPin = pin;
        }

        if (idInput) {
            idInput.value = '';
        }
        if (textInput) {
            textInput.value = isOrigin ? 'Pinned starting spot' : 'Pinned destination';
        }
        if (latInput) {
            latInput.value = String(pin.lat);
        }
        if (lngInput) {
            lngInput.value = String(pin.lng);
        }

        if (mapView) {
            mapView.showPin(pin.lat, pin.lng,
                (isOrigin ? 'Your pinned starting spot' : 'Your pinned destination') +
                (nearest ? ' — about ' + Math.round(nearest.metres) + ' m from ' + nearest.landmark.name : ''),
                target,
                focus);
        }

        setStatus((isOrigin ? 'Starting spot' : 'Destination spot') + ' pinned' +
            (nearest ? ' about ' + Math.round(nearest.metres) + ' m from ' + nearest.landmark.name : '') +
            '. The planner will guide you to the nearest ' +
            (isOrigin ? 'loading' : 'unloading') + ' point on a route. Set the other end, then press Show me the way.', '');
    }

    if (originInput) {
        originInput.addEventListener('input', function () {
            if (originPin) {
                clearPin('origin');
            }
        });
    }

    if (destinationInput) {
        destinationInput.addEventListener('input', function () {
            if (destinationPin) {
                clearPin('destination');
            }
        });
    }

    if (mapView && typeof mapView.onClick === 'function') {
        mapView.onClick(function (lat, lng) {
            if (!pinning) {
                return;
            }

            var target = pinning;
            pinning = null;
            setPin(target, lat, lng);
        });
    }

    /** Wire an "use my location"-style button to request GPS for one end. */
    function bindPinButton(button, target, prompt) {
        if (!button) {
            return;
        }

        button.addEventListener('click', function () {
            if (pinning === target) {
                pinning = null;
                setStatus('Pin cancelled. Choose a landmark or press the pin button again.', '');
                return;
            }

            pinning = target;
            setStatus(prompt, 'loading');
            // Collapse the mobile sheet so the map is tappable; on desktop
            // this is a no-op.
            collapsePlannerSheet();
        });
    }

    bindPinButton(pinButton, 'origin',
        'Tap the map where you are standing or waiting, even between stops. The planner will point you to the nearest loading point on a route to your destination.');
    bindPinButton(destinationPinButton, 'destination',
        'Tap the map where you are going, even between stops. The planner will drop you at the nearest unloading point and tell you how far to walk.');

    // Swap both ends without discarding pins: text, hidden ids and coordinates
    // move together so the next search uses exactly what the form shows.
    var swapEndpoints = document.getElementById('swap-endpoints');
    if (swapEndpoints) {
        swapEndpoints.addEventListener('click', function () {
            var text = originInput.value;
            originInput.value = destinationInput.value;
            destinationInput.value = text;

            var id = originId.value;
            originId.value = destinationId.value;
            destinationId.value = id;

            if (originLatInput && destinationLatInput) {
                var lat = originLatInput.value;
                originLatInput.value = destinationLatInput.value;
                destinationLatInput.value = lat;
            }

            if (originLngInput && destinationLngInput) {
                var lng = originLngInput.value;
                originLngInput.value = destinationLngInput.value;
                destinationLngInput.value = lng;
            }

            var pin = originPin;
            originPin = destinationPin;
            destinationPin = pin;

            if (mapView && typeof mapView.clearPins === 'function') {
                mapView.clearPins();
                if (originPin) {
                    mapView.showPin(originPin.lat, originPin.lng, 'Your pinned starting spot', 'origin', false);
                }
                if (destinationPin) {
                    mapView.showPin(destinationPin.lat, destinationPin.lng, 'Your pinned destination', 'destination', false);
                }
            }

            setStatus('Starting point and destination swapped. Press Show me the way to update the journey.', '');
        });
    }

    // Expand/collapse the mobile bottom sheet. The handle is hidden on desktop.
    var sheetToggle = document.getElementById('planner-sheet-toggle');
    var plannerPanel = document.getElementById('planner-panel');

    function isMobileSheet() {
        return !!(sheetToggle && plannerPanel)
            && window.matchMedia('(max-width: 899px)').matches;
    }

    /** Collapse the mobile sheet so the map is free for a tap. */
    function collapsePlannerSheet() {
        if (!isMobileSheet() || plannerPanel.classList.contains('is-collapsed')) {
            return;
        }

        plannerPanel.classList.add('is-collapsed');
        sheetToggle.setAttribute('aria-expanded', 'false');
        // The handle scrolls with the content, so a collapsed sheet scrolled
        // mid-form would hide its own toggle.
        plannerPanel.scrollTop = 0;
    }

    function expandPlannerSheet() {
        if (!sheetToggle || !plannerPanel) {
            return;
        }

        plannerPanel.classList.remove('is-collapsed');
        sheetToggle.setAttribute('aria-expanded', 'true');
    }

    if (sheetToggle && plannerPanel) {
        sheetToggle.addEventListener('click', function () {
            if (plannerPanel.classList.contains('is-collapsed')) {
                expandPlannerSheet();
            } else {
                collapsePlannerSheet();
            }
        });
    }

    /** Value of the optional test-time field, or null when disabled/empty. */
    function currentJourneyTime() {
        if (config.allowTimeOverride && atInput && atInput.value) {
            return atInput.value;
        }
        return null;
    }

    /**
     * Submit the form to /api/journeys and hand the response to the results
     * renderer. Sends landmark ids when resolved, pins otherwise, and keeps
     * the URL in sync so a search can be shared.
     */
    async function planJourney() {
        var origin = originSearch.selected();
        var destination = destinationSearch.selected();

        if (!origin && !originPin) {
            setStatus('Choose a starting point from the landmark list, or pin your spot on the map.', 'error');
            originInput.focus();
            return;
        }

        if (!destination && !destinationPin) {
            setStatus('Choose a destination from the landmark list, or pin it on the map.', 'error');
            destinationInput.focus();
            return;
        }

        if (origin && destination && origin.id === destination.id) {
            setStatus('Your starting point and destination are the same place.', 'error');
            return;
        }

        setStatus('Finding journeys for ' + (origin ? origin.name : 'your pinned spot') +
            ' → ' + (destination ? destination.name : 'your pinned destination') + '…', 'loading');
        planButton.disabled = true;
        if (window.Sakay && Sakay.RouteResults && typeof Sakay.RouteResults.renderSkeleton === 'function') {
            Sakay.RouteResults.renderSkeleton(resultsBox, 3);
        } else {
            resultsBox.innerHTML = '';
        }
        detailBox.innerHTML = '';
        renderNotices([]);

        var payload = {
            category: categoryInput ? categoryInput.value : 'regular'
        };

        if (origin) {
            payload.origin_id = origin.id;
        } else if (originPin) {
            payload.origin_lat = originPin.lat;
            payload.origin_lng = originPin.lng;
        }

        if (destination) {
            payload.destination_id = destination.id;
        } else if (destinationPin) {
            payload.destination_lat = destinationPin.lat;
            payload.destination_lng = destinationPin.lng;
        }

        var at = currentJourneyTime();
        if (at) {
            payload.at = at.replace('T', ' ');
        }

        try {
            var response = await fetch(config.journeysUrl, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    'X-CSRF-TOKEN': config.csrf
                },
                body: JSON.stringify(payload)
            });

            if (!response.ok) {
                var problem = await response.json().catch(function () { return {}; });
                var message = problem.message || 'The planner could not complete this search. Please try again.';
                if (problem.errors) {
                    message = Object.values(problem.errors).flat().join(' ');
                }
                throw new Error(message);
            }

            var data = await response.json();
            handleResults(data);
        } catch (error) {
            setStatus(error.message || 'The planner could not complete this search. Please try again.', 'error');
            renderNotices([]);
        } finally {
            planButton.disabled = false;
        }
    }

    // Show the straight-line walk from each pin to the stop it resolved to.
    // The line is dashed and the popup calls it an estimate; no walking path is
    // invented because the app has no pedestrian routing data.
    /** Draw walking hints from each resolved pin to its stop. */
    function drawPinWalks(context) {
        if (!mapView || !context) {
            return;
        }

        [context.origin_pin, context.destination_pin].forEach(function (pin) {
            if (!pin || typeof pin.lat !== 'number' || typeof pin.lng !== 'number') {
                return;
            }
            if (pin.stop_lat === null || pin.stop_lng === null || pin.stop_lat === undefined || pin.stop_lng === undefined) {
                return;
            }

            mapView.showWalkHint(
                pin.lat,
                pin.lng,
                Number(pin.stop_lat),
                Number(pin.stop_lng),
                pin.walk_metres
            );
        });
    }

    // Keep the address bar in step with the planned trip so a phone user can
    // share or reopen the same landmark-to-landmark (or pinned) search.
    /** Reflect the current origin/destination/category/time in the address bar. */
    function syncUrl(data) {
        if (!window.history || typeof window.history.replaceState !== 'function') {
            return;
        }

        var context = (data && data.context) || {};
        var params = new URLSearchParams();

        if (context.origin_pin) {
            params.set('origin_lat', context.origin_pin.lat);
            params.set('origin_lng', context.origin_pin.lng);
        } else if (context.origin && context.origin.id) {
            params.set('origin', context.origin.id);
        }

        if (context.destination_pin) {
            params.set('destination_lat', context.destination_pin.lat);
            params.set('destination_lng', context.destination_pin.lng);
        } else if (context.destination && context.destination.id) {
            params.set('destination', context.destination.id);
        }

        var query = params.toString();
        window.history.replaceState({}, '', window.location.pathname + (query ? '?' + query : ''));
    }

    /** Show one journey in the detail panel and on the map. */
    function showJourney(journey, initial) {
        Sakay.RouteResults.renderDetail(journey, detailBox);
        if (mapView) {
            mapView.showJourney(journey);
            drawPinWalks((currentResults && currentResults.context) || {});
        }

        // On a phone the detail sits below the results, so bring it into view
        // after the commuter taps a journey.
        if (!initial && detailBox.firstChild && window.matchMedia('(max-width: 720px)').matches) {
            detailBox.scrollIntoView({ behavior: 'smooth', block: 'start' });
        }
    }

    /** Re-order the same verified journeys; no new matching or claims. */
    function sortJourneys(sort) {
        if (!currentResults || !currentResults.journeys) {
            return;
        }

        var journeys = currentResults.journeys.slice();

        if (sort === 'fare') {
            journeys.sort(function (a, b) {
                var aFare = a.fare && a.fare.available ? Number(a.fare.amount) : Infinity;
                var bFare = b.fare && b.fare.available ? Number(b.fare.amount) : Infinity;
                return aFare - bFare;
            });
        } else if (sort === 'transfers') {
            journeys.sort(function (a, b) {
                return (a.leg_count || 1) - (b.leg_count || 1);
            });
        }

        Sakay.RouteResults.renderList(
            { journeys: journeys, context: currentResults.context },
            resultsBox,
            showJourney
        );
    }

    if (sortBar) {
        sortBar.addEventListener('click', function (event) {
            var button = event.target.closest('[data-sort]');
            if (!button) {
                return;
            }

            Array.prototype.forEach.call(sortBar.querySelectorAll('[data-sort]'), function (node) {
                var active = node === button;
                node.classList.toggle('is-active', active);
                node.setAttribute('aria-pressed', active ? 'true' : 'false');
            });

            sortJourneys(button.dataset.sort);
        });
    }

    /**
     * Paint a planner response: advisories, result list, selected journey
     * detail, map markers and walking hints. Also handles the empty state.
     */
    function handleResults(data) {
        renderNotices(data.notices || []);

        if (data.message || !data.journeys || !data.journeys.length) {
            setStatus(data.message || 'No journey is available for this pair of places.', 'error');
            if (window.Sakay && Sakay.RouteResults && typeof Sakay.RouteResults.renderEmpty === 'function') {
                Sakay.RouteResults.renderEmpty(resultsBox, data.message || 'No journey is available for this pair of places.');
            } else {
                resultsBox.innerHTML = '';
            }
            if (mapView) {
                mapView.clear();
            }
            return;
        }

        // Pins belong to one search, so drop the previous search's pins before
        // showing the ones this response resolved.
        if (mapView) {
            mapView.clearPins();
        }

        var count = data.journeys.length;
        var timeLabel = data.context ? data.context.at_label : '';
        var label = data.journeys[0].type === 'transfer'
            ? 'transfer journey (A → B → C)'
            : 'direct journey (A → B)';

        setStatus('Showing ' + count + ' ' + (count === 1 ? 'option' : 'options') +
            ' as a ' + label + ' for ' + timeLabel + '. ' + (data.data_label || ''), '');

        currentResults = data;

        if (sortBar) {
            sortBar.hidden = data.journeys.length < 2;
            Array.prototype.forEach.call(sortBar.querySelectorAll('[data-sort]'), function (button) {
                button.classList.toggle('is-active', button.dataset.sort === 'recommended');
                button.setAttribute('aria-pressed', button.dataset.sort === 'recommended' ? 'true' : 'false');
            });
        }

        var selected = Sakay.RouteResults.renderList(data, resultsBox, showJourney);

        if (selected) {
            Sakay.RouteResults.renderDetail(selected, detailBox);
            if (mapView) {
                mapView.showJourney(selected);
                drawPinWalks(data.context);
            }
        }

        if (data.context && mapView) {
            var showedPin = false;

            if (data.context.origin_pin) {
                var originLoading = data.context.origin_pin.loading_point;
                mapView.showPin(
                    data.context.origin_pin.lat,
                    data.context.origin_pin.lng,
                    'Your pinned spot — walk about ' + (data.context.origin_pin.walk_metres || 0) +
                        ' m to ' + (originLoading && originLoading.name ? 'the loading point at ' + originLoading.name :
                            (data.context.origin_pin.stop_name || 'the nearest stop')),
                    'origin',
                    false
                );
                showedPin = true;
            }

            if (data.context.destination_pin) {
                var destinationUnloading = data.context.destination_pin.loading_point;
                mapView.showPin(
                    data.context.destination_pin.lat,
                    data.context.destination_pin.lng,
                    'Your pinned destination — ' +
                        (destinationUnloading && destinationUnloading.name
                            ? 'get off at the unloading point ' + destinationUnloading.name + ' and'
                            : 'get off at ' + (data.context.destination_pin.stop_name || 'the nearest stop') + ' and') +
                        ' walk about ' + (data.context.destination_pin.walk_metres || 0) + ' m',
                    'destination',
                    false
                );
                showedPin = true;
            }

            if (showedPin) {
                mapView.fitJourney();
            }
        }

        syncUrl(data);
    }

    form.addEventListener('submit', function (event) {
        event.preventDefault();
        planJourney();
    });

    if (locationButton) {
        locationButton.addEventListener('click', async function () {
            locationButton.disabled = true;
            setStatus('Requesting your location…', 'loading');

            try {
                var position = await Sakay.Location.request();
                setPin('origin', position.lat, position.lng, position.accuracy);
            } catch (error) {
                setStatus(error.message, 'error');
            } finally {
                locationButton.disabled = false;
            }
        });
    }

    var recenter = document.getElementById('map-recenter');
    var fit = document.getElementById('map-fit');
    var clearMap = document.getElementById('map-clear');

    if (mapView) {
        if (recenter) {
            recenter.addEventListener('click', function () { mapView.recenter(); });
        }
        if (fit) {
            fit.addEventListener('click', function () { mapView.fitJourney(); });
        }
        if (clearMap) {
            clearMap.addEventListener('click', function () {
                mapView.clear();
                resultsBox.innerHTML = '';
                detailBox.innerHTML = '';
                renderNotices([]);
                setStatus('Map cleared. Plan a journey to see it again.', '');
            });
        }

        Array.prototype.forEach.call(document.querySelectorAll('[data-layer]'), function (checkbox) {
            checkbox.addEventListener('change', function () {
                mapView.setLayerVisible(checkbox.dataset.layer, checkbox.checked);
            });
        });
    }

    // Deep links: /plan?origin=city-hall&destination=vg-subdivision
    // Pinned ends travel as coordinates: origin_lat/origin_lng, destination_lat/destination_lng.
    var params = new URLSearchParams(window.location.search);
    var originParam = params.get('origin');
    var destinationParam = params.get('destination');

    /** Read a query-string parameter by name (used to restore a shared search). */
    function coordinate(name) {
        var value = parseFloat(params.get(name));
        return isFinite(value) ? value : null;
    }

    var originLatParam = coordinate('origin_lat');
    var originLngParam = coordinate('origin_lng');
    var destinationLatParam = coordinate('destination_lat');
    var destinationLngParam = coordinate('destination_lng');
    var originFromPin = false;
    var destinationFromPin = false;

    if (originParam) {
        var foundOrigin = landmarks.find(function (item) { return item.id === originParam; });
        if (foundOrigin) {
            originSearch.set(foundOrigin);
        }
    } else if (originLatParam !== null && originLngParam !== null) {
        setPin('origin', originLatParam, originLngParam, null, false);
        originFromPin = true;
    }

    if (destinationParam) {
        var foundDestination = landmarks.find(function (item) { return item.id === destinationParam; });
        if (foundDestination) {
            destinationSearch.set(foundDestination);
        }
    } else if (destinationLatParam !== null && destinationLngParam !== null) {
        setPin('destination', destinationLatParam, destinationLngParam, null, false);
        destinationFromPin = true;
    }

    if ((originParam || originFromPin) && (destinationParam || destinationFromPin)) {
        planJourney();
    }
})();

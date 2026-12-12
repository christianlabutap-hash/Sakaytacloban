/*
 * Commuter planner bootstrap.
 *
 * Responsibilities: read the server-injected configuration, turn map taps into
 * origin/destination pins, name them from saved landmarks or reverse geocoding,
 * request GPS only on demand, call /api/journeys, and coordinate the result
 * list, detail panel and map.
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
    var originCard = document.getElementById('origin-card');
    var destinationCard = document.getElementById('destination-card');
    var originValue = document.getElementById('origin-value');
    var originDetail = document.getElementById('origin-detail');
    var destinationValue = document.getElementById('destination-value');
    var destinationDetail = document.getElementById('destination-detail');
    var resetButton = document.getElementById('reset-trip');
    var originPin = null;
    var destinationPin = null;
    // Which end the next map tap sets, or null to use the default flow.
    var pinning = null;
    // Readable name for each chosen point, once it has been resolved.
    var originPlace = null;
    var destinationPlace = null;
    // Pair from the last search, so automatic planning does not repeat it.
    var lastAutoPlanKey = '';
    // Increments per search so a slow, older response cannot paint over a newer one.
    var requestId = 0;

    // A tap this close to a saved landmark simply uses the landmark's name.
    var LANDMARK_MATCH_METRES = 60;

    if (!form || !resultsBox || !detailBox) {
        return;
    }

    var mapView = null;
    if (window.L && document.getElementById('journey-map')) {
        mapView = Sakay.MapView.create('journey-map', {
            lat: config.mapCenter.lat,
            lng: config.mapCenter.lng,
            zoom: config.mapZoom
        });

        // Saved landmarks are drawn as optional dots for orientation, never as
        // the only places a commuter may pick.
        if (typeof mapView.setLandmarks === 'function') {
            mapView.setLandmarks(landmarks);
        }

        // Route signage comes from the existing route records, so the map shows
        // which jeepney or multicab runs each path before a search begins.
        if (typeof mapView.setRouteNetwork === 'function') {
            mapView.setRouteNetwork(config.network || []);
        }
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

    /** Readable distance for hints. */
    function metresLabel(metres) {
        return metres >= 1000
            ? (metres / 1000).toFixed(1) + ' km'
            : Math.round(metres) + ' m';
    }

    /** Place name usable in a status line, ignoring the loading placeholder. */
    function placeName(place) {
        return place && place.name && place.name !== 'Locating…' ? place.name : 'your pinned point';
    }

    /** "About 120 m from City Hall", or '' when the data has no landmarks. */
    function landmarkHint(lat, lng) {
        var nearest = Sakay.Location.nearest(lat, lng, landmarks);

        return nearest
            ? 'About ' + metresLabel(nearest.metres) + ' from ' + nearest.landmark.name
            : '';
    }

    /** Paint both endpoint cards from the stored place names. */
    function renderPlaces() {
        originValue.textContent = originPlace && originPlace.name ? originPlace.name : 'Not set yet';
        originDetail.textContent = originPlace && originPlace.detail ? originPlace.detail : '';

        destinationValue.textContent = destinationPlace && destinationPlace.name
            ? destinationPlace.name
            : (destinationPin ? 'Pinned location' : 'Tap the map to choose');
        destinationDetail.textContent = destinationPlace && destinationPlace.detail
            ? destinationPlace.detail
            : '';
    }

    /** Store and show the readable name of one endpoint. */
    function setPlace(target, place) {
        if (target === 'origin') {
            originPlace = place;
        } else {
            destinationPlace = place;
        }

        renderPlaces();
    }

    /**
     * Name a tapped point: the nearest saved landmark when the tap lands on it,
     * otherwise the reverse-geocoded address, with a landmark-relative hint as
     * the offline fallback.
     */
    function describePlace(target, lat, lng) {
        var nearest = Sakay.Location.nearest(lat, lng, landmarks);

        if (nearest && nearest.metres <= LANDMARK_MATCH_METRES) {
            setPlace(target, { name: nearest.landmark.name, detail: 'Saved landmark' });
            return;
        }

        setPlace(target, {
            name: 'Locating…',
            detail: nearest ? 'About ' + metresLabel(nearest.metres) + ' from ' + nearest.landmark.name : ''
        });

        if (!window.Sakay || !Sakay.Geocode) {
            setPlace(target, { name: 'Pinned location', detail: landmarkHint(lat, lng) });
            return;
        }

        Sakay.Geocode.reverse(lat, lng).then(function (place) {
            // The commuter may have tapped somewhere else while this ran.
            var current = target === 'origin' ? originPin : destinationPin;

            if (!current || current.lat !== lat || current.lng !== lng) {
                return;
            }

            if (place && place.name) {
                setPlace(target, { name: place.name, detail: place.detail || landmarkHint(lat, lng) });
            } else {
                setPlace(target, { name: 'Pinned location', detail: landmarkHint(lat, lng) });
            }
        });
    }

    /** Draw one endpoint pin, keeping drag updates wired to the state. */
    function drawPin(target, focus) {
        if (!mapView) {
            return;
        }

        var pin = target === 'origin' ? originPin : destinationPin;

        if (!pin) {
            return;
        }

        mapView.showPin(
            pin.lat,
            pin.lng,
            (target === 'origin' ? 'Starting point' : 'Destination') +
                (pin.accuracy ? ' · accurate to about ' + Math.round(pin.accuracy) + ' m' : ''),
            target,
            focus === true,
            function (lat, lng) {
                movePin(target, lat, lng);
            }
        );
    }

    /**
     * Store a point for one end, label it, draw its pin and schedule a search.
     * `knownName` skips reverse geocoding when the name is already known, as
     * with old landmark links.
     */
    function setPin(target, lat, lng, accuracy, focus, knownName) {
        var pin = {
            lat: Number(lat.toFixed(6)),
            lng: Number(lng.toFixed(6)),
            accuracy: accuracy || null
        };

        if (target === 'origin') {
            originPin = pin;
        } else {
            destinationPin = pin;
        }

        drawPin(target, focus);

        if (knownName) {
            setPlace(target, { name: knownName, detail: 'Saved landmark' });
        } else {
            describePlace(target, pin.lat, pin.lng);
        }

        if (originPin && destinationPin) {
            setStatus('Finding routes…', 'loading');
        } else {
            setStatus((target === 'origin' ? 'Starting point' : 'Destination') + ' set. ' +
                'Now tap the map where you want to ' + (target === 'origin' ? 'go.' : 'start.'), '');
        }

        scheduleAutoPlan();
    }

    /**
     * Keep pin state and the label in step after the commuter drags a pin.
     * The marker is already where it belongs, so it is not redrawn.
     */
    function movePin(target, lat, lng) {
        var pin = {
            lat: Number(lat.toFixed(6)),
            lng: Number(lng.toFixed(6)),
            accuracy: null
        };

        if (target === 'origin') {
            originPin = pin;
        } else {
            destinationPin = pin;
        }

        describePlace(target, pin.lat, pin.lng);

        var nearest = Sakay.Location.nearest(pin.lat, pin.lng, landmarks);

        setStatus((target === 'origin' ? 'Starting point' : 'Destination') + ' moved' +
            (nearest ? ' about ' + metresLabel(nearest.metres) + ' from ' + nearest.landmark.name : '') +
            '. Updating routes…', '');

        scheduleAutoPlan();
    }

    /** Clear both endpoints, the drawn route and every result. */
    function resetTrip() {
        clearPin('origin');
        clearPin('destination');

        if (mapView && typeof mapView.clear === 'function') {
            mapView.clear();
        }

        pinning = null;
        refreshArmedState();
        currentResults = null;
        lastAutoPlanKey = '';
        // Invalidate any search still in flight so it cannot repaint results.
        requestId++;

        resultsBox.innerHTML = '';
        detailBox.innerHTML = '';

        if (sortBar) {
            sortBar.hidden = true;
        }

        renderNotices([]);
        setStatus('Map cleared. Tap the map to set your starting point.', '');
    }

    /** Remove one endpoint's pin and label. */
    function clearPin(target) {
        if (mapView && typeof mapView.removePin === 'function') {
            mapView.removePin(target);
        }

        if (target === 'origin') {
            originPin = null;
            setPlace('origin', null);
        } else {
            destinationPin = null;
            setPlace('destination', null);
        }
    }

    /** Reflect which endpoint is armed for the next map tap. */
    function refreshArmedState() {
        if (originCard) {
            originCard.classList.toggle('is-armed', pinning === 'origin');
            originCard.setAttribute('aria-pressed', pinning === 'origin' ? 'true' : 'false');
        }

        if (destinationCard) {
            destinationCard.classList.toggle('is-armed', pinning === 'destination');
            destinationCard.setAttribute('aria-pressed', pinning === 'destination' ? 'true' : 'false');
        }
    }

    /**
     * Arm one endpoint so the next tap sets it. Tapping the armed card again
     * cancels and returns to the default "tap sets the destination" flow.
     */
    function armEnd(target) {
        pinning = pinning === target ? null : target;
        refreshArmedState();

        if (pinning) {
            setStatus('Tap the map to set your ' +
                (pinning === 'origin' ? 'starting point.' : 'destination.'), '');
            collapsePlannerSheet();
        } else {
            setStatus('Tap the map to move your destination, or pick a card first.', '');
        }
    }

    if (originCard) {
        originCard.addEventListener('click', function () { armEnd('origin'); });
    }

    if (destinationCard) {
        destinationCard.addEventListener('click', function () { armEnd('destination'); });
    }

    if (categoryInput) {
        // A different passenger type changes the fare, so refresh the routes.
        categoryInput.addEventListener('change', scheduleAutoPlan);
    }

    if (mapView && typeof mapView.onClick === 'function') {
        mapView.onClick(function (lat, lng) {
            // First tap sets the start; every tap after that sets where the
            // commuter is going, which is the end they change most often.
            var target = pinning || (originPin ? 'destination' : 'origin');

            pinning = null;
            refreshArmedState();
            setPin(target, lat, lng, null, false);
        });
    }

    // A saved landmark is a shortcut when one is tapped, never a requirement.
    if (mapView && typeof mapView.onLandmarkClick === 'function') {
        mapView.onLandmarkClick(function (landmark) {
            var target = pinning || (originPin ? 'destination' : 'origin');

            pinning = null;
            refreshArmedState();
            setPin(target, landmark.lat, landmark.lng, null, false, landmark.name);
        });
    }

    /**
     * Identity of the current pair, so an automatic search only runs when the
     * commuter actually changed one of the ends.
     */
    function journeyKey() {
        if (!originPin || !destinationPin) {
            return '';
        }

        // Category is part of the key: changing passenger type changes the fare.
        return originPin.lat + ',' + originPin.lng + '>' +
            destinationPin.lat + ',' + destinationPin.lng +
            '|' + (categoryInput ? categoryInput.value : '');
    }

    var autoPlanTimer = null;

    /** Plan once both ends are set, without making the commuter press a button. */
    function autoPlan() {
        var key = journeyKey();

        if (key === '' || key === lastAutoPlanKey) {
            return;
        }

        planJourney();
    }

    /** Debounce the automatic search so typing or dragging settles first. */
    function scheduleAutoPlan() {
        window.clearTimeout(autoPlanTimer);
        autoPlanTimer = window.setTimeout(autoPlan, 500);
    }

    // Swap both ends without asking the commuter to pick again.
    var swapEndpoints = document.getElementById('swap-endpoints');
    if (swapEndpoints) {
        swapEndpoints.addEventListener('click', function () {
            var pin = originPin;
            originPin = destinationPin;
            destinationPin = pin;

            var place = originPlace;
            originPlace = destinationPlace;
            destinationPlace = place;

            if (mapView && typeof mapView.clearPins === 'function') {
                mapView.clearPins();
            }

            drawPin('origin');
            drawPin('destination');
            renderPlaces();

            setStatus(originPin && destinationPin
                ? 'Starting point and destination swapped. Updating routes…'
                : 'Ends swapped. Tap the map to set the missing point.', '');

            scheduleAutoPlan();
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
     * Submit both picked coordinates to /api/journeys and hand the response to
     * the results renderer. The backend resolves them to stops on routes that
     * actually serve the points.
     */
    async function planJourney() {
        if (!originPin) {
            setStatus('Tap the map, or press “Use my location”, to set your starting point.', 'error');
            return;
        }

        if (!destinationPin) {
            setStatus('Tap the map to set your destination.', 'error');
            return;
        }

        if (Sakay.Location.haversineMetres(originPin.lat, originPin.lng,
                destinationPin.lat, destinationPin.lng) < 25) {
            setStatus('Your starting point and destination are the same place.', 'error');
            return;
        }

        // Remember the pair now, so the debounced automatic search does not
        // fire a duplicate request for the same ends.
        lastAutoPlanKey = journeyKey();

        var request = ++requestId;

        setStatus('Finding journeys from ' + placeName(originPlace) +
            ' to ' + placeName(destinationPlace) + '…', 'loading');
        planButton.disabled = true;
        if (window.Sakay && Sakay.RouteResults && typeof Sakay.RouteResults.renderSkeleton === 'function') {
            Sakay.RouteResults.renderSkeleton(resultsBox, 3);
        } else {
            resultsBox.innerHTML = '';
        }
        detailBox.innerHTML = '';
        renderNotices([]);

        // Only coordinates are sent: the backend finds the nearest boarding
        // and drop-off positions on routes passing the points, so saved
        // landmarks are a convenience, never a requirement.
        var payload = {
            category: categoryInput ? categoryInput.value : 'regular',
            origin_lat: originPin.lat,
            origin_lng: originPin.lng,
            destination_lat: destinationPin.lat,
            destination_lng: destinationPin.lng
        };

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

            if (request !== requestId) {
                return;
            }

            handleResults(data);
        } catch (error) {
            if (request === requestId) {
                setStatus(error.message || 'The planner could not complete this search. Please try again.', 'error');
                renderNotices([]);
            }
        } finally {
            if (request === requestId) {
                planButton.disabled = false;
            }
        }
    }

    /** Show one journey in the detail panel and on the map. */
    function showJourney(journey, initial) {
        Sakay.RouteResults.renderDetail(journey, detailBox);
        if (mapView) {
            // Passing every option lets the map keep the other journeys as
            // muted context while this one is highlighted.
            mapView.showJourney(journey, currentResults ? currentResults.journeys : null);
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
            // Keep the pins: the commuter may want to drag one and retry,
            // and the friendly message is easier to act on with both ends
            // still visible on the map.
            if (mapView) {
                if (typeof mapView.clearJourney === 'function') {
                    mapView.clearJourney();
                } else {
                    mapView.clear();
                }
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
        var transfers = (data.journeys[0].transfers || []).length;
        var label = data.journeys[0].type === 'transfer'
            ? 'journey with ' + transfers + ' transfer' + (transfers === 1 ? '' : 's')
            : 'direct journey';

        setStatus('Showing ' + count + ' ' + (count === 1 ? 'option' : 'options') +
            ' for ' + timeLabel + ' as a ' + label + '. ' + (data.data_label || ''), '');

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
                mapView.showJourney(selected, data.journeys);
            }
        }

        if (data.context && mapView) {
            var showedPin = false;

            if (data.context.origin_pin) {
                mapView.showPin(
                    data.context.origin_pin.lat,
                    data.context.origin_pin.lng,
                    'Your pinned spot — walk about ' + (data.context.origin_pin.walk_metres || 0) +
                        ' m to ' + (data.context.origin_pin.access_name ||
                            data.context.origin_pin.stop_name || 'the boarding position'),
                    'origin',
                    false,
                    function (lat, lng) { movePin('origin', lat, lng); }
                );
                showedPin = true;
            }

            if (data.context.destination_pin) {
                mapView.showPin(
                    data.context.destination_pin.lat,
                    data.context.destination_pin.lng,
                    'Your pinned destination — get off at ' +
                        (data.context.destination_pin.access_name ||
                            data.context.destination_pin.stop_name || 'the drop-off position') +
                        ' and walk about ' + (data.context.destination_pin.walk_metres || 0) + ' m',
                    'destination',
                    false,
                    function (lat, lng) { movePin('destination', lat, lng); }
                );
                showedPin = true;
            }

            if (showedPin) {
                mapView.fitJourney();
            }
        }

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
                setPin('origin', position.lat, position.lng, position.accuracy, true);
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
            clearMap.addEventListener('click', resetTrip);
        }

        Array.prototype.forEach.call(document.querySelectorAll('[data-layer]'), function (checkbox) {
            checkbox.addEventListener('change', function () {
                mapView.setLayerVisible(checkbox.dataset.layer, checkbox.checked);
            });
        });
    }

    if (resetButton) {
        resetButton.addEventListener('click', resetTrip);
    }

    // Deep links still work: old landmark links (/plan?origin=city-hall) are
    // turned into pins at those landmarks, and coordinate links are restored
    // directly. New trips are not written back to the URL, so raw coordinates
    // never end up in a shared address.
    var params = new URLSearchParams(window.location.search);

    /** Read a query-string coordinate by name. */
    function coordinate(name) {
        var value = parseFloat(params.get(name));
        return isFinite(value) ? value : null;
    }

    /** A landmark named by an old ?origin/?destination parameter. */
    function landmarkParam(name) {
        var id = params.get(name);

        if (!id) {
            return null;
        }

        return landmarks.find(function (item) { return item.id === id; }) || null;
    }

    var originLandmark = landmarkParam('origin');
    var destinationLandmark = landmarkParam('destination');
    var originLatParam = coordinate('origin_lat');
    var originLngParam = coordinate('origin_lng');
    var destinationLatParam = coordinate('destination_lat');
    var destinationLngParam = coordinate('destination_lng');

    if (originLandmark) {
        setPin('origin', originLandmark.lat, originLandmark.lng, null, false, originLandmark.name);
    } else if (originLatParam !== null && originLngParam !== null) {
        setPin('origin', originLatParam, originLngParam, null, false);
    }

    if (destinationLandmark) {
        setPin('destination', destinationLandmark.lat, destinationLandmark.lng, null, false, destinationLandmark.name);
    } else if (destinationLatParam !== null && destinationLngParam !== null) {
        setPin('destination', destinationLatParam, destinationLngParam, null, false);
    }

    if (originPin && destinationPin) {
        planJourney();
    }
})();

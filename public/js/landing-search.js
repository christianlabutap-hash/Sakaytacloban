/*
 * Home page journey search, on the map.
 *
 * Taps on the map become the starting point and destination pins; each point is
 * named from a nearby saved landmark or reverse geocoding. Submitting forwards
 * the two coordinates to /plan, whose existing deep links restore the pins and
 * run the normal search, so no journey logic is duplicated here.
 *
 * GPS is requested only when "Use current location" is pressed.
 */
(function () {
    'use strict';

    var form = document.getElementById('home-search');
    var dataElement = document.getElementById('home-search-data');
    var mapElement = document.getElementById('home-map');

    if (!form || !dataElement) {
        return;
    }

    var landmarks = [];
    try {
        landmarks = JSON.parse(dataElement.textContent) || [];
    } catch (error) {
        landmarks = [];
    }

    var plannerUrl = form.dataset.planner || '/plan';
    var originCard = document.getElementById('home-origin-card');
    var destinationCard = document.getElementById('home-destination-card');
    var originValue = document.getElementById('home-origin-value');
    var originDetail = document.getElementById('home-origin-detail');
    var destinationValue = document.getElementById('home-destination-value');
    var destinationDetail = document.getElementById('home-destination-detail');
    var locationButton = document.getElementById('home-location');
    var swapButton = document.getElementById('home-swap');
    var resetButton = document.getElementById('home-reset');
    var errorBox = document.getElementById('home-search-error');
    var hint = document.getElementById('home-map-hint');

    var originPin = null;
    var destinationPin = null;
    var originPlace = null;
    var destinationPlace = null;
    var pinning = null;

    // A tap this close to a saved landmark simply uses the landmark's name.
    var LANDMARK_MATCH_METRES = 60;

    var mapView = null;
    if (window.L && window.Sakay && Sakay.MapView && mapElement) {
        mapView = Sakay.MapView.create('home-map', {
            lat: 11.2404,
            lng: 125.0030,
            zoom: 13
        });
        mapView.setLandmarks(landmarks);
    }

    function showError(message) {
        if (!errorBox) {
            return;
        }

        errorBox.textContent = message || '';
        errorBox.hidden = !message;
    }

    /** Readable distance for hints. */
    function metresLabel(metres) {
        return metres >= 1000
            ? (metres / 1000).toFixed(1) + ' km'
            : Math.round(metres) + ' m';
    }

    /** "About 120 m from City Hall", or '' when the data has no landmarks. */
    function landmarkHint(lat, lng) {
        var nearest = Sakay.Location.nearest(lat, lng, landmarks);

        return nearest
            ? 'About ' + metresLabel(nearest.metres) + ' from ' + nearest.landmark.name
            : '';
    }

    /** Paint both endpoint rows from the stored place names. */
    function renderPlaces() {
        originValue.textContent = originPlace && originPlace.name ? originPlace.name : 'Not set yet';
        originDetail.textContent = originPlace && originPlace.detail ? originPlace.detail : '';

        destinationValue.textContent = destinationPlace && destinationPlace.name
            ? destinationPlace.name
            : (destinationPin ? 'Pinned location' : 'Tap the map');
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

    /** Store a tapped or located point and show it. */
    function setPin(target, lat, lng, accuracy, knownName, focus) {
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

        drawPin(target, focus === true);

        if (knownName) {
            setPlace(target, { name: knownName, detail: 'Saved landmark' });
        } else {
            describePlace(target, pin.lat, pin.lng);
        }

        showError('');
        updateHint();
    }

    /** Keep state and label in step after a pin is dragged. */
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
        updateHint();
    }

    /** Tell the commuter what the next map tap will do. */
    function updateHint() {
        if (!hint) {
            return;
        }

        if (pinning) {
            hint.textContent = 'Tap the map to set your ' +
                (pinning === 'origin' ? 'starting point.' : 'destination.');
        } else if (!originPin) {
            hint.textContent = 'Tap the map to set your starting point.';
        } else if (!destinationPin) {
            hint.textContent = 'Now tap the map to set your destination.';
        } else {
            hint.textContent = 'Drag a pin to adjust it, or tap the map to move your destination.';
        }
    }

    /** Reflect which endpoint is armed for the next map tap. */
    function refreshArmed() {
        if (originCard) {
            originCard.classList.toggle('is-armed', pinning === 'origin');
            originCard.setAttribute('aria-pressed', pinning === 'origin' ? 'true' : 'false');
        }

        if (destinationCard) {
            destinationCard.classList.toggle('is-armed', pinning === 'destination');
            destinationCard.setAttribute('aria-pressed', pinning === 'destination' ? 'true' : 'false');
        }
    }

    /** Arm one endpoint so the next tap sets it; tap again to cancel. */
    function armEnd(target) {
        pinning = pinning === target ? null : target;
        refreshArmed();
        updateHint();
    }

    if (originCard) {
        originCard.addEventListener('click', function () { armEnd('origin'); });
    }

    if (destinationCard) {
        destinationCard.addEventListener('click', function () { armEnd('destination'); });
    }

    if (mapView) {
        mapView.onClick(function (lat, lng) {
            // First tap sets the start; every tap after that sets where the
            // commuter is going, which is the end they change most often.
            var target = pinning || (originPin ? 'destination' : 'origin');

            pinning = null;
            refreshArmed();
            setPin(target, lat, lng);
        });

        // A saved landmark is a shortcut when one is tapped, never a requirement.
        mapView.onLandmarkClick(function (landmark) {
            var target = pinning || (originPin ? 'destination' : 'origin');

            pinning = null;
            refreshArmed();
            setPin(target, landmark.lat, landmark.lng, null, landmark.name);
        });
    }

    if (locationButton) {
        locationButton.addEventListener('click', function () {
            if (!window.Sakay || !Sakay.Location || !Sakay.Location.request) {
                showError('This browser cannot access your location. Tap the map instead.');
                return;
            }

            locationButton.disabled = true;
            showError('');

            Sakay.Location.request().then(function (position) {
                locationButton.disabled = false;
                setPin('origin', position.lat, position.lng, position.accuracy, null, true);
            }, function (error) {
                locationButton.disabled = false;
                showError(error.message || 'Location was not available. Tap the map instead.');
            });
        });
    }

    if (swapButton) {
        swapButton.addEventListener('click', function () {
            var pin = originPin;
            originPin = destinationPin;
            destinationPin = pin;

            var place = originPlace;
            originPlace = destinationPlace;
            destinationPlace = place;

            if (mapView) {
                mapView.clearPins();
            }

            drawPin('origin');
            drawPin('destination');
            renderPlaces();
            showError('');
            updateHint();
        });
    }

    if (resetButton) {
        resetButton.addEventListener('click', function () {
            originPin = null;
            destinationPin = null;
            originPlace = null;
            destinationPlace = null;
            pinning = null;

            refreshArmed();

            if (mapView) {
                mapView.clear();
            }

            renderPlaces();
            showError('');
            updateHint();
        });
    }

    // Popular destinations drop a destination pin rather than filling a field.
    Array.prototype.forEach.call(form.querySelectorAll('[data-destination-id]'), function (chip) {
        chip.addEventListener('click', function () {
            var id = chip.dataset.destinationId;
            var landmark = landmarks.find(function (item) { return item.id === id; });

            if (!landmark) {
                return;
            }

            pinning = null;
            refreshArmed();
            setPin('destination', landmark.lat, landmark.lng, null, landmark.name, true);
        });
    });

    form.addEventListener('submit', function (event) {
        event.preventDefault();
        showError('');

        if (!originPin) {
            showError('Tap the map, or use your current location, to set your starting point.');
            return;
        }

        if (!destinationPin) {
            showError('Tap the map to set your destination.');
            return;
        }

        if (Sakay.Location.haversineMetres(originPin.lat, originPin.lng,
                destinationPin.lat, destinationPin.lng) < 25) {
            showError('Your starting point and destination are the same place.');
            return;
        }

        // The planner's deep links accept coordinates and run the normal search.
        var params = new URLSearchParams();
        params.set('origin_lat', originPin.lat);
        params.set('origin_lng', originPin.lng);
        params.set('destination_lat', destinationPin.lat);
        params.set('destination_lng', destinationPin.lng);

        window.location.href = plannerUrl + '?' + params.toString();
    });

    updateHint();
})();

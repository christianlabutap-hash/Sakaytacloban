/*
 * Home page journey search.
 *
 * Resolves landmark names against the same verified dataset as the planner and
 * forwards the pair to /plan?origin=…&destination=…. The planner already loads
 * those deep links and runs the search, so no journey logic is duplicated.
 *
 * GPS is requested only when "Use current location" is pressed.
 */
(function () {
    'use strict';

    var form = document.getElementById('home-search');
    var dataElement = document.getElementById('home-search-data');

    if (!form || !dataElement) {
        return;
    }

    var landmarks = [];
    try {
        landmarks = JSON.parse(dataElement.textContent) || [];
    } catch (error) {
        landmarks = [];
    }

    var originInput = document.getElementById('home-origin');
    var destinationInput = document.getElementById('home-destination');
    var locationButton = document.getElementById('home-location');
    var swapButton = document.getElementById('home-swap');
    var errorBox = document.getElementById('home-search-error');
    var originCoordinates = null;
    var destinationCoordinates = null;
    var plannerUrl = form.dataset.planner || '/plan';

    function normalise(value) {
        return String(value || '').trim().toLowerCase();
    }

    function resolve(value) {
        var query = normalise(value);

        if (!query) {
            return null;
        }

        var match = landmarks.find(function (landmark) {
            return normalise(landmark.name) === query;
        });

        if (match) {
            return match;
        }

        match = landmarks.find(function (landmark) {
            return (landmark.aliases || []).some(function (alias) {
                return normalise(alias) === query;
            });
        });

        if (match) {
            return match;
        }

        // A unique substring is enough for a phone keyboard; ambiguous text is
        // rejected rather than guessing which landmark was meant.
        var partial = landmarks.filter(function (landmark) {
            return normalise(landmark.name).indexOf(query) !== -1;
        });

        return partial.length === 1 ? partial[0] : null;
    }

    function showError(message) {
        if (!errorBox) {
            return;
        }
        errorBox.textContent = message;
        errorBox.hidden = !message;
    }

    function buildUrl(origin, destination) {
        var params = new URLSearchParams();

        if (origin.id) {
            params.set('origin', origin.id);
        } else if (origin.lat !== undefined) {
            params.set('origin_lat', origin.lat);
            params.set('origin_lng', origin.lng);
        }

        if (destination.id) {
            params.set('destination', destination.id);
        } else if (destination.lat !== undefined) {
            params.set('destination_lat', destination.lat);
            params.set('destination_lng', destination.lng);
        }

        return plannerUrl + '?' + params.toString();
    }

    // Typing a new starting point discards coordinates captured earlier.
    originInput.addEventListener('input', function () {
        originCoordinates = null;
        showError('');
    });

    destinationInput.addEventListener('input', function () {
        destinationCoordinates = null;
        showError('');
    });

    form.addEventListener('submit', function (event) {
        event.preventDefault();
        showError('');

        var origin = originCoordinates
            ? { lat: originCoordinates.lat, lng: originCoordinates.lng }
            : resolve(originInput.value);
        var destination = destinationCoordinates
            ? { lat: destinationCoordinates.lat, lng: destinationCoordinates.lng }
            : resolve(destinationInput.value);

        if (!origin) {
            showError('Choose a starting landmark from the list, or use your current location.');
            originInput.focus();
            return;
        }

        if (!destination) {
            showError('Choose a destination from the landmark list.');
            destinationInput.focus();
            return;
        }

        if (origin.id && destination.id && origin.id === destination.id) {
            showError('Your starting point and destination are the same place.');
            destinationInput.focus();
            return;
        }

        window.location.href = buildUrl(origin, destination);
    });

    if (locationButton) {
        locationButton.addEventListener('click', function () {
            if (!navigator.geolocation) {
                showError('This browser cannot access your location. Choose a landmark instead.');
                return;
            }

            locationButton.disabled = true;
            showError('');

            navigator.geolocation.getCurrentPosition(
                function (position) {
                    originCoordinates = {
                        lat: Number(position.coords.latitude.toFixed(6)),
                        lng: Number(position.coords.longitude.toFixed(6))
                    };
                    originInput.value = 'Current location';
                    locationButton.disabled = false;
                    destinationInput.focus();
                },
                function () {
                    locationButton.disabled = false;
                    showError('Location was not available. Choose a landmark instead.');
                },
                { enableHighAccuracy: true, timeout: 10000, maximumAge: 0 }
            );
        });
    }

    if (swapButton) {
        swapButton.addEventListener('click', function () {
            var text = originInput.value;
            originInput.value = destinationInput.value;
            destinationInput.value = text;

            var coordinates = originCoordinates;
            originCoordinates = destinationCoordinates;
            destinationCoordinates = coordinates;
            showError('');
        });
    }

    Array.prototype.forEach.call(form.querySelectorAll('[data-destination]'), function (chip) {
        chip.addEventListener('click', function () {
            destinationInput.value = chip.dataset.destination;
            showError('');
            originInput.focus();
        });
    });
})();

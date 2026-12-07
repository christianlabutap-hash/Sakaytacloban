/*
 * Location helpers.
 *
 * GPS is requested only when the commuter presses "Use my location".
 * Nothing is stored, sent in the background, or kept between sessions.
 */
window.Sakay = window.Sakay || {};

Sakay.Location = (function () {
    'use strict';

    /** Straight-line distance in metres between two coordinates. */
    function haversineMetres(latA, lngA, latB, lngB) {
        var earthRadius = 6371000;
        var toRad = Math.PI / 180;
        var dLat = (latB - latA) * toRad;
        var dLng = (lngB - lngA) * toRad;
        var a = Math.sin(dLat / 2) * Math.sin(dLat / 2) +
            Math.cos(latA * toRad) * Math.cos(latB * toRad) *
            Math.sin(dLng / 2) * Math.sin(dLng / 2);
        return 2 * earthRadius * Math.asin(Math.min(1, Math.sqrt(a)));
    }

    /**
     * Ask the browser for one GPS fix, resolving with lat/lng/accuracy.
     * Rejects with a readable message when permission is denied or the device
     * cannot provide a position.
     */
    function request() {
        return new Promise(function (resolve, reject) {
            if (!('geolocation' in navigator)) {
                reject(new Error('This browser does not support location sharing. Choose your starting point manually.'));
                return;
            }

            navigator.geolocation.getCurrentPosition(
                function (position) {
                    resolve({
                        lat: position.coords.latitude,
                        lng: position.coords.longitude,
                        accuracy: position.coords.accuracy
                    });
                },
                function (error) {
                    var message = 'Location is unavailable right now. Choose your starting point manually.';

                    if (error && error.code === 1) {
                        message = 'Location permission was denied. You can still choose a starting point manually.';
                    } else if (error && error.code === 3) {
                        message = 'Location request timed out. Choose your starting point manually.';
                    }

                    reject(new Error(message));
                },
                { enableHighAccuracy: true, timeout: 12000, maximumAge: 60000 }
            );
        });
    }

    /**
     * Find the closest landmark to a coordinate.
     * @returns {{landmark: object, metres: number}|null}
     */
    /** Closest landmark to a coordinate, with its distance in metres. */
    function nearest(lat, lng, landmarks) {
        var best = null;

        (landmarks || []).forEach(function (landmark) {
            if (typeof landmark.lat !== 'number' || typeof landmark.lng !== 'number') {
                return;
            }

            var metres = haversineMetres(lat, lng, landmark.lat, landmark.lng);

            if (!best || metres < best.metres) {
                best = { landmark: landmark, metres: metres };
            }
        });

        return best;
    }

    return {
        request: request,
        nearest: nearest,
        haversineMetres: haversineMetres
    };
})();

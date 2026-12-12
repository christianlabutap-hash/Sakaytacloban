/*
 * Reverse geocoding for tapped map points.
 *
 * OpenStreetMap Nominatim is asked only for points that are not already a
 * saved landmark. Requests are cached and spaced one second apart, and every
 * failure resolves to null so the planner can fall back to a distance hint from
 * the nearest saved landmark. Nothing here blocks choosing a point.
 */
window.Sakay = window.Sakay || {};

Sakay.Geocode = (function () {
    'use strict';

    var endpoint = 'https://nominatim.openstreetmap.org/reverse';
    var cache = {};
    var queue = Promise.resolve();
    var lastRequestAt = 0;
    var MIN_GAP_MS = 1200;
    var TIMEOUT_MS = 6000;

    function cacheKey(lat, lng) {
        return lat.toFixed(5) + ',' + lng.toFixed(5);
    }

    /** Pick the most specific readable name from a Nominatim response. */
    function describe(data) {
        var address = (data && data.address) || {};
        var name = (data && data.name) ||
            address.amenity || address.shop || address.building || address.office ||
            address.tourism || address.leisure || address.road ||
            address.neighbourhood || address.suburb || address.village ||
            address.town || address.city || '';

        var parts = [
            address.road,
            address.neighbourhood || address.suburb || address.quarter,
            address.city || address.town || address.municipality || address.village
        ].filter(function (part, index, list) {
            return part && part !== name && list.indexOf(part) === index;
        });

        return { name: name, detail: parts.join(' · ') };
    }

    function request(lat, lng) {
        var url = endpoint + '?format=jsonv2&zoom=18&addressdetails=1&accept-language=en' +
            '&lat=' + encodeURIComponent(lat) + '&lon=' + encodeURIComponent(lng);
        var controller = typeof AbortController === 'function' ? new AbortController() : null;
        var timer = controller
            ? window.setTimeout(function () { controller.abort(); }, TIMEOUT_MS)
            : null;

        function clearTimer() {
            if (timer) {
                window.clearTimeout(timer);
            }
        }

        return fetch(url, {
            headers: { Accept: 'application/json' },
            signal: controller ? controller.signal : undefined
        }).then(function (response) {
            return response.ok ? response.json() : null;
        }).then(function (data) {
            clearTimer();

            if (!data || data.error) {
                return null;
            }

            var place = describe(data);
            return place.name ? place : null;
        }).catch(function () {
            // Offline, blocked, rate limited or timed out: the caller falls back.
            clearTimer();
            return null;
        });
    }

    /**
     * Resolve a coordinate to a readable place.
     * @returns {Promise<{name: string, detail: string}|null>}
     */
    function reverse(lat, lng) {
        if (typeof lat !== 'number' || typeof lng !== 'number') {
            return Promise.resolve(null);
        }

        var id = cacheKey(lat, lng);

        if (id in cache) {
            return cache[id];
        }

        // Serialise lookups: Nominatim asks for at most one request per second.
        var pending = queue.then(function () {
            var wait = Math.max(0, MIN_GAP_MS - (Date.now() - lastRequestAt));
            return new Promise(function (resolve) {
                window.setTimeout(resolve, wait);
            });
        }).then(function () {
            lastRequestAt = Date.now();
            return request(lat, lng);
        }).then(function (place) {
            // A miss may be temporary, so let the next tap try again.
            if (!place) {
                delete cache[id];
            }

            return place;
        });

        queue = pending;
        cache[id] = pending;
        return pending;
    }

    return { reverse: reverse };
})();

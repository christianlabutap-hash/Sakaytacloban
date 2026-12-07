/*
 * Landmark search.
 *
 * Commuters type a landmark name; the input resolves to a stored landmark id.
 * No free-text origin or destination is ever sent to the planner.
 */
window.Sakay = window.Sakay || {};

Sakay.Search = (function () {
    'use strict';

    /** Lowercase and trim text so matching ignores case and padding. */
    function normalise(value) {
        return String(value || '').trim().toLowerCase();
    }

    /** Fill the <datalist> with landmark names for the search input. */
    function buildDatalist(landmarks, datalist) {
        if (!datalist) {
            return;
        }

        datalist.innerHTML = '';

        (landmarks || []).forEach(function (landmark) {
            var option = document.createElement('option');
            option.value = landmark.name;
            option.label = landmark.barangay ? landmark.barangay : '';
            datalist.appendChild(option);
        });
    }

    /**
     * Resolve typed text to a stored landmark: exact id, exact name, then a
     * name/alias substring match. Returns null when nothing matches, so free
     * text is never sent to the planner as a place.
     */
    function resolve(value, landmarks) {
        var query = normalise(value);

        if (query === '') {
            return null;
        }

        var match = (landmarks || []).find(function (landmark) {
            return normalise(landmark.name) === query;
        });

        if (match) {
            return match;
        }

        match = (landmarks || []).find(function (landmark) {
            return (landmark.aliases || []).some(function (alias) {
                return normalise(alias) === query;
            });
        });

        return match || null;
    }

    /**
     * Wire a text input plus hidden id input pair.
     * Returns an object with set(landmark) and selected() helpers.
     */
    function bind(input, hidden, landmarks) {
        // Mirror the resolved landmark name into the visible input and its id
        // into the hidden field the form submits.
        function sync() {
            var found = resolve(input.value, landmarks);
            hidden.value = found ? found.id : '';
            input.setCustomValidity(found || input.value.trim() === '' ? '' : 'Choose a landmark from the list.');
            return found;
        }

        input.addEventListener('input', sync);
        input.addEventListener('change', sync);

        return {
            sync: sync,
            set: function (landmark) {
                if (!landmark) {
                    input.value = '';
                    hidden.value = '';
                    return;
                }

                input.value = landmark.name;
                hidden.value = landmark.id;
                input.setCustomValidity('');
            },
            selected: function () {
                return resolve(input.value, landmarks);
            }
        };
    }

    return {
        buildDatalist: buildDatalist,
        resolve: resolve,
        bind: bind
    };
})();

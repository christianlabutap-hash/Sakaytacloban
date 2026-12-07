/*
 * Admin appearance toggle.
 *
 * Shares the commuter preference stored in localStorage ("sakay.preferences"),
 * so the workspace and the public site agree on light or dark. The inline
 * script in the admin layout resolves the saved choice before first paint; this
 * file only flips it and remembers an explicit light/dark choice.
 */
(function () {
    'use strict';

    var STORAGE_KEY = 'sakay.preferences';
    var button = document.getElementById('admin-theme-toggle');

    if (!button) {
        return;
    }

    function read() {
        try {
            var stored = JSON.parse(window.localStorage.getItem(STORAGE_KEY) || '{}');
            return stored && typeof stored === 'object' ? stored : {};
        } catch (error) {
            return {};
        }
    }

    function isDark() {
        return document.documentElement.dataset.theme === 'dark';
    }

    function sync() {
        var dark = isDark();
        button.setAttribute('aria-pressed', dark ? 'true' : 'false');
        button.title = dark ? 'Switch to light appearance' : 'Switch to dark appearance';
    }

    button.addEventListener('click', function () {
        var preferences = read();
        preferences.theme = isDark() ? 'light' : 'dark';

        try {
            window.localStorage.setItem(STORAGE_KEY, JSON.stringify(preferences));
        } catch (error) {
            // Private browsing can reject storage; the page still switches.
        }

        document.documentElement.dataset.theme = preferences.theme;
        sync();
    });

    sync();
})();

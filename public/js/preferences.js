/*
 * Commuter display preferences.
 *
 * Stores the default passenger category, reduced-motion choice and light/dark
 * appearance in localStorage only. It never stores a location or journey.
 * Loaded before the planner bootstrap so the saved category is applied to the
 * first request. The appearance is also resolved by a small inline script in
 * the document head so a dark page does not flash light on load.
 */
(function () {
    'use strict';

    var STORAGE_KEY = 'sakay.preferences';
    var defaults = { category: 'regular', reduceMotion: false, theme: 'system' };
    var themes = ['system', 'light', 'dark'];
    var darkQuery = window.matchMedia ? window.matchMedia('(prefers-color-scheme: dark)') : null;

    function read() {
        try {
            var stored = JSON.parse(window.localStorage.getItem(STORAGE_KEY) || '{}');
            return {
                category: typeof stored.category === 'string' ? stored.category : defaults.category,
                reduceMotion: stored.reduceMotion === true,
                theme: themes.indexOf(stored.theme) === -1 ? defaults.theme : stored.theme
            };
        } catch (error) {
            return { category: defaults.category, reduceMotion: false, theme: defaults.theme };
        }
    }

    function write(preferences) {
        try {
            window.localStorage.setItem(STORAGE_KEY, JSON.stringify(preferences));
        } catch (error) {
            // Private browsing can reject storage; the interface still works.
        }
    }

    function apply(preferences) {
        var root = document.documentElement;
        var dark = preferences.theme === 'dark' ||
            (preferences.theme === 'system' && darkQuery !== null && darkQuery.matches);

        root.classList.toggle('reduce-motion', preferences.reduceMotion);
        root.dataset.theme = dark ? 'dark' : 'light';

        var category = document.getElementById('category');
        if (category && !category.dataset.userChosen) {
            category.value = preferences.category;
        }
    }

    // "Match device" should follow the operating system while the page is open.
    function followSystemTheme() {
        if (preferences.theme !== 'system' || darkQuery === null) {
            return;
        }

        apply(preferences);
    }

    if (darkQuery) {
        if (typeof darkQuery.addEventListener === 'function') {
            darkQuery.addEventListener('change', followSystemTheme);
        } else if (typeof darkQuery.addListener === 'function') {
            darkQuery.addListener(followSystemTheme);
        }
    }

    var preferences = read();
    apply(preferences);

    // Remember a category the commuter picks directly in the planner.
    var plannerCategory = document.getElementById('category');
    if (plannerCategory) {
        plannerCategory.addEventListener('change', function () {
            plannerCategory.dataset.userChosen = 'true';
            preferences.category = plannerCategory.value;
            write(preferences);
        });
    }

    var dialog = document.getElementById('commuter-settings');
    var openButton = document.getElementById('commuter-settings-open');
    var closeButton = document.getElementById('commuter-settings-close');
    var saveButton = document.getElementById('commuter-settings-save');
    var resetButton = document.getElementById('commuter-settings-reset');
    var categoryField = document.getElementById('settings-category');
    var motionField = document.getElementById('settings-reduce-motion');
    var themeField = document.getElementById('settings-theme');

    if (!dialog || !openButton) {
        return;
    }

    function fillForm() {
        if (categoryField) {
            categoryField.value = preferences.category;
        }
        if (motionField) {
            motionField.checked = preferences.reduceMotion;
        }
        if (themeField) {
            themeField.value = preferences.theme;
        }
    }

    function open() {
        fillForm();
        if (typeof dialog.showModal === 'function') {
            dialog.showModal();
        } else {
            dialog.setAttribute('open', 'open');
        }
    }

    function close() {
        if (typeof dialog.close === 'function') {
            dialog.close();
        } else {
            dialog.removeAttribute('open');
        }
    }

    openButton.addEventListener('click', open);

    if (closeButton) {
        closeButton.addEventListener('click', close);
    }

    if (saveButton) {
        saveButton.addEventListener('click', function () {
            preferences = {
                category: categoryField ? categoryField.value : defaults.category,
                reduceMotion: motionField ? motionField.checked : false,
                theme: themeField && themes.indexOf(themeField.value) !== -1 ? themeField.value : defaults.theme
            };
            write(preferences);
            apply(preferences);
            close();
        });
    }

    if (resetButton) {
        resetButton.addEventListener('click', function () {
            preferences = { category: defaults.category, reduceMotion: false, theme: defaults.theme };
            write(preferences);
            fillForm();
            apply(preferences);
        });
    }

    dialog.addEventListener('click', function (event) {
        if (event.target === dialog) {
            close();
        }
    });
})();

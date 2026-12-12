{{--
    Commuter display preferences.

    These settings are deliberately local-only: no account, no server storage.
    public/js/preferences.js reads them and pre-selects the planner's passenger
    category, applies the reduced-motion flag and the light/dark appearance;
    nothing about a journey or location is saved.
--}}
<dialog class="settings-dialog" id="commuter-settings" aria-labelledby="commuter-settings-title">
    <div class="settings-dialog__head">
        <div>
            <h2 id="commuter-settings-title">Commuter settings</h2>
            <p>Saved only in this browser. No account is created.</p>
        </div>
        <button class="settings-close" type="button" id="commuter-settings-close" aria-label="Close settings">
            <svg class="icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" aria-hidden="true">
                <path d="m6 6 12 12M18 6 6 18" stroke-linecap="round"/>
            </svg>
        </button>
    </div>

    <div class="settings-dialog__body">
        <div class="field">
            <label for="settings-category">Default passenger category</label>
            <select id="settings-category">
                <option value="regular">Regular passenger</option>
                <option value="student">Student</option>
                <option value="senior">Senior citizen</option>
                <option value="pwd">Person with disability</option>
            </select>
            <p class="field-help">The planner starts with this category. Fares still come from verified references.</p>
        </div>

        <div class="field">
            <label for="settings-theme">Appearance</label>
            <select id="settings-theme">
                <option value="system">Match device</option>
                <option value="light">Light</option>
                <option value="dark">Dark</option>
            </select>
            <p class="field-help">The dark theme keeps every page readable and is remembered in this browser.</p>
        </div>

        <label class="settings-toggle" for="settings-reduce-motion">
            Reduce motion
            <input type="checkbox" id="settings-reduce-motion">
        </label>

        <p class="field-help" style="margin: 0;">
            Location is never requested until you press “Use my location”, and no search history is stored.
        </p>
    </div>

    <div class="settings-dialog__foot">
        <button class="btn btn-ghost btn-small" type="button" id="commuter-settings-reset">Reset</button>
        <button class="btn btn-primary btn-small" type="button" id="commuter-settings-save">Done</button>
    </div>
</dialog>

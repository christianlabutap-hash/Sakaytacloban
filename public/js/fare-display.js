/*
 * Fare presentation.
 *
 * Amounts come from the backend FareCalculator. Sample or unverified amounts
 * are always visibly labelled as such.
 */
window.Sakay = window.Sakay || {};

Sakay.Fare = (function () {
    'use strict';

    /** Format an amount, returning "Fare unavailable" when amount is null. */
    function formatMoney(amount, currency) {
        if (amount === null || amount === undefined || isNaN(Number(amount))) {
            return 'Unavailable';
        }

        try {
            return new Intl.NumberFormat('en-PH', {
                style: 'currency',
                currency: currency || 'PHP',
                minimumFractionDigits: 2
            }).format(Number(amount));
        } catch (error) {
            return 'PHP ' + Number(amount).toFixed(2);
        }
    }

    /** One-line fare summary used inside a journey card. */
    function summaryText(fare) {
        if (!fare) {
            return 'Fare unavailable';
        }

        if (!fare.available) {
            return 'Fare unavailable';
        }

        return formatMoney(fare.amount, fare.currency);
    }

    /**
     * Build the fare panel for the detail view: amount, category, sample
     * badge and every backend note, so unverified amounts are always labelled.
     */
    function buildPanel(fare) {
        var panel = document.createElement('div');
        panel.className = 'fare-panel';

        if (!fare) {
            return panel;
        }

        if (fare.is_sample) {
            var badge = document.createElement('span');
            badge.className = 'fare-panel__sample';
            badge.textContent = 'Sample estimate – not an official fare';
            panel.appendChild(badge);
        }

        var total = document.createElement('div');
        total.className = 'fare-panel__total';

        var label = document.createElement('span');
        label.textContent = fare.available ? 'Total estimated fare' : 'Total estimated fare';

        var amount = document.createElement('strong');
        amount.textContent = fare.available ? formatMoney(fare.amount, fare.currency) : 'Unavailable';

        total.appendChild(label);
        total.appendChild(amount);
        panel.appendChild(total);

        var notes = (fare.notes || []).slice();
        if (fare.available && (fare.segments || []).length > 1) {
            notes.unshift('Two vehicles were used, so the total adds both segment fares.');
        }

        if (notes.length) {
            var list = document.createElement('ul');
            notes.forEach(function (note) {
                var item = document.createElement('li');
                item.textContent = note;
                list.appendChild(item);
            });
            panel.appendChild(list);
        }

        return panel;
    }

    return {
        formatMoney: formatMoney,
        summaryText: summaryText,
        buildPanel: buildPanel
    };
})();

/*
 * Journey results.
 *
 * Renders A → B (direct) and A → B → C (transfer) results. A transfer point is
 * only ever shown when the backend returns one, so a direct journey never
 * displays a middle marker.
 */
window.Sakay = window.Sakay || {};

Sakay.RouteResults = (function () {
    'use strict';

    /** Create a DOM element with an optional class and text content. */
    function element(tag, className, text) {
        var node = document.createElement(tag);
        if (className) {
            node.className = className;
        }
        if (text !== undefined && text !== null) {
            node.textContent = text;
        }
        return node;
    }

    /** Sum the stored leg distances; never invent one when geometry is absent. */
    function totalDistance(journey) {
        return (journey.legs || []).reduce(function (sum, leg) {
            return sum + Number(leg.distance_km || 0);
        }, 0);
    }

    /** One term/description row for the trip summary list. */
    function summaryRow(list, term, description) {
        list.appendChild(element('dt', '', term));
        list.appendChild(element('dd', '', description));
    }

    /** Readable vehicle noun for result cards. */
    function vehicleLabel(vehicleType) {
        if (vehicleType === 'jeepney') {
            return 'Jeepney';
        }
        if (vehicleType === 'multicab') {
            return 'Multicab';
        }
        return 'Vehicle';
    }

    /**
     * Render journey cards into the results box and select the first one.
     * Each card is a button-like element with click and keyboard handlers.
     * Returns the currently selected journey.
     */
    function renderList(data, container, onSelect) {
        container.innerHTML = '';

        if (!data.journeys || !data.journeys.length) {
            return null;
        }

        var selectedJourney = null;

        data.journeys.forEach(function (journey, index) {
            var card = element('article', 'journey-card');
            card.tabIndex = 0;
            card.setAttribute('role', 'button');
            card.setAttribute('aria-label', 'Show journey ' + (index + 1));

            var top = element('div', 'journey-card__top');
            var transferCount = (journey.transfers || []).length;
            var typeLabel = journey.type === 'transfer'
                ? 'Transfer journey · ' + transferCount + ' transfer' + (transferCount === 1 ? '' : 's')
                : 'Direct journey';
            top.appendChild(element('span', 'journey-card__type', typeLabel));
            top.appendChild(element('span', 'journey-card__fare journey-card__fare--primary', Sakay.Fare.summaryText(journey.fare)));
            card.appendChild(top);

            card.appendChild(element('div', 'journey-card__title', journey.summary || 'Journey'));

            var path = element('div', 'journey-card__path');
            path.setAttribute('aria-hidden', 'true');
            (journey.markers || []).forEach(function (marker, markerIndex) {
                if (markerIndex > 0) {
                    path.appendChild(element('span', 'journey-card__arrow', '→'));
                }

                var modifier = marker.kind === 'transfer'
                    ? 'journey-card__node--transfer'
                    : marker.kind === 'destination'
                        ? 'journey-card__node--dest'
                        : 'journey-card__node--origin';

                path.appendChild(element('span', 'journey-card__node ' + modifier, marker.label));
            });
            card.appendChild(path);

            var meta = element('div', 'journey-card__meta');
            meta.appendChild(element('span', '', (journey.leg_count || 1) + (journey.leg_count === 1 ? ' vehicle' : ' vehicles')));
            meta.appendChild(element('span', '', (journey.estimated_minutes || 0) + ' min approx.'));
            meta.appendChild(element('span', '', totalDistance(journey).toFixed(1) + ' km'));
            if ((journey.walk_metres || 0) > 0) {
                meta.appendChild(element('span', '', journey.walk_metres + ' m walk'));
            }
            meta.appendChild(element('span', '', (journey.fare && journey.fare.available) ? journey.fare.category_label : 'Fare unavailable'));
            card.appendChild(meta);

            var chips = element('div', 'journey-card__route-chips');
            (journey.legs || []).forEach(function (leg) {
                var chip = element('span', 'chip' + (leg.route.vehicle_type === 'multicab' ? ' chip--multicab' : ''),
                    leg.route.code + ' · ' + vehicleLabel(leg.route.vehicle_type));
                chips.appendChild(chip);
            });
            card.appendChild(chips);

            function select() {
                selectedJourney = journey;
                Array.prototype.forEach.call(container.querySelectorAll('.journey-card'), function (node) {
                    node.classList.remove('is-selected');
                });
                card.classList.add('is-selected');
                onSelect(journey, false);
            }

            card.addEventListener('click', select);
            card.addEventListener('keydown', function (event) {
                if (event.key === 'Enter' || event.key === ' ') {
                    event.preventDefault();
                    select();
                }
            });

            container.appendChild(card);

            if (index === 0) {
                card.classList.add('is-selected');
                selectedJourney = journey;
                onSelect(journey, true);
            }
        });

        return selectedJourney;
    }

    /** Build one leg block (route, board/alight, fare) inside a result card. */
    function buildLegCard(leg, index, total) {
        var card = element('article', 'leg-card');
        card.dataset.vehicle = leg.route.vehicle_type || '';

        var head = element('div', 'leg-card__head');
        head.appendChild(element('div', 'leg-card__route',
            'Vehicle ' + (index + 1) + ' · ' + vehicleLabel(leg.route.vehicle_type) + ' ' + (leg.route.code || '')));
        head.appendChild(element('span', 'leg-card__direction', leg.variant.direction_label || ''));
        card.appendChild(head);

        var name = element('p', '', (leg.route.name || '') + (leg.route.signage ? ' · Signage: ' + leg.route.signage : ''));
        card.appendChild(name);

        var boarding = leg.board.boarding_point ? leg.board.boarding_point.name : leg.board.landmark.name;
        var dropoff = leg.alight.dropoff_point ? leg.alight.dropoff_point.name : leg.alight.landmark.name;

        card.appendChild(element('p', '', 'Board: ' + boarding));
        card.appendChild(element('p', '', 'Get off: ' + dropoff));

        var ride = ((leg.stop_count || 0) > 0
                ? 'Ride ' + leg.stop_count + ' ' + (leg.stop_count === 1 ? 'stop' : 'stops')
                : 'Ride')
            + ' · about ' + (leg.distance_km || 0) + ' km'
            + (leg.schedule ? ' · ' + leg.schedule.name : '');
        card.appendChild(element('p', '', ride));

        if ((leg.board.walk_metres || 0) > 0) {
            card.appendChild(element('p', '', 'Walk about ' + leg.board.walk_metres + ' m to this boarding point.'));
        }

        if (leg.reroute) {
            var reroute = element('p', '', 'Temporary reroute in effect to ' + (leg.reroute.end_at || 'a later date') +
                ' — reason: ' + (leg.reroute.reason || 'not stated') + '.');
            reroute.style.color = '#8a5b00';
            card.appendChild(reroute);
        }

        card.appendChild(element('span', 'leg-card__fare',
            'Segment fare: ' + Sakay.Fare.summaryText(leg.fare)));

        if (index < total - 1) {
            card.appendChild(element('p', '', 'Alight at ' + leg.alight.landmark.name + ' for the transfer.'));
        }

        return card;
    }

    /** Render the full detail panel: summary, each leg, instructions and fare. */
    function renderDetail(journey, container) {
        container.innerHTML = '';

        if (!journey) {
            return;
        }

        var wrapper = element('section', 'journey-detail');
        wrapper.appendChild(element('h2', '', 'Journey details'));
        wrapper.appendChild(element('p', 'detail-summary', journey.summary || ''));

        var legs = journey.legs || [];

        // The two ends and the ride length, so the panel answers "where am I
        // going and how far is it" without reading every leg.
        if (legs.length) {
            var firstLeg = legs[0];
            var lastLeg = legs[legs.length - 1];
            var summary = element('dl', 'trip-summary');

            summaryRow(summary, 'From', firstLeg.board.landmark.name || 'Starting point');
            summaryRow(summary, 'To', lastLeg.alight.landmark.name || 'Destination');
            summaryRow(summary, 'Distance', totalDistance(journey).toFixed(1) + ' km');
            summaryRow(summary, 'Route' + (legs.length > 1 ? 's' : ''),
                legs.map(function (leg) { return leg.route.code; }).join(' → '));
            summaryRow(summary, 'Transfers', String((journey.transfers || []).length));
            if ((journey.walk_metres || 0) > 0) {
                summaryRow(summary, 'Walking', journey.walk_metres + ' m '
                    + (journey.walk_measured ? '(measured walking route)' : '(estimated walking distance)'));
            }
            summaryRow(summary, 'Total fare', Sakay.Fare.summaryText(journey.fare));

            wrapper.appendChild(summary);
        }

        legs.forEach(function (leg, index) {
            wrapper.appendChild(buildLegCard(leg, index, legs.length));

            if (index < legs.length - 1) {
                var transfer = (journey.transfers || [])[index] || journey.transfer;

                if (transfer) {
                    var transferName = transfer.transfer_point
                        ? transfer.transfer_point.name
                        : transfer.landmark.name;
                    var transferWalk = transfer.walk_metres || 0;

                    wrapper.appendChild(element('div', 'transfer-strip',
                        'Transfer at ' + transferName + '. '
                        + (transferWalk > 15
                            ? 'Walk about ' + transferWalk + ' m '
                                + (transfer.walk_measured ? '(measured walking route)' : '(estimated walking distance)')
                                + ' to the next route, then board there.'
                            : 'Leave the first vehicle and board the next route from the same area.')));
                }
            }
        });

        wrapper.appendChild(Sakay.Fare.buildPanel(journey.fare));

        var instructionBox = element('div', '');
        wrapper.appendChild(instructionBox);
        container.appendChild(wrapper);

        Sakay.Instructions.render(journey.instructions, instructionBox);
    }

    /** Render lightweight loading skeletons while a search is in flight. */
    function renderSkeleton(container, count) {
        container.innerHTML = '';

        var n = count || 3;
        for (var i = 0; i < n; i++) {
            var card = element('div', 'journey-card journey-card--skeleton');
            card.setAttribute('aria-hidden', 'true');
            card.appendChild(element('div', 'skeleton-line skeleton-line--short'));
            card.appendChild(element('div', 'skeleton-line skeleton-line--long'));
            card.appendChild(element('div', 'skeleton-line skeleton-line--medium'));
            container.appendChild(card);
        }
    }

    /** Render an elegant empty state when no journey is available. */
    function renderEmpty(container, message) {
        container.innerHTML = '';

        var empty = element('div', 'journey-empty');
        empty.setAttribute('role', 'status');
        empty.appendChild(element('div', 'journey-empty__icon'));
        empty.appendChild(element('p', 'journey-empty__title', 'No journey found'));
        empty.appendChild(element('p', 'journey-empty__text',
            message || 'Try a different starting point, destination or time of day.'));
        container.appendChild(empty);
    }

    return {
        renderList: renderList,
        renderDetail: renderDetail,
        renderSkeleton: renderSkeleton,
        renderEmpty: renderEmpty
    };
})();

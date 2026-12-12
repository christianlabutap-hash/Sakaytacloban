<?php

namespace App\Services;

/**
 * Turns a planned journey into plain-language steps for the commuter.
 */
class JourneyInstructionService
{
    /**
     * Build the ordered instruction list for a journey payload.
     *
     * Optional walking steps come first (when the commuter pinned a spot),
     * then board/ride steps for each leg, transfer hints between legs, the
     * arrival step, and finally a walk from the drop-off to a pinned
     * destination. Distances are straight-line estimates, never measured
     * footpaths.
     *
     * Boarding and alighting may be a recorded stop or any point along the
     * route, so every name falls back to a plain description.
     *
     * @param  array<string, mixed>  $journey
     * @return array<int, array{step: int, title: string, detail: string, kind: string}>
     */
    public function build(array $journey): array
    {
        $steps = [];
        $legs = $journey['legs'] ?? [];
        $originPin = $journey['origin_pin'] ?? null;

        if ($originPin) {
            $accessName = $originPin['access_name'] ?? null;
            $stopName = $originPin['stop_name'] ?? $accessName ?? 'your boarding point';
            $accessLabel = $accessName ?: $stopName;

            $steps[] = [
                'step' => 1,
                'kind' => 'walk',
                'title' => 'Walk to your boarding point at '.$accessLabel,
                'detail' => 'You pinned your spot about '.(int) ($originPin['walk_metres'] ?? 0)
                    .' m '.$this->walkSource((bool) ($originPin['walk_measured'] ?? false)).' from '.$accessLabel
                    .($accessName && $stopName !== $accessName ? ' near '.$stopName : '')
                    .'. Walk there and wait where the vehicle stops to pick up passengers.',
            ];
        } else {
            // A landmark start can still be a short walk from the road position
            // where the vehicle actually picks up passengers.
            $originWalk = $this->walkLeg($journey, 'origin');

            if ($originWalk !== null && (int) ($originWalk['metres'] ?? 0) > 15) {
                $startName = $journey['markers'][0]['name'] ?? 'your starting point';
                $boardName = $legs[0]['board']['landmark']['name'] ?? 'your boarding point';

                $steps[] = [
                    'step' => 1,
                    'kind' => 'walk',
                    'title' => 'Walk to your boarding point at '.$boardName,
                    'detail' => 'Walk about '.(int) $originWalk['metres'].' m '.$this->walkSource((bool) ($originWalk['measured'] ?? false)).' from '
                        .$startName.' to '.$boardName.'. Wait where the vehicle stops to pick up passengers.',
                ];
            }
        }

        foreach ($legs as $index => $leg) {
            $isLast = $index === count($legs) - 1;
            $board = $leg['board'] ?? [];
            $alight = $leg['alight'] ?? [];
            $vehicle = $this->vehicleLabel($leg['route']['vehicle_type'] ?? 'vehicle');
            $routeCode = $leg['route']['code'] ?? 'the route';
            $routeName = $leg['route']['name'] ?? '';

            $boardName = $board['boarding_point']['name'] ?? $board['landmark']['name'] ?? 'the boarding area';
            $boardDescription = $board['boarding_point']['description'] ?? null;
            $boardWalk = (int) ($board['walk_metres'] ?? 0);

            $steps[] = [
                'step' => count($steps) + 1,
                'kind' => 'board',
                'title' => 'Board the '.$vehicle.' for route '.$routeCode,
                'detail' => trim(
                    'Go to '.$boardName
                    .($boardDescription ? ' — '.$boardDescription : '')
                    .'. Look for the '.$vehicle.' signed '.($leg['route']['signage'] ?: $routeCode)
                    .($routeName !== '' ? ' ('.$routeName.')' : '').'.'
                    .($boardWalk > 20
                        ? ' It is about '.$boardWalk.' m from '.($originPin ? 'your pinned spot' : 'your starting point').'.'
                        : '')
                ),
            ];

            $stopsAhead = max(0, (int) ($leg['stop_count'] ?? 0));
            $alightName = $alight['dropoff_point']['name'] ?? $alight['landmark']['name'] ?? 'your stop';
            $distance = number_format((float) ($leg['distance_km'] ?? 0), 1);

            $fare = $leg['fare'] ?? [];
            $fareText = ($fare['available'] ?? false) && ($fare['amount'] ?? null) !== null
                ? ' Fare about '.($fare['currency'] ?? 'PHP').' '.number_format((float) $fare['amount'], 2).'.'
                : ' Fare information is unavailable for this ride.';

            $steps[] = [
                'step' => count($steps) + 1,
                'kind' => 'ride',
                'title' => $isLast ? 'Ride until your destination' : 'Ride to the transfer point',
                'detail' => ($stopsAhead > 0
                        ? 'Stay on board for '.$stopsAhead.' '.($stopsAhead === 1 ? 'stop' : 'stops')
                        : 'Stay on board')
                    .' (about '.$distance.' km) and get off at '.$alightName.'.'.$fareText,
            ];

            if (! $isLast) {
                $transfer = $journey['transfers'][$index] ?? $journey['transfer'] ?? [];
                $nextCode = $legs[$index + 1]['route']['code'] ?? 'the next route';
                $nextVehicle = $this->vehicleLabel($legs[$index + 1]['route']['vehicle_type'] ?? 'vehicle');
                $nextSignage = $legs[$index + 1]['route']['signage'] ?? null;
                $transferName = $transfer['landmark']['name'] ?? $alight['landmark']['name'] ?? 'the transfer point';
                $transferNote = $transfer['transfer_point']['description'] ?? null;
                $transferWalk = (int) ($transfer['walk_metres'] ?? 0);

                $steps[] = [
                    'step' => count($steps) + 1,
                    'kind' => 'transfer',
                    'title' => 'Transfer at '.$transferName,
                    'detail' => 'Leave the '.$vehicle.' at '.$alightName
                        .($transferNote ? ' ('.$transferNote.')' : '')
                        .($transferWalk > 20
                            ? '. Walk about '.$transferWalk.' m '.$this->walkSource((bool) ($transfer['walk_measured'] ?? false)).' to the boarding point for route '.$nextCode.'.'
                            : '. Then board route '.$nextCode.' from the same stop or one beside it.')
                        .' Look for the '.$nextVehicle
                        .($nextSignage ? ' signed '.$nextSignage : ' on route '.$nextCode).'.',
                ];
            }
        }

        if ($legs !== []) {
            $last = end($legs);
            $destinationName = $last['alight']['landmark']['name'] ?? 'your destination';
            $markers = $journey['markers'] ?? [];
            // The destination marker is always the last one the planner drew.
            $destinationMarker = $markers === [] ? null : end($markers);
            $markerLabel = (string) ($destinationMarker['label'] ?? 'B');
            $steps[] = [
                'step' => count($steps) + 1,
                'kind' => 'arrive',
                'title' => 'Arrive at '.$destinationName,
                'detail' => 'You have reached your destination. Check the map marker labelled '.$markerLabel.' for the exact drop-off point.',
            ];
        }

        // A pinned destination is not a landmark. The commuter still walks the
        // last few metres from the drop-off point to the spot they pinned.
        $destinationPin = $journey['destination_pin'] ?? null;

        if ($destinationPin && $legs !== []) {
            $last = end($legs);
            $stopName = $destinationPin['stop_name']
                ?? $last['alight']['dropoff_point']['name']
                ?? $last['alight']['landmark']['name']
                ?? 'the drop-off point';
            $metres = (int) ($destinationPin['walk_metres'] ?? 0);

            $unloadingName = $destinationPin['access_name'] ?? null;
            $dropLabel = $unloadingName ?: $stopName;

            $steps[] = [
                'step' => count($steps) + 1,
                'kind' => 'walk',
                'title' => 'Walk to your pinned destination',
                'detail' => 'From '.$dropLabel
                    .', walk about '.$metres.' m '.$this->walkSource((bool) ($destinationPin['walk_measured'] ?? false))
                    .' to the spot you pinned.',
            ];
        } elseif ($legs !== []) {
            // A landmark destination may sit a short walk from where the route
            // lets passengers off, so show that walk as its own step.
            $destinationWalk = $this->walkLeg($journey, 'destination');

            if ($destinationWalk !== null && (int) ($destinationWalk['metres'] ?? 0) > 15) {
                $last = end($legs);
                $dropLabel = $last['alight']['dropoff_point']['name']
                    ?? $last['alight']['landmark']['name']
                    ?? 'the drop-off point';
                $destinationName = $journey['markers'][count($journey['markers']) - 1]['name'] ?? 'your destination';

                $steps[] = [
                    'step' => count($steps) + 1,
                    'kind' => 'walk',
                    'title' => 'Walk to '.$destinationName,
                    'detail' => 'From '.$dropLabel.', walk about '.(int) $destinationWalk['metres'].' m '
                        .$this->walkSource((bool) ($destinationWalk['measured'] ?? false))
                        .' to '.$destinationName.'.',
                ];
            }
        }

        return $steps;
    }

    /**
     * One walk segment from the assembled journey, such as origin or destination.
     *
     * @param  array<string, mixed>  $journey
     * @return array<string, mixed>|null
     */
    protected function walkLeg(array $journey, string $kind): ?array
    {
        foreach ($journey['walk_legs'] ?? [] as $walk) {
            if (($walk['kind'] ?? null) === $kind) {
                return $walk;
            }
        }

        return null;
    }

    /**
     * How a walking distance was obtained.
     *
     * A measured pedestrian route and an estimate are never described the same
     * way, so a commuter knows whether the figure came from footpath routing.
     */
    protected function walkSource(bool $measured): string
    {
        return $measured
            ? 'by the measured pedestrian route'
            : '(estimated walking distance – no pedestrian routing is configured)';
    }

    /** Readable vehicle noun for instruction text. */
    protected function vehicleLabel(?string $type): string
    {
        return match ($type) {
            'jeepney' => 'jeepney',
            'multicab' => 'multicab',
            default => 'vehicle',
        };
    }
}

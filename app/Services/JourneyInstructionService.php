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
                    .' m (straight-line estimate) from '.$accessLabel
                    .($accessName && $stopName !== $accessName ? ' near '.$stopName : '')
                    .'. Walk there and wait where the vehicle stops to pick up passengers.',
            ];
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
                    .($boardWalk > 20 ? ' It is about '.$boardWalk.' m from your pinned spot.' : '')
                ),
            ];

            $stopsAhead = max(0, (int) ($leg['stop_count'] ?? 0));
            $alightName = $alight['dropoff_point']['name'] ?? $alight['landmark']['name'] ?? 'your stop';
            $distance = number_format((float) ($leg['distance_km'] ?? 0), 1);

            $steps[] = [
                'step' => count($steps) + 1,
                'kind' => 'ride',
                'title' => $isLast ? 'Ride until your destination' : 'Ride to the transfer point',
                'detail' => ($stopsAhead > 0
                        ? 'Stay on board for '.$stopsAhead.' '.($stopsAhead === 1 ? 'stop' : 'stops')
                        : 'Stay on board')
                    .' (about '.$distance.' km) and get off at '.$alightName.'.',
            ];

            if (! $isLast) {
                $transfer = $journey['transfers'][$index] ?? $journey['transfer'] ?? [];
                $nextCode = $legs[$index + 1]['route']['code'] ?? 'the next route';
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
                            ? '. Walk about '.$transferWalk.' m (straight-line estimate) to the boarding point for route '.$nextCode.'.'
                            : '. Then board route '.$nextCode.' from the same stop or one beside it.'),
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
                    .', walk about '.$metres.' m (straight-line estimate) to the spot you pinned.'
                    .' The walking distance is an estimate, not a measured footpath.',
            ];
        }

        return $steps;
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

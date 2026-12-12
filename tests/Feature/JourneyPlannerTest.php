<?php

namespace Tests\Feature;

use App\Services\RouteGeometryService;
use App\Services\RouteMatcher;
use App\Services\RouteScheduleService;
use App\Services\TransportationDataProvider;
use App\Services\WalkingDistanceService;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * End-to-end commuter planning behaviour.
 *
 * Covers direct and one-transfer journeys, fare summing and discounts, map
 * pins and nearest stops, schedule/variant time windows, restrictions and
 * temporary reroutes, stored geometry, and the guarantee that planning writes
 * nothing to the data store.
 */
class JourneyPlannerTest extends TestCase
{
    protected function plan(array $payload)
    {
        return $this->postJson('/api/journeys', $payload);
    }

    public function test_landing_page_loads_without_registration(): void
    {
        $this->get('/')
            ->assertOk()
            ->assertSee('Every Journey Through Tacloban, Made Clear.')
            ->assertSee('SAMPLE DATA');
    }

    public function test_planner_page_loads_without_login(): void
    {
        $this->get('/plan')->assertOk()->assertSee('Starting point')->assertSee('"network"', false);
    }

    public function test_planner_map_signage_comes_from_route_records(): void
    {
        $network = app(RouteMatcher::class)->network('2026-12-02 10:30');
        $codes = array_column($network, 'code');

        $this->assertContains('JEEP-001', $codes);
        $this->assertContains('MULTI-001', $codes);
        // Archived sample routes are not in service, so they get no signage.
        $this->assertNotContains('J01', $codes);
        $this->assertNotContains('J03', $codes);

        $jeep = collect($network)->firstWhere('code', 'JEEP-001');
        $this->assertSame('jeepney', $jeep['vehicle_type']);
        $this->assertSame('ROBINSON  PLACE - TACLOBAN', $jeep['name']);
        $this->assertGreaterThanOrEqual(2, count($jeep['coordinates']));

        // One sign per direction, never one per schedule window.
        $directions = array_column(array_filter($network, fn (array $item) => $item['code'] === 'JEEP-001'), 'direction');
        $this->assertSame(count($directions), count(array_unique($directions)));
    }

    public function test_direct_journey_shows_two_markers_and_no_transfer(): void
    {
        $response = $this->plan([
            'origin_id' => 'city-hall',
            'destination_id' => 'robinsons-marasbaras',
            'at' => '2026-12-02 10:30',
        ])->assertOk();

        $journey = $response->json('journeys.0');

        $this->assertSame('direct', $journey['type']);
        $this->assertCount(2, $journey['markers']);
        $this->assertSame(['A', 'B'], array_column($journey['markers'], 'label'));
        $this->assertNull($journey['transfer']);
        $this->assertCount(1, $journey['legs']);

        // A direct ride has no marker C, so the arrival step must point at B.
        $arrive = collect($journey['instructions'])->firstWhere('kind', 'arrive');
        $this->assertStringContainsString('marker labelled B', $arrive['detail']);
        $this->assertStringNotContainsString('labelled C', $arrive['detail']);
    }

    public function test_summary_uses_the_route_signage_instead_of_vehicle_and_code(): void
    {
        $response = $this->plan([
            'origin_id' => 'abucay-terminal',
            'destination_id' => 'vg-subdivision',
            'at' => '2026-12-02 10:30',
        ])->assertOk();

        // JEEP-001 passes 971 m from Abucay Terminal, which is more than the
        // 500 m walking limit allows, so the closest loop is offered instead.
        $journey = $response->json('journeys.0');
        $signage = $journey['legs'][0]['route']['signage'];

        $this->assertNotEmpty($signage);
        $this->assertSame('Ride '.$signage.'.', $journey['summary']);
        $this->assertStringNotContainsString('Ride the jeepney on route', $journey['summary']);
    }

    public function test_loop_summary_does_not_repeat_an_unnamed_road_position(): void
    {
        $response = $this->plan([
            'origin_lat' => 11.243707,
            'origin_lng' => 124.990994,
            'destination_lat' => 11.239784,
            'destination_lng' => 125.004984,
            'at' => '2026-12-02 10:30',
        ])->assertOk();

        $loop = collect($response->json('journeys'))
            ->first(fn (array $item) => ($item['legs'][0]['route']['code'] ?? null) === 'MULTI-001');

        $this->assertNotNull($loop);
        $this->assertSame('Ride NEW BUS TERMINAL - TACLOBAN.', $loop['summary']);
        $this->assertStringNotContainsString('Along route', $loop['summary']);
    }

    public function test_robinsons_to_city_hall_is_also_a_single_direct_ride(): void
    {
        $response = $this->plan([
            'origin_id' => 'robinsons-marasbaras',
            'destination_id' => 'city-hall',
            'at' => '2026-12-02 10:30',
        ])->assertOk();

        $journey = $response->json('journeys.0');

        $this->assertSame('direct', $journey['type']);
        $this->assertCount(1, $journey['legs']);
        $this->assertNull($journey['transfer']);
        $this->assertNotEmpty($journey['legs'][0]['variant']['direction']);
    }

    public function test_a_pinned_spot_near_the_road_walks_to_the_nearest_stop(): void
    {
        $response = $this->plan([
            'origin_lat' => 11.2440,
            'origin_lng' => 125.0040,
            'destination_id' => 'robinsons-marasbaras',
            'at' => '2026-12-02 10:30',
        ])->assertOk();

        $context = $response->json('context');
        $journey = $response->json('journeys.0');

        $this->assertNotNull($context['origin_pin']);
        $this->assertGreaterThan(0, $context['origin_pin']['walk_metres']);
        $this->assertSame('direct', $journey['type']);
        $this->assertCount(1, $journey['legs']);

        $firstStep = $journey['instructions'][0];
        $this->assertSame('walk', $firstStep['kind']);
        $this->assertStringContainsString('Walk to', $firstStep['title']);
        $this->assertStringContainsString('pinned your spot', $firstStep['detail']);
    }

    public function test_a_pinned_spot_resolves_to_a_boardable_place_on_the_route(): void
    {
        $response = $this->plan([
            'origin_lat' => 11.2440,
            'origin_lng' => 125.0040,
            'destination_id' => 'robinsons-marasbaras',
            'at' => '2026-12-02 10:30',
        ])->assertOk();

        $pin = $response->json('context.origin_pin');

        $this->assertNotNull($pin);
        $this->assertArrayNotHasKey('loading_point', $pin);
        $this->assertNotEmpty($pin['access_name']);

        $walk = collect($response->json('journeys.0.instructions'))->firstWhere('kind', 'walk');
        $this->assertStringContainsString('boarding point', $walk['title']);
        $this->assertStringContainsString('wait where the vehicle stops', $walk['detail']);
    }

    public function test_a_pinned_destination_resolves_to_a_drop_off_on_the_route(): void
    {
        $response = $this->plan([
            'origin_id' => 'city-hall',
            // A spot on the road near Robinsons, not the landmark itself.
            'destination_lat' => 11.2280,
            'destination_lng' => 125.0035,
            'at' => '2026-12-02 10:30',
        ])->assertOk();

        $pin = $response->json('context.destination_pin');

        $this->assertNotNull($pin);
        $this->assertGreaterThanOrEqual(0, $pin['walk_metres']);
        $this->assertArrayNotHasKey('loading_point', $pin);
        $this->assertNotEmpty($pin['access_name']);

        $walk = collect($response->json('journeys.0.instructions'))->firstWhere('kind', 'walk');
        $this->assertStringContainsString('walk about', $walk['detail']);
        $this->assertStringContainsString('estimated walking distance', $walk['detail']);
    }

    public function test_rush_hour_is_announced_with_the_plan(): void
    {
        $rush = $this->plan([
            'origin_id' => 'city-hall',
            'destination_id' => 'robinsons-marasbaras',
            'at' => '2026-12-02 07:00',
        ])->assertOk();

        $notices = collect($rush->json('notices'));
        $notice = $notices->firstWhere('kind', 'rush_hour');

        $this->assertNotNull($notice);
        $this->assertStringContainsString('morning rush hour', $notice['detail']);

        $quiet = $this->plan([
            'origin_id' => 'city-hall',
            'destination_id' => 'robinsons-marasbaras',
            'at' => '2026-12-02 10:30',
        ])->assertOk();

        $this->assertNull(collect($quiet->json('notices'))->firstWhere('kind', 'rush_hour'));
    }

    public function test_a_pinned_destination_walks_from_the_final_stop(): void
    {
        $response = $this->plan([
            'origin_id' => 'city-hall',
            // A spot on the road near Robinsons, not the landmark itself.
            'destination_lat' => 11.2280,
            'destination_lng' => 125.0035,
            'at' => '2026-12-02 10:30',
        ])->assertOk();

        $context = $response->json('context');
        $journey = $response->json('journeys.0');

        $this->assertNotNull($context['destination_pin']);
        $this->assertGreaterThan(0, $context['destination_pin']['walk_metres']);
        $this->assertSame('direct', $journey['type']);
        $this->assertNotNull($journey['destination_pin']);
        $this->assertArrayNotHasKey('origin_pin', $journey);

        $walk = collect($journey['instructions'])->firstWhere('kind', 'walk');
        $this->assertNotNull($walk);
        $this->assertSame('Walk to your pinned destination', $walk['title']);
        $this->assertStringContainsString('walk about', $walk['detail']);
        $this->assertStringContainsString('estimated walking distance', $walk['detail']);

        // The arrival step must still describe the real drop-off stop.
        $arrive = collect($journey['instructions'])->firstWhere('kind', 'arrive');
        $this->assertStringContainsString('marker labelled B', $arrive['detail']);
    }

    public function test_both_pinned_ends_resolve_to_one_direction_and_two_walks(): void
    {
        $response = $this->plan([
            'origin_lat' => 11.2440,
            'origin_lng' => 125.0040,
            'destination_lat' => 11.2280,
            'destination_lng' => 125.0035,
            'at' => '2026-12-02 10:30',
        ])->assertOk();

        $journey = $response->json('journeys.0');

        $this->assertCount(1, $journey['legs']);
        $this->assertNotNull($journey['origin_pin']);
        $this->assertNotNull($journey['destination_pin']);
        $this->assertSame($journey['origin_pin']['route_id'], $journey['destination_pin']['route_id']);

        $walks = collect($journey['instructions'])->where('kind', 'walk')->values();
        $this->assertCount(2, $walks);
        $this->assertStringContainsString('Walk to', $walks[0]['title']);
        $this->assertStringContainsString('pinned destination', $walks[1]['title']);
    }

    public function test_a_destination_pin_far_from_every_route_returns_a_message(): void
    {
        $response = $this->plan([
            'origin_id' => 'city-hall',
            // Out over the water, beyond the mapped road network.
            'destination_lat' => 11.3200,
            'destination_lng' => 125.1200,
            'at' => '2026-12-02 10:30',
        ])->assertOk();

        $this->assertSame([], $response->json('journeys'));
        $this->assertNull($response->json('context.destination_pin'));
        $this->assertStringContainsString('pinned destination', $response->json('message'));
    }

    public function test_two_vehicle_journey_shows_a_b_c_with_transfer(): void
    {
        // Two arbitrary map points: the first is served by airport-bound
        // multicabs, the second by the northern loop. Neither route reaches
        // both, so the planner must join them.
        $response = $this->plan([
            'origin_lat' => 11.210,
            'origin_lng' => 125.025,
            'destination_lat' => 11.240,
            'destination_lng' => 124.985,
            'at' => '2026-12-02 10:30',
        ])->assertOk();

        $journey = $response->json('journeys.0');

        $this->assertSame('transfer', $journey['type']);
        $this->assertCount(3, $journey['markers']);
        $this->assertSame(['A', 'B', 'C'], array_column($journey['markers'], 'label'));
        $this->assertSame('transfer', $journey['markers'][1]['kind']);
        $this->assertCount(2, $journey['legs']);
        $this->assertCount(1, $journey['transfers']);
        $this->assertNotNull($journey['transfer']);

        $firstRoute = $journey['legs'][0]['route']['id'];
        $secondRoute = $journey['legs'][1]['route']['id'];
        $this->assertNotSame($firstRoute, $secondRoute);

        // The first leg ends where the second begins, and the transfer names
        // both routes so the commuter knows what to look for.
        $this->assertSame(
            $journey['legs'][0]['alight']['landmark']['id'],
            $journey['legs'][1]['board']['landmark']['id']
        );

        $arrive = collect($journey['instructions'])->firstWhere('kind', 'arrive');
        $this->assertStringContainsString('marker labelled C', $arrive['detail']);
    }

    public function test_loop_route_rides_around_when_the_destination_is_behind_the_boarding_point(): void
    {
        $response = $this->plan([
            'origin_id' => 'abucay-terminal',
            'destination_id' => 'vg-subdivision',
            'at' => '2026-12-02 10:30',
        ])->assertOk();

        // Abucay and V&G are about 2 km apart, but on MULTI-002 the vehicle
        // reaches V&G only after completing most of its 11 km loop.
        $journey = collect($response->json('journeys'))
            ->first(fn (array $item) => ($item['legs'][0]['route']['code'] ?? null) === 'MULTI-002');

        $this->assertNotNull($journey);
        $this->assertCount(1, $journey['legs']);

        $leg = $journey['legs'][0];
        $coordinates = $leg['geometry']['coordinates'];

        $this->assertSame('outbound', $leg['variant']['direction']);
        $this->assertGreaterThan(5.0, $leg['distance_km']);
        $this->assertGreaterThan(10, count($coordinates));
        // The drawn path is the loop the vehicle travels, not a straight line
        // between Abucay and V&G.
        $this->assertEqualsWithDelta($leg['distance_km'], $this->polylineKm($coordinates), 0.05);
        // Fare is priced from the distance actually ridden, including the loop.
        $this->assertEqualsWithDelta($leg['distance_km'], $leg['fare']['distance_km'], 0.001);

        // Abucay Terminal is a short walk from where the loop picks up, and
        // that walk is its own instruction step rather than only a total.
        $firstStep = $journey['instructions'][0];
        $this->assertSame('walk', $firstStep['kind']);
        $this->assertStringContainsString('Abucay Terminal', $firstStep['detail']);
    }

    public function test_three_routes_are_joined_with_two_transfers(): void
    {
        $this->appendSyntheticNetwork();

        $response = $this->plan([
            'origin_lat' => 11.0005,
            'origin_lng' => 124.0005,
            'destination_lat' => 11.0005,
            'destination_lng' => 124.0595,
            'at' => '2026-12-02 10:30',
        ])->assertOk();

        $journey = $response->json('journeys.0');

        $this->assertSame('transfer', $journey['type']);
        $this->assertSame(
            ['TEST-A', 'TEST-B', 'TEST-C'],
            array_column(array_column($journey['legs'], 'route'), 'code')
        );
        $this->assertCount(2, $journey['transfers']);
        $this->assertCount(3, $journey['fare']['segments']);
        $this->assertSame(['A', 'B', 'C', 'D'], array_column($journey['markers'], 'label'));

        // Every segment is long enough to be a real ride, and the next route
        // starts where the previous one drops the commuter.
        foreach ($journey['legs'] as $leg) {
            $this->assertGreaterThan(1.0, $leg['distance_km']);
        }

        $this->assertSame(
            $journey['legs'][0]['alight']['landmark']['lat'],
            $journey['legs'][1]['board']['landmark']['lat']
        );
        $this->assertSame(
            $journey['legs'][0]['alight']['landmark']['lng'],
            $journey['legs'][1]['board']['landmark']['lng']
        );
    }

    public function test_open_routes_are_never_travelled_in_reverse(): void
    {
        $this->appendSyntheticNetwork();

        // The synthetic routes all run west to east. Asking for the reverse
        // trip must not invent a westbound ride or a shortcut.
        $response = $this->plan([
            'origin_lat' => 11.0005,
            'origin_lng' => 124.0595,
            'destination_lat' => 11.0005,
            'destination_lng' => 124.0005,
            'at' => '2026-12-02 10:30',
        ])->assertOk();

        $this->assertSame([], $response->json('journeys'));
        $this->assertNotNull($response->json('message'));
    }

    public function test_any_road_point_can_be_a_boarding_point(): void
    {
        // Abucay Terminal is not a stop on the downtown multicab corridor, but
        // the route passes close enough to board there safely.
        $response = $this->plan([
            'origin_id' => 'abucay-terminal',
            'destination_id' => 'vg-subdivision',
            'at' => '2026-12-02 10:30',
        ])->assertOk();

        $journey = $response->json('journeys.0');

        $this->assertSame('direct', $journey['type']);
        $this->assertCount(1, $journey['legs']);
        $this->assertLessThanOrEqual(500, $journey['legs'][0]['board']['walk_metres']);
    }

    public function test_every_walking_segment_stays_within_the_five_hundred_metre_limit(): void
    {
        $response = $this->plan([
            'origin_lat' => 11.210,
            'origin_lng' => 125.025,
            'destination_lat' => 11.240,
            'destination_lng' => 124.985,
            'at' => '2026-12-02 10:30',
        ])->assertOk();

        $journeys = $response->json('journeys');
        $this->assertNotSame([], $journeys);

        foreach ($journeys as $journey) {
            // The limit applies to every walk, not only to the total.
            $this->assertSame(500, $journey['walk_limit_metres']);

            foreach ($journey['walk_legs'] as $walk) {
                $this->assertLessThanOrEqual(500, $walk['metres'], $walk['label']);
                $this->assertArrayHasKey('measured', $walk);
                $this->assertArrayHasKey('path', $walk);
            }

            foreach ($journey['legs'] as $leg) {
                $this->assertLessThanOrEqual(500, $leg['board']['walk_metres']);
                $this->assertLessThanOrEqual(500, $leg['alight']['walk_metres']);
            }

            foreach ($journey['transfers'] as $transfer) {
                $this->assertLessThanOrEqual(500, $transfer['walk_metres']);
            }

            // Totals the commuter sees must agree with the segments.
            $this->assertSame($journey['fare']['amount'], $journey['totals']['fare']);
            $this->assertSame($journey['walk_metres'], $journey['totals']['walk_metres']);
            $this->assertSame(count($journey['transfers']), $journey['totals']['transfers']);
            $this->assertSame(
                array_column(array_column($journey['legs'], 'route'), 'code'),
                $journey['totals']['routes']
            );
        }
    }

    public function test_a_transfer_needing_more_than_five_hundred_metres_of_walking_is_rejected(): void
    {
        $this->appendGappedNetwork();

        $response = $this->plan([
            'origin_lat' => 11.100,
            'origin_lng' => 124.0005,
            'destination_lat' => 11.100,
            'destination_lng' => 124.0595,
            'at' => '2026-12-02 10:30',
        ])->assertOk();

        // The two routes end about 650 m apart: walkable on a map, but over
        // the 500 m rule, so no journey may be invented across the gap.
        $this->assertSame([], $response->json('journeys'));
        $this->assertStringContainsString('500 m', $response->json('message'));
        $this->assertStringContainsString('walk', $response->json('message'));
    }

    public function test_walking_distance_falls_back_to_a_conservative_estimate(): void
    {
        $service = app(WalkingDistanceService::class);
        $straight = RouteGeometryService::haversineKm(11.24, 125.00, 11.2409, 125.00) * 1000;
        $walk = $service->estimate(11.24, 125.00, 11.2409, 125.00);

        // No OSRM server is configured in tests, so the distance is labelled
        // as an estimate and is never shorter than the straight line.
        $this->assertFalse($walk['measured']);
        $this->assertNull($walk['path']);
        $this->assertGreaterThan($straight, $walk['metres']);
        $this->assertEqualsWithDelta(ceil($straight * 1.35), $walk['metres'], 1);
        $this->assertSame(500, $service->limit());
    }

    public function test_total_fare_adds_both_segments(): void
    {
        $response = $this->plan([
            'origin_lat' => 11.210,
            'origin_lng' => 125.025,
            'destination_lat' => 11.240,
            'destination_lng' => 124.985,
            'at' => '2026-12-02 10:30',
        ])->assertOk();

        $journey = $response->json('journeys.0');
        $segments = $journey['fare']['segments'];

        $this->assertCount(2, $segments);
        $this->assertEqualsWithDelta(
            $segments[0]['amount'] + $segments[1]['amount'],
            $journey['fare']['amount'],
            0.001
        );
        $this->assertTrue($journey['fare']['is_sample']);
    }

    public function test_unverified_discount_is_not_applied(): void
    {
        $regular = $this->plan([
            'origin_id' => 'city-hall',
            'destination_id' => 'tacloban-airport',
            'at' => '2026-12-02 10:00',
            'category' => 'regular',
        ])->json('journeys.0.legs.0.fare');

        $student = $this->plan([
            'origin_id' => 'city-hall',
            'destination_id' => 'tacloban-airport',
            'at' => '2026-12-02 10:00',
            'category' => 'student',
        ])->json('journeys.0.legs.0.fare');

        $this->assertFalse($student['discount_applied']);
        $this->assertSame($regular['amount'], $student['amount']);
        $this->assertNotEmpty($student['notes']);
    }

    public function test_all_day_loop_routes_are_offered_in_the_morning_evening_and_weekend(): void
    {
        foreach (['2026-12-02 06:00', '2026-12-02 18:00', '2026-12-05 12:00'] as $at) {
            $response = $this->plan([
                'origin_id' => 'abucay-terminal',
                'destination_id' => 'vg-subdivision',
                'at' => $at,
            ])->assertOk();

            $codes = collect($response->json('journeys'))
                ->flatMap(fn ($journey) => $journey['legs'])
                ->pluck('route.code')
                ->unique();

            $this->assertNotSame([], $response->json('journeys'), 'No journey at '.$at);
            $this->assertTrue($codes->contains('MULTI-002'), 'MULTI-002 missing at '.$at);
        }
    }

    public function test_a_route_can_be_boarded_between_recorded_stops(): void
    {
        // Real Street is a morning-only stop, but every direction still passes
        // the road in the afternoon, so the commuter can board there.
        $response = $this->plan([
            'origin_id' => 'real-st',
            'destination_id' => 'robinsons-marasbaras',
            'at' => '2026-12-02 14:00',
        ])->assertOk();

        $this->assertNotSame([], $response->json('journeys'));
        $this->assertNull($response->json('message'));
        $this->assertSame('direct', $response->json('journeys.0.type'));
        $this->assertGreaterThan(0, $response->json('journeys.0.legs.0.board.walk_metres') + 1);
    }

    public function test_routes_outside_their_schedule_are_not_offered(): void
    {
        $file = $this->testDataPath.'/route_schedules.json';
        $data = json_decode((string) file_get_contents($file), true);

        foreach ($data['schedules'] as &$schedule) {
            if (($schedule['id'] ?? null) === 'sched-eb389b3b') {
                $schedule['end_time'] = '09:00';
            }
        }

        unset($schedule);
        file_put_contents($file, json_encode($data));

        $response = $this->plan([
            'origin_id' => 'abucay-terminal',
            'destination_id' => 'vg-subdivision',
            'at' => '2026-12-02 10:30',
        ])->assertOk();

        $codes = collect($response->json('journeys'))
            ->flatMap(fn ($journey) => $journey['legs'])
            ->pluck('route.code');

        $this->assertNotContains('JEEP-001', $codes);
        $this->assertContains('MULTI-002', $codes);
    }

    public function test_archived_sample_routes_are_never_offered(): void
    {
        $response = $this->plan([
            'origin_id' => 'abucay-terminal',
            'destination_id' => 'vg-subdivision',
            'at' => '2026-12-06 23:30',
        ])->assertOk();

        $codes = collect($response->json('journeys'))
            ->flatMap(fn ($journey) => $journey['legs'])
            ->pluck('route.code');

        $this->assertNotContains('J01', $codes);
        $this->assertNotContains('J02', $codes);
        $this->assertNotContains('M01', $codes);
        $this->assertNotContains('M02', $codes);
    }

    public function test_unpublished_route_is_never_offered(): void
    {
        $response = $this->plan([
            'origin_id' => 'caibaan',
            'destination_id' => 'city-hall',
            'at' => '2026-12-02 10:00',
        ])->assertOk();

        $this->assertSame([], $response->json('journeys'));
    }

    public function test_active_one_way_restriction_blocks_the_variant(): void
    {
        $file = $this->testDataPath.'/road_restrictions.json';
        $data = json_decode((string) file_get_contents($file), true);
        $data['restrictions'][] = [
            'id' => 'res-test-multi002-evening',
            'name' => 'TEST – evening one-way',
            'road' => 'Test Road (sample)',
            'description' => 'Temporary test restriction.',
            'prohibited_variant_ids' => ['var-multi002-loop-fbab'],
            'days' => ['mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun'],
            'start_time' => '16:00',
            'end_time' => '19:00',
            'effective_from' => '2026-01-01',
            'effective_to' => null,
            'status' => 'verified',
            'verified_by' => 'test',
            'label' => 'TEST',
        ];
        file_put_contents($file, json_encode($data));

        $blocked = $this->plan([
            'origin_id' => 'abucay-terminal',
            'destination_id' => 'vg-subdivision',
            'at' => '2026-12-02 17:00',
        ])->assertOk();

        // Other loops still reach Abucay, but the blocked direction must never
        // be offered while the rule is active.
        $routesUsed = collect($blocked->json('journeys'))->flatMap(fn ($journey) => $journey['legs'])->pluck('route.id');
        $this->assertNotContains('route-ed8f7a73', $routesUsed);

        $notice = collect($blocked->json('notices'))->firstWhere('kind', 'one_way');
        $this->assertNotNull($notice);
        $this->assertStringContainsString('Test Road (sample)', $notice['title']);
        $this->assertStringContainsString('one-way', $notice['detail']);

        $allowed = $this->plan([
            'origin_id' => 'abucay-terminal',
            'destination_id' => 'vg-subdivision',
            'at' => '2026-12-02 10:00',
        ])->assertOk();

        $this->assertNotSame([], $allowed->json('journeys'));
        $this->assertNull(collect($allowed->json('notices'))->firstWhere('kind', 'one_way'));
    }

    public function test_geometry_follows_the_stored_linestring(): void
    {
        $response = $this->plan([
            'origin_id' => 'abucay-terminal',
            'destination_id' => 'vg-subdivision',
            'at' => '2026-12-02 10:30',
        ])->assertOk();

        foreach ($response->json('journeys.0.legs') as $leg) {
            $this->assertSame('LineString', $leg['geometry']['type']);
            $this->assertGreaterThanOrEqual(2, count($leg['geometry']['coordinates']));
            $this->assertSame($leg['variant']['geometry_id'], $leg['variant']['geometry_id']);
        }
    }

    public function test_approved_reroute_overrides_geometry_inside_its_period(): void
    {
        $this->storeTestReroutes([[
            'id' => 'reroute-test-j01',
            'reason' => 'Test road works',
            'route_ids' => ['route-j01'],
            'direction' => 'outbound',
            'start_at' => '2026-12-08 00:00',
            'end_at' => '2026-12-14 23:59',
            'geometry_id' => 'geom-j01-out-reroute',
            'stops' => ['city-hall', 'justice-romualdez', 'sagkahan', 'robinsons-marasbaras'],
            'status' => 'approved',
        ]]);

        $schedules = app(RouteScheduleService::class);
        $variant = app(TransportationDataProvider::class)->variantById('var-j01-out-day');

        $inside = $schedules->now('2026-12-10 10:00');
        $this->assertSame('geom-j01-out-reroute', $schedules->effectiveGeometryId($variant, $inside));
        $this->assertSame(
            ['city-hall', 'justice-romualdez', 'sagkahan', 'robinsons-marasbaras'],
            $schedules->effectiveStops($variant, $inside)
        );

        $after = $schedules->now('2027-01-15 10:00');
        $this->assertSame('geom-j01-out', $schedules->effectiveGeometryId($variant, $after));
    }

    public function test_expired_reroute_is_ignored(): void
    {
        $this->storeTestReroutes([[
            'id' => 'reroute-test-expired',
            'reason' => 'Test expired detour',
            'route_ids' => ['route-m02'],
            'direction' => 'outbound',
            'start_at' => '2026-10-01 00:00',
            'end_at' => '2026-10-05 23:59',
            'geometry_id' => 'geom-m01-out',
            'status' => 'approved',
        ]]);

        $schedules = app(RouteScheduleService::class);
        $variant = app(TransportationDataProvider::class)->variantById('var-m02-out');

        $inside = $schedules->now('2026-11-03 10:00');
        $this->assertSame('geom-m02-out', $schedules->effectiveGeometryId($variant, $inside));
    }

    /** Straight-line length of a stored geometry, in kilometres. */
    protected function polylineKm(array $coordinates): float
    {
        $km = 0.0;

        for ($i = 1, $count = count($coordinates); $i < $count; $i++) {
            $km += RouteGeometryService::haversineKm(
                (float) $coordinates[$i - 1][1],
                (float) $coordinates[$i - 1][0],
                (float) $coordinates[$i][1],
                (float) $coordinates[$i][0]
            );
        }

        return $km;
    }

    /**
     * Add three short routes far from Tacloban, joined end to end, to exercise
     * a two-transfer journey without disturbing the real network.
     */
    protected function appendSyntheticNetwork(): void
    {
        $routes = json_decode((string) file_get_contents($this->testDataPath.'/routes.json'), true);
        $variants = json_decode((string) file_get_contents($this->testDataPath.'/route_variants.json'), true);
        $schedules = json_decode((string) file_get_contents($this->testDataPath.'/route_schedules.json'), true);
        $geometries = json_decode((string) file_get_contents($this->testDataPath.'/route_geometries.json'), true);

        $segments = [
            ['A', 124.000, 124.020, 'jeepney'],
            ['B', 124.020, 124.040, 'multicab'],
            ['C', 124.040, 124.060, 'jeepney'],
        ];

        foreach ($segments as [$suffix, $from, $to, $vehicle]) {
            $routes['routes'][] = [
                'id' => 'route-test-'.strtolower($suffix),
                'code' => 'TEST-'.$suffix,
                'name' => 'Synthetic test route '.$suffix,
                'vehicle_type' => $vehicle,
                'route_type' => 'linear',
                'signage' => 'TEST '.$suffix,
                'status' => 'verified',
                'verification_status' => 'verified',
                'fare_reference' => 'fare-jeepney-c62da7',
            ];

            $schedules['schedules'][] = [
                'id' => 'sched-test-'.strtolower($suffix),
                'route_id' => 'route-test-'.strtolower($suffix),
                'name' => 'Synthetic service',
                'days' => [],
                'start_time' => '00:00',
                'end_time' => '23:59',
                'effective_from' => null,
                'effective_to' => null,
                'status' => 'published',
                'label' => 'TEST',
            ];

            $variants['variants'][] = [
                'id' => 'var-test-'.strtolower($suffix),
                'route_id' => 'route-test-'.strtolower($suffix),
                'direction' => 'outbound',
                'schedule_id' => 'sched-test-'.strtolower($suffix),
                'geometry_id' => 'geom-test-'.strtolower($suffix),
                'stops' => [],
                'status' => 'published',
            ];

            $geometries['geometries'][] = [
                'id' => 'geom-test-'.strtolower($suffix),
                'route_code' => 'TEST-'.$suffix,
                'direction' => 'outbound',
                'type' => 'LineString',
                'coordinates' => [[$from, 11.0], [$to, 11.0]],
            ];
        }

        File::put($this->testDataPath.'/routes.json', json_encode($routes, JSON_UNESCAPED_SLASHES));
        File::put($this->testDataPath.'/route_variants.json', json_encode($variants, JSON_UNESCAPED_SLASHES));
        File::put($this->testDataPath.'/route_schedules.json', json_encode($schedules, JSON_UNESCAPED_SLASHES));
        File::put($this->testDataPath.'/route_geometries.json', json_encode($geometries, JSON_UNESCAPED_SLASHES));
    }

    /**
     * Two routes that come close but leave a gap wider than the walking limit.
     */
    protected function appendGappedNetwork(): void
    {
        $routes = json_decode((string) file_get_contents($this->testDataPath.'/routes.json'), true);
        $variants = json_decode((string) file_get_contents($this->testDataPath.'/route_variants.json'), true);
        $schedules = json_decode((string) file_get_contents($this->testDataPath.'/route_schedules.json'), true);
        $geometries = json_decode((string) file_get_contents($this->testDataPath.'/route_geometries.json'), true);

        $segments = [
            ['G1', 124.000, 124.020],
            ['G2', 124.026, 124.060],
        ];

        foreach ($segments as [$suffix, $from, $to]) {
            $id = 'route-test-'.strtolower($suffix);

            $routes['routes'][] = [
                'id' => $id,
                'code' => 'TEST-'.$suffix,
                'name' => 'Gapped test route '.$suffix,
                'vehicle_type' => 'jeepney',
                'route_type' => 'linear',
                'signage' => 'TEST '.$suffix,
                'status' => 'verified',
                'verification_status' => 'verified',
                'fare_reference' => 'fare-jeepney-c62da7',
            ];

            $schedules['schedules'][] = [
                'id' => 'sched-test-'.strtolower($suffix),
                'route_id' => $id,
                'name' => 'Gapped synthetic service',
                'days' => [],
                'start_time' => '00:00',
                'end_time' => '23:59',
                'effective_from' => null,
                'effective_to' => null,
                'status' => 'published',
                'label' => 'TEST',
            ];

            $variants['variants'][] = [
                'id' => 'var-test-'.strtolower($suffix),
                'route_id' => $id,
                'direction' => 'outbound',
                'schedule_id' => 'sched-test-'.strtolower($suffix),
                'geometry_id' => 'geom-test-'.strtolower($suffix),
                'stops' => [],
                'status' => 'published',
            ];

            $geometries['geometries'][] = [
                'id' => 'geom-test-'.strtolower($suffix),
                'route_code' => 'TEST-'.$suffix,
                'direction' => 'outbound',
                'type' => 'LineString',
                'coordinates' => [[$from, 11.1], [$to, 11.1]],
            ];
        }

        File::put($this->testDataPath.'/routes.json', json_encode($routes, JSON_UNESCAPED_SLASHES));
        File::put($this->testDataPath.'/route_variants.json', json_encode($variants, JSON_UNESCAPED_SLASHES));
        File::put($this->testDataPath.'/route_schedules.json', json_encode($schedules, JSON_UNESCAPED_SLASHES));
        File::put($this->testDataPath.'/route_geometries.json', json_encode($geometries, JSON_UNESCAPED_SLASHES));
    }

    /** Append reroute records to the disposable test data only. */
    protected function storeTestReroutes(array $reroutes): void
    {
        $file = $this->testDataPath.'/temporary_reroutes.json';
        $payload = json_decode((string) file_get_contents($file), true);
        $payload['reroutes'] = array_merge(
            is_array($payload['reroutes'] ?? null) ? $payload['reroutes'] : [],
            $reroutes
        );

        File::put($file, json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    }

    public function test_commuter_search_does_not_write_transportation_data(): void
    {
        $hashAll = function (): string {
            $hashes = [];
            foreach (glob($this->testDataPath.'/*.json') ?: [] as $file) {
                $hashes[basename($file)] = md5_file($file);
            }
            ksort($hashes);

            return md5(json_encode($hashes));
        };

        $before = $hashAll();

        $this->plan([
            'origin_id' => 'city-hall',
            'destination_id' => 'tacloban-airport',
            'at' => '2026-12-02 10:00',
        ])->assertOk();

        $this->assertSame($before, $hashAll());
        $this->assertSame([], glob($this->testDataPath.'/backups/*.json') ?: []);
    }
}

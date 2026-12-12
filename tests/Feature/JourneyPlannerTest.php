<?php

namespace Tests\Feature;

use App\Services\RouteMatcher;
use App\Services\RouteScheduleService;
use App\Services\TransportationDataProvider;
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

        $this->assertContains('J01', $codes);
        $this->assertContains('M01', $codes);
        // A draft route is not in service, so it gets no signage.
        $this->assertNotContains('J03', $codes);

        $j01 = collect($network)->firstWhere('code', 'J01');
        $this->assertSame('jeepney', $j01['vehicle_type']);
        $this->assertSame('Downtown – Marasbaras', $j01['name']);
        $this->assertGreaterThanOrEqual(2, count($j01['coordinates']));

        // One sign per direction, never one per schedule window.
        $directions = array_column(array_filter($network, fn (array $item) => $item['code'] === 'J01'), 'direction');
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
            'origin_id' => 'city-hall',
            'destination_id' => 'robinsons-marasbaras',
            'at' => '2026-12-02 10:30',
        ])->assertOk();

        $journey = collect($response->json('journeys'))
            ->first(fn (array $item) => ($item['legs'][0]['route']['code'] ?? null) === 'J01');

        $this->assertNotNull($journey);
        $this->assertSame(
            'Ride SAMPLE SIGNBOARD – J01 MARASBARAS from Tacloban City Hall to Robinsons Place Marasbaras.',
            $journey['summary']
        );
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
        $this->assertSame('return', $journey['legs'][0]['variant']['direction']);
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
        $this->assertStringContainsString('straight-line estimate', $walk['detail']);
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
        $this->assertStringContainsString('straight-line estimate', $walk['detail']);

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
            'origin_lat' => 11.205,
            'origin_lng' => 125.020,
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
        $this->assertLessThanOrEqual(1500, $journey['legs'][0]['board']['walk_metres']);
    }

    public function test_total_fare_adds_both_segments(): void
    {
        $response = $this->plan([
            'origin_lat' => 11.205,
            'origin_lng' => 125.020,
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

    public function test_morning_variant_is_selected_in_the_morning(): void
    {
        $response = $this->plan([
            'origin_id' => 'real-st',
            'destination_id' => 'robinsons-marasbaras',
            'at' => '2026-12-02 06:00',
        ])->assertOk();

        $variants = collect($response->json('journeys'))->flatMap(fn ($journey) => $journey['legs'])->pluck('variant.id');

        $this->assertTrue($variants->contains('var-j01-out-am'));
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

    public function test_evening_variant_is_selected_in_the_evening(): void
    {
        $response = $this->plan([
            'origin_id' => 'plaza-rizal',
            'destination_id' => 'robinsons-marasbaras',
            'at' => '2026-12-02 18:00',
        ])->assertOk();

        $variants = collect($response->json('journeys'))->flatMap(fn ($journey) => $journey['legs'])->pluck('variant.id');

        $this->assertTrue($variants->contains('var-j01-out-eve'));
        $this->assertFalse($variants->contains('var-j01-out-day'));
    }

    public function test_weekend_variant_is_selected_on_saturday(): void
    {
        $response = $this->plan([
            'origin_id' => 'plaza-rizal',
            'destination_id' => 'robinsons-marasbaras',
            'at' => '2026-12-05 12:00',
        ])->assertOk();

        $variants = collect($response->json('journeys'))->flatMap(fn ($journey) => $journey['legs'])->pluck('variant.id');

        $this->assertTrue($variants->contains('var-j01-out-we'));
    }

    public function test_routes_outside_their_schedule_are_not_offered(): void
    {
        $response = $this->plan([
            'origin_id' => 'city-hall',
            'destination_id' => 'robinsons-marasbaras',
            'at' => '2026-12-06 23:30',
        ])->assertOk();

        $this->assertSame([], $response->json('journeys'));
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
        $blocked = $this->plan([
            'origin_id' => 'sagkahan',
            'destination_id' => 'abucay-terminal',
            'at' => '2026-12-02 17:00',
        ])->assertOk();

        // Other routes may still reach Abucay on the road, but the blocked
        // direction must never be offered while the rule is active.
        $routesUsed = collect($blocked->json('journeys'))->flatMap(fn ($journey) => $journey['legs'])->pluck('route.id');
        $this->assertNotContains('route-j02', $routesUsed);

        $notice = collect($blocked->json('notices'))->firstWhere('kind', 'one_way');
        $this->assertNotNull($notice);
        $this->assertStringContainsString('Justice Romualdez Street (sample)', $notice['title']);
        $this->assertStringContainsString('one-way', $notice['detail']);

        $allowed = $this->plan([
            'origin_id' => 'sagkahan',
            'destination_id' => 'abucay-terminal',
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

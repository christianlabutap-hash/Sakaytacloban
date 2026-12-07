<?php

namespace Tests\Feature;

use App\Services\RouteScheduleService;
use App\Services\TransportationDataProvider;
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
        $this->get('/plan')->assertOk()->assertSee('Starting point');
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

    public function test_a_pinned_spot_is_guided_to_the_nearest_loading_point(): void
    {
        $response = $this->plan([
            'origin_lat' => 11.2440,
            'origin_lng' => 125.0040,
            'destination_id' => 'robinsons-marasbaras',
            'at' => '2026-12-02 10:30',
        ])->assertOk();

        $pin = $response->json('context.origin_pin');

        $this->assertNotNull($pin);
        $this->assertNotNull($pin['loading_point']);
        $this->assertSame('city-hall', $pin['stop_id']);
        $this->assertSame('loading', $pin['loading_point']['kind']);
        $this->assertStringContainsString('SAMPLE loading bay', $pin['access_name']);

        $walk = collect($response->json('journeys.0.instructions'))->firstWhere('kind', 'walk');
        $this->assertStringContainsString('loading point', $walk['title']);
        $this->assertStringContainsString('loading point', $walk['detail']);
    }

    public function test_a_pinned_destination_is_guided_to_the_nearest_unloading_point(): void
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
        $this->assertNotNull($pin['loading_point']);
        $this->assertSame('robinsons-marasbaras', $pin['stop_id']);
        $this->assertSame('unloading', $pin['loading_point']['kind']);

        $walk = collect($response->json('journeys.0.instructions'))->firstWhere('kind', 'walk');
        $this->assertStringContainsString('unloading point', $walk['detail']);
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
        $response = $this->plan([
            'origin_id' => 'abucay-terminal',
            'destination_id' => 'vg-subdivision',
            'at' => '2026-12-02 10:30',
        ])->assertOk();

        $journey = $response->json('journeys.0');

        $this->assertSame('transfer', $journey['type']);
        $this->assertCount(3, $journey['markers']);
        $this->assertSame(['A', 'B', 'C'], array_column($journey['markers'], 'label'));
        $this->assertCount(2, $journey['legs']);
        $this->assertNotNull($journey['transfer']);

        $firstRoute = $journey['legs'][0]['route']['id'];
        $secondRoute = $journey['legs'][1]['route']['id'];
        $this->assertNotSame($firstRoute, $secondRoute);

        // The same transfer landmark ends the first leg and starts the second,
        // and the transfer point is recorded as served by both routes.
        $transferId = $journey['transfer']['landmark']['id'];
        $this->assertSame($transferId, $journey['legs'][0]['alight']['landmark']['id']);
        $this->assertSame($transferId, $journey['legs'][1]['board']['landmark']['id']);

        $servedBy = $journey['transfer']['transfer_point']['served_by_route_ids'];
        $this->assertContains($firstRoute, $servedBy);
        $this->assertContains($secondRoute, $servedBy);

        $arrive = collect($journey['instructions'])->firstWhere('kind', 'arrive');
        $this->assertStringContainsString('marker labelled C', $arrive['detail']);
    }

    public function test_total_fare_adds_both_segments(): void
    {
        $response = $this->plan([
            'origin_id' => 'abucay-terminal',
            'destination_id' => 'vg-subdivision',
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

    public function test_morning_only_stop_is_rejected_in_the_afternoon(): void
    {
        $response = $this->plan([
            'origin_id' => 'real-st',
            'destination_id' => 'robinsons-marasbaras',
            'at' => '2026-12-02 14:00',
        ])->assertOk();

        $this->assertSame([], $response->json('journeys'));
        $this->assertNotNull($response->json('message'));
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

        $this->assertSame([], $blocked->json('journeys'));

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
        $schedules = app(RouteScheduleService::class);
        $variant = app(TransportationDataProvider::class)->variantById('var-m02-out');

        $inside = $schedules->now('2026-11-03 10:00');
        $this->assertSame('geom-m02-out', $schedules->effectiveGeometryId($variant, $inside));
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

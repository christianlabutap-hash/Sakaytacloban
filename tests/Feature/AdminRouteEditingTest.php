<?php

namespace Tests\Feature;

use App\Services\RouteScheduleService;
use App\Services\TransportationDataProvider;
use Tests\TestCase;

/**
 * Route map editor behaviour: drawing and saving geometry, stop ordering,
 * creating/duplicating directions, ordering stops, and GeoJSON import/export.
 *
 * Also checks the role limits on variant status and that unusable paths are
 * rejected rather than stored.
 */
class AdminRouteEditingTest extends TestCase
{
    protected function signInAs(string $email = 'admin@tomeco.local', string $password = 'SakayTacloban#2026'): void
    {
        $this->post('/admin/login', ['email' => $email, 'password' => $password])
            ->assertRedirect('/admin');
    }

    public function test_map_editor_loads_the_stored_path(): void
    {
        $this->signInAs();

        $this->get('/admin/routes/route-j01/editor?direction=outbound')
            ->assertOk()
            ->assertSee('initialCoordinates')
            ->assertSee('Draw path by clicking roads');
    }

    public function test_manual_geometry_can_be_saved_and_is_logged(): void
    {
        $this->signInAs();

        $coordinates = [
            [125.0040, 11.2445],
            [125.0042, 11.2438],
            [125.0044, 11.2430],
            [125.0046, 11.2422],
        ];

        $this->post('/admin/routes/route-j01/geometry', [
            'variant_id' => 'var-j01-out-day',
            'direction' => 'outbound',
            'geometry_id' => 'geom-j01-out',
            'coordinates' => json_encode($coordinates),
            'stops' => ['city-hall', 'justice-romualdez', 'robinsons-marasbaras'],
        ])->assertRedirect();

        $geometry = app(TransportationDataProvider::class)->geometryById('geom-j01-out');
        $this->assertCount(4, $geometry['coordinates']);
        $this->assertSame('Redrawn by TOMECO personnel', $geometry['label']);

        $variant = app(TransportationDataProvider::class)->variantById('var-j01-out-day');
        $this->assertSame(['city-hall', 'justice-romualdez', 'robinsons-marasbaras'], $variant['stops']);

        $actions = array_column(app(TransportationDataProvider::class)->logEntries(), 'action');
        $this->assertContains('geometry.saved', $actions);
        $this->assertContains('variant.updated', $actions);
    }

    public function test_geometry_outside_the_city_is_rejected(): void
    {
        $this->signInAs();

        $this->from('/admin/routes/route-j01/editor')
            ->post('/admin/routes/route-j01/geometry', [
                'variant_id' => 'var-j01-out-day',
                'direction' => 'outbound',
                'geometry_id' => 'geom-j01-out',
                'coordinates' => json_encode([[10.0, 10.0], [11.0, 11.0]]),
            ])
            ->assertSessionHasErrors('coordinates');
    }

    public function test_geometry_requires_at_least_two_points(): void
    {
        $this->signInAs();

        $this->from('/admin/routes/route-j01/editor')
            ->post('/admin/routes/route-j01/geometry', [
                'variant_id' => 'var-j01-out-day',
                'direction' => 'outbound',
                'geometry_id' => 'geom-j01-out',
                'coordinates' => json_encode([[125.004, 11.244]]),
            ])
            ->assertSessionHasErrors('coordinates');
    }

    public function test_snapping_reports_unavailable_without_a_configured_service(): void
    {
        $this->signInAs();

        $this->postJson('/admin/snapping/match', [
            'coordinates' => [[125.0040, 11.2445], [125.0044, 11.2430]],
        ])
            ->assertOk()
            ->assertJson(['available' => false]);
    }

    public function test_route_export_returns_geojson_line_strings(): void
    {
        $this->signInAs();

        $response = $this->get('/admin/routes/route-j01/export')->assertOk();

        $payload = $response->json();

        $this->assertSame('FeatureCollection', $payload['type']);

        $lineStrings = collect($payload['features'])
            ->filter(fn (array $feature) => ($feature['geometry']['type'] ?? null) === 'LineString');

        $this->assertTrue($lineStrings->isNotEmpty());
        $this->assertNotEmpty($lineStrings->first()['geometry']['coordinates']);
    }

    public function test_a_manual_code_is_ignored_and_codes_stay_unique(): void
    {
        $this->signInAs();

        $this->from('/admin/routes/create')
            ->post('/admin/routes', [
                'code' => 'J01',
                'name' => 'Duplicate code attempt',
                'vehicle_type' => 'jeepney',
                'status' => 'draft',
            ])
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $routes = app(TransportationDataProvider::class)->routes();
        $route = $routes[count($routes) - 1];

        $this->assertNotSame('J01', $route['code']);
        $this->assertMatchesRegularExpression('/^JEEP-\d{3}$/', $route['code']);
    }

    public function test_editor_shows_every_landmark_as_a_map_point(): void
    {
        $this->signInAs();

        $this->get('/admin/routes/route-j03/editor')
            ->assertOk()
            ->assertSee('Show all landmarks')
            ->assertSee('Create reverse direction')
            ->assertSee('caibaan')
            ->assertSee('tacloban-airport');
    }

    public function test_tomeco_can_create_the_reverse_direction_in_one_action(): void
    {
        $this->signInAs();

        $this->post('/admin/routes/route-j03/variants/var-j03-draft/duplicate', [
            'direction' => 'return',
            'schedule_id' => 'sched-j03-draft',
            'status' => 'draft',
            'copy_stops' => '1',
            'reverse' => '1',
        ])->assertRedirect();

        $data = app(TransportationDataProvider::class);
        $return = collect($data->variantsForRoute('route-j03'))
            ->firstWhere('direction', 'return');

        $this->assertNotNull($return);
        $this->assertSame(
            ['city-hall', 'gaisano-central', 'san-jose', 'caibaan'],
            $return['stops']
        );

        $source = $data->geometryById('geom-j03-draft');
        $reversed = $data->geometryById($return['geometry_id']);

        $this->assertNotNull($reversed);
        $this->assertSame($source['coordinates'][0], $reversed['coordinates'][count($reversed['coordinates']) - 1]);
        $this->assertSame($source['coordinates'][count($source['coordinates']) - 1], $reversed['coordinates'][0]);
        $this->assertStringContainsString('Reversed from geom-j03-draft', $reversed['label']);

        $actions = array_column($data->logEntries(), 'action');
        $this->assertContains('variant.duplicated', $actions);
        $this->assertContains('geometry.duplicated', $actions);
    }

    public function test_new_route_is_saved_as_a_draft(): void
    {
        $this->signInAs();

        $provider = app(TransportationDataProvider::class);
        $before = count($provider->routes());

        $this->post('/admin/routes', [
            'name' => 'Test route for validation',
            'vehicle_type' => 'multicab',
            'status' => 'draft',
        ])->assertSessionHasNoErrors()->assertRedirect();

        // Resolve again after the request: the provider is not a singleton and
        // each instance keeps its own decoded-file cache.
        $routes = app(TransportationDataProvider::class)->routes();
        $this->assertCount($before + 1, $routes);

        // Codes are generated from the existing sequence; a manual code is
        // neither accepted nor required.
        $route = $routes[count($routes) - 1];

        $this->assertMatchesRegularExpression('/^MULTI-\d{3}$/', $route['code']);
        $this->assertSame('draft', $route['status']);

        // A brand-new route has no direction yet, but the editor still opens and
        // offers to add one instead of dead-ending.
        $this->get('/admin/routes/'.$route['id'].'/editor')
            ->assertOk()
            ->assertSee('Add a direction')
            ->assertSee('Start by adding a direction');
    }

    public function test_a_drawn_closed_loop_creates_geometry_and_a_default_direction(): void
    {
        $this->signInAs();

        $coordinates = [
            [125.0040, 11.2445],
            [125.0045, 11.2445],
            [125.0045, 11.2440],
            [125.0040, 11.2440],
            [125.0040, 11.2445],
        ];

        $this->post('/admin/routes', [
            'name' => 'Drawn loop test',
            'vehicle_type' => 'jeepney',
            'status' => 'draft',
            'coordinates' => json_encode($coordinates),
        ])->assertSessionHasNoErrors()->assertRedirect();

        $provider = app(TransportationDataProvider::class);
        $routes = $provider->routes();
        $route = $routes[count($routes) - 1];

        $this->assertSame('loop', $route['route_type']);
        $this->assertMatchesRegularExpression('/^JEEP-\d{3}$/', $route['code']);
        $this->assertNull($route['origin_landmark_id']);
        $this->assertNull($route['destination_landmark_id']);

        $variant = $provider->variantsForRoute($route['id'])[0] ?? null;
        $this->assertNotNull($variant);
        $this->assertSame('outbound', $variant['direction']);

        $geometry = $provider->geometryById($variant['geometry_id']);
        $this->assertTrue($geometry['loop']);
        $this->assertCount(count($coordinates), $geometry['coordinates']);
        $this->assertSame($coordinates[0], $geometry['coordinates'][0]);
    }

    public function test_an_unclosed_drawn_path_is_rejected(): void
    {
        $this->signInAs();

        $this->from('/admin/routes/create')
            ->post('/admin/routes', [
                'vehicle_type' => 'jeepney',
                'coordinates' => json_encode([
                    [125.0040, 11.2445],
                    [125.0080, 11.2445],
                    [125.0080, 11.2400],
                ]),
            ])
            ->assertSessionHasErrors('coordinates');
    }

    public function test_editor_role_can_still_map_routes(): void
    {
        $this->signInAs('editor@tomeco.local', 'Editor#2026');

        $this->get('/admin/routes/route-j01/editor')->assertOk();
        $this->get('/admin/routes/create')->assertOk();
    }

    public function test_map_routes_page_filters_by_vehicle_type(): void
    {
        $this->signInAs();

        // Route management is the single page for the list and map.
        $this->get('/admin/routes?vehicle=jeepney')
            ->assertOk()
            ->assertSee('J01')
            ->assertDontSee('M02');

        $this->get('/admin/routes?vehicle=multicab')
            ->assertOk()
            ->assertSee('M02')
            ->assertDontSee('J01');
    }

    public function test_a_missing_direction_can_be_created_before_mapping(): void
    {
        $this->signInAs();

        $this->post('/admin/routes/route-j03/variants', [
            'direction' => 'return',
            'schedule_id' => 'sched-j03-draft',
            'status' => 'draft',
            'notes' => 'Automated test direction',
        ])->assertRedirect();

        $variants = app(TransportationDataProvider::class)->variantsForRoute('route-j03');
        $returnVariant = collect($variants)->firstWhere('direction', 'return');

        $this->assertNotNull($returnVariant);
        $this->assertNull($returnVariant['geometry_id']);
        $this->assertSame('draft', $returnVariant['status']);

        $actions = array_column(app(TransportationDataProvider::class)->logEntries(), 'action');
        $this->assertContains('variant.created', $actions);
    }

    public function test_duplicate_direction_for_the_same_schedule_is_rejected(): void
    {
        $this->signInAs();

        $payload = [
            'direction' => 'return',
            'schedule_id' => 'sched-j03-draft',
            'status' => 'draft',
        ];

        $this->post('/admin/routes/route-j03/variants', $payload)->assertRedirect();

        $this->from('/admin/routes/route-j03/editor')
            ->post('/admin/routes/route-j03/variants', $payload)
            ->assertSessionHasErrors('direction');
    }

    public function test_a_direction_requires_a_schedule_owned_by_the_route(): void
    {
        $this->signInAs();

        $this->from('/admin/routes/route-j03/editor')
            ->post('/admin/routes/route-j03/variants', [
                'direction' => 'return',
                'schedule_id' => 'sched-j01-am',
            ])
            ->assertSessionHasErrors('schedule_id');
    }

    public function test_editor_role_cannot_create_a_published_variant(): void
    {
        $this->signInAs('editor@tomeco.local', 'Editor#2026');

        $this->from('/admin/routes/route-j03/editor')
            ->post('/admin/routes/route-j03/variants', [
                'direction' => 'return',
                'schedule_id' => 'sched-j03-draft',
                'status' => 'published',
            ])
            ->assertSessionHasErrors('status');

        $this->assertCount(1, app(TransportationDataProvider::class)->variantsForRoute('route-j03'));
    }

    public function test_publisher_can_create_a_published_variant_and_save_its_status(): void
    {
        $this->signInAs('publisher@tomeco.local', 'Publisher#2026');

        $this->post('/admin/routes/route-j03/variants', [
            'direction' => 'return',
            'schedule_id' => 'sched-j03-draft',
            'status' => 'published',
        ])->assertRedirect();

        $returnVariant = collect(app(TransportationDataProvider::class)->variantsForRoute('route-j03'))
            ->firstWhere('direction', 'return');

        $this->assertSame('published', $returnVariant['status']);

        $this->post('/admin/routes/route-j01/geometry', [
            'variant_id' => 'var-j01-out-day',
            'direction' => 'outbound',
            'geometry_id' => 'geom-j01-out',
            'coordinates' => json_encode([[125.0040, 11.2445], [125.0044, 11.2430]]),
            'status' => 'published',
        ])->assertRedirect();

        $variant = app(TransportationDataProvider::class)->variantById('var-j01-out-day');
        $this->assertSame('published', $variant['status']);
    }

    public function test_editor_cannot_publish_a_variant_when_saving_geometry(): void
    {
        $this->signInAs('editor@tomeco.local', 'Editor#2026');

        $this->from('/admin/routes/route-j01/editor')
            ->post('/admin/routes/route-j01/geometry', [
                'variant_id' => 'var-j01-out-day',
                'direction' => 'outbound',
                'geometry_id' => 'geom-j01-out',
                'coordinates' => json_encode([[125.0040, 11.2445], [125.0044, 11.2430]]),
                'status' => 'published',
            ])
            ->assertSessionHasErrors('status');
    }

    public function test_variant_without_a_drawn_path_is_never_offered(): void
    {
        $schedules = app(RouteScheduleService::class);
        $variant = app(TransportationDataProvider::class)->variantById('var-j01-out-day');
        $variant['status'] = 'published';
        $variant['geometry_id'] = null;

        $this->assertFalse($schedules->variantIsAvailable($variant, $schedules->now('2026-12-02 10:00')));
    }

    public function test_editor_no_longer_offers_separate_point_placement(): void
    {
        $this->signInAs();

        $this->get('/admin/routes/route-j01/editor')
            ->assertOk()
            ->assertDontSee('Boarding and drop-off points')
            ->assertDontSee('Place boarding point')
            ->assertDontSee('Place drop-off point');
    }

    public function test_stop_order_can_be_reordered_and_is_saved_in_that_order(): void
    {
        $this->signInAs();

        $this->post('/admin/routes/route-j01/geometry', [
            'variant_id' => 'var-j01-out-day',
            'direction' => 'outbound',
            'geometry_id' => 'geom-j01-out',
            'coordinates' => json_encode([[125.0040, 11.2445], [125.0044, 11.2430]]),
            'stops' => ['city-hall', 'robinsons-marasbaras', 'sagkahan'],
            'stops_submitted' => '1',
        ])->assertRedirect();

        $variant = app(TransportationDataProvider::class)->variantById('var-j01-out-day');

        $this->assertSame(['city-hall', 'robinsons-marasbaras', 'sagkahan'], $variant['stops']);
    }

    public function test_clearing_all_stops_is_saved(): void
    {
        $this->signInAs();

        $this->post('/admin/routes/route-j01/geometry', [
            'variant_id' => 'var-j01-out-day',
            'direction' => 'outbound',
            'geometry_id' => 'geom-j01-out',
            'coordinates' => json_encode([[125.0040, 11.2445], [125.0044, 11.2430]]),
            'stops_submitted' => '1',
        ])->assertRedirect();

        $variant = app(TransportationDataProvider::class)->variantById('var-j01-out-day');

        $this->assertSame([], $variant['stops']);
    }

    public function test_duplicate_stops_are_collapsed_keeping_first_position(): void
    {
        $this->signInAs();

        $this->post('/admin/routes/route-j01/geometry', [
            'variant_id' => 'var-j01-out-day',
            'direction' => 'outbound',
            'geometry_id' => 'geom-j01-out',
            'coordinates' => json_encode([[125.0040, 11.2445], [125.0044, 11.2430]]),
            'stops' => ['city-hall', 'sagkahan', 'city-hall'],
            'stops_submitted' => '1',
        ])->assertRedirect();

        $variant = app(TransportationDataProvider::class)->variantById('var-j01-out-day');

        $this->assertSame(['city-hall', 'sagkahan'], $variant['stops']);
    }

    public function test_unknown_stop_landmark_is_rejected(): void
    {
        $this->signInAs();

        $this->from('/admin/routes/route-j01/editor')
            ->post('/admin/routes/route-j01/geometry', [
                'variant_id' => 'var-j01-out-day',
                'direction' => 'outbound',
                'geometry_id' => 'geom-j01-out',
                'coordinates' => json_encode([[125.0040, 11.2445], [125.0044, 11.2430]]),
                'stops' => ['not-a-real-landmark'],
                'stops_submitted' => '1',
            ])
            ->assertSessionHasErrors('stops.0');
    }

    public function test_reordering_stops_changes_which_direction_the_planner_allows(): void
    {
        $this->signInAs();

        $this->post('/admin/routes/route-j01/geometry', [
            'variant_id' => 'var-j01-out-day',
            'direction' => 'outbound',
            'geometry_id' => 'geom-j01-out',
            'coordinates' => json_encode([[125.0040, 11.2445], [125.0044, 11.2430]]),
            'stops' => ['robinsons-marasbaras', 'sagkahan', 'nula-nula', 'justice-romualdez', 'city-hall'],
            'stops_submitted' => '1',
        ])->assertRedirect();

        $response = $this->postJson('/api/journeys', [
            'origin_id' => 'city-hall',
            'destination_id' => 'robinsons-marasbaras',
            'at' => '2026-12-02 10:30',
        ])->assertOk();

        $routeCodes = collect($response->json('journeys'))
            ->flatMap(fn (array $journey) => $journey['legs'])
            ->pluck('route.code');

        // J01 now runs the other way, so it must not be offered city-hall → robinsons.
        $this->assertFalse($routeCodes->contains('J01'));
    }

    public function test_editor_renders_the_stop_ordering_controls(): void
    {
        $this->signInAs();

        $this->get('/admin/routes/route-j01/editor')
            ->assertOk()
            ->assertSee('Stop order')
            ->assertSee('id="stop-order-list"', false)
            ->assertSee('id="add-stop"', false)
            ->assertSee('name="stops_submitted"', false);
    }

    public function test_a_direction_can_be_duplicated_from_an_existing_path(): void
    {
        $this->signInAs();

        $this->post('/admin/routes/route-j03/variants/var-j03-draft/duplicate', [
            'direction' => 'return',
            'schedule_id' => 'sched-j03-draft',
            'status' => 'draft',
            'copy_stops' => '1',
            'notes' => 'Automated duplicate',
        ])->assertRedirect();

        $source = app(TransportationDataProvider::class)->variantById('var-j03-draft');
        $duplicates = collect(app(TransportationDataProvider::class)->variantsForRoute('route-j03'))
            ->filter(fn (array $variant) => ($variant['schedule_id'] ?? null) === 'sched-j03-draft'
                && ($variant['direction'] ?? null) === 'return');

        $this->assertCount(1, $duplicates);

        $duplicate = $duplicates->first();
        $this->assertSame($source['stops'], $duplicate['stops']);
        $this->assertNotSame($source['geometry_id'], $duplicate['geometry_id']);
        $this->assertNotNull(app(TransportationDataProvider::class)->geometryById($duplicate['geometry_id']));
        $this->assertSame('draft', $duplicate['status']);

        $sourceGeometry = app(TransportationDataProvider::class)->geometryById($source['geometry_id']);
        $copyGeometry = app(TransportationDataProvider::class)->geometryById($duplicate['geometry_id']);
        $this->assertSame($sourceGeometry['coordinates'], $copyGeometry['coordinates']);
    }

    public function test_duplicated_geometry_is_independent_from_the_original(): void
    {
        $this->signInAs();

        $this->post('/admin/routes/route-j03/variants/var-j03-draft/duplicate', [
            'direction' => 'return',
            'schedule_id' => 'sched-j03-draft',
            'copy_stops' => '1',
        ])->assertRedirect();

        $duplicate = collect(app(TransportationDataProvider::class)->variantsForRoute('route-j03'))
            ->first(fn (array $variant) => ($variant['schedule_id'] ?? null) === 'sched-j03-draft'
                && ($variant['direction'] ?? null) === 'return');

        $this->assertNotNull($duplicate);

        $originalBefore = app(TransportationDataProvider::class)->geometryById('geom-j03-draft')['coordinates'];

        $this->post('/admin/routes/route-j03/geometry', [
            'variant_id' => $duplicate['id'],
            'direction' => 'return',
            'geometry_id' => $duplicate['geometry_id'],
            'coordinates' => json_encode([[125.0058, 11.2258], [125.0050, 11.2300]]),
            'stops_submitted' => '1',
            'stops' => ['robinsons-marasbaras', 'sagkahan'],
        ])->assertRedirect();

        $this->assertSame(
            $originalBefore,
            app(TransportationDataProvider::class)->geometryById('geom-j03-draft')['coordinates']
        );
    }

    public function test_duplicating_without_copying_stops_leaves_the_stop_list_empty(): void
    {
        $this->signInAs();

        $this->post('/admin/routes/route-j03/variants/var-j03-draft/duplicate', [
            'direction' => 'return',
            'schedule_id' => 'sched-j03-draft',
            'copy_stops' => '0',
        ])->assertRedirect();

        $duplicate = collect(app(TransportationDataProvider::class)->variantsForRoute('route-j03'))
            ->first(fn (array $variant) => ($variant['schedule_id'] ?? null) === 'sched-j03-draft'
                && ($variant['direction'] ?? null) === 'return');

        $this->assertNotNull($duplicate);
        $this->assertSame([], $duplicate['stops']);
        $this->assertNotNull($duplicate['geometry_id']);
    }

    public function test_duplicate_into_an_existing_direction_is_rejected(): void
    {
        $this->signInAs();

        $this->from('/admin/routes/route-j03/editor')
            ->post('/admin/routes/route-j03/variants/var-j03-draft/duplicate', [
                'direction' => 'return',
                'schedule_id' => 'sched-j03-draft',
                'copy_stops' => '1',
            ])
            ->assertRedirect();

        $countBefore = count(app(TransportationDataProvider::class)->variantsForRoute('route-j03'));

        $this->from('/admin/routes/route-j03/editor')
            ->post('/admin/routes/route-j03/variants/var-j03-draft/duplicate', [
                'direction' => 'return',
                'schedule_id' => 'sched-j03-draft',
                'copy_stops' => '1',
            ])
            ->assertSessionHasErrors('direction');

        $this->assertCount($countBefore, app(TransportationDataProvider::class)->variantsForRoute('route-j03'));
        $this->assertCount(1, collect(app(TransportationDataProvider::class)->variantsForRoute('route-j03'))
            ->filter(fn (array $variant) => ($variant['schedule_id'] ?? null) === 'sched-j03-draft'
                && ($variant['direction'] ?? null) === 'return'));
    }

    public function test_a_variant_from_another_route_cannot_be_duplicated(): void
    {
        $this->signInAs();

        $this->post('/admin/routes/route-j01/variants/var-j02-out/duplicate', [
            'direction' => 'return',
            'schedule_id' => 'sched-j01-day',
        ])->assertNotFound();
    }

    public function test_editor_role_cannot_duplicate_as_published(): void
    {
        $this->signInAs('editor@tomeco.local', 'Editor#2026');

        $this->from('/admin/routes/route-j03/editor')
            ->post('/admin/routes/route-j03/variants/var-j03-draft/duplicate', [
                'direction' => 'return',
                'schedule_id' => 'sched-j03-draft',
                'status' => 'published',
                'copy_stops' => '1',
            ])
            ->assertSessionHasErrors('status');
    }

    public function test_editor_shows_the_duplicate_panel_for_a_direction(): void
    {
        $this->signInAs();

        $this->get('/admin/routes/route-j03/editor?variant=var-j03-draft&duplicate=var-j03-draft')
            ->assertOk()
            ->assertSee('Duplicate a direction')
            ->assertSee('Create duplicate direction')
            ->assertSee('Copied from var-j03-draft');
    }

}

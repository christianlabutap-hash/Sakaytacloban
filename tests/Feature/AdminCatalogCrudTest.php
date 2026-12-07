<?php

namespace Tests\Feature;

use App\Services\TransportationDataProvider;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

/**
 * Create/update/delete behaviour for stops, loading points, schedules,
 * restrictions, reroutes, GeoJSON import and the searchable history log.
 *
 * Assertions focus on what is persisted, which invalid inputs are rejected,
 * and that catalogue writes require a signed-in administrator.
 */
class AdminCatalogCrudTest extends TestCase
{
    protected function signIn(string $email = 'admin@tomeco.local', string $password = 'SakayTacloban#2026'): void
    {
        $this->post('/admin/login', [
            'email' => $email,
            'password' => $password,
        ])->assertRedirect('/admin');
    }

    protected function data(): TransportationDataProvider
    {
        return app(TransportationDataProvider::class);
    }

    public function test_catalogue_writes_require_a_signed_in_administrator(): void
    {
        $this->post('/admin/stops', [])->assertRedirect('/admin/login');
        $this->post('/admin/loading-points', [])->assertRedirect('/admin/login');
        $this->post('/admin/schedules', [])->assertRedirect('/admin/login');
        $this->post('/admin/restrictions', [])->assertRedirect('/admin/login');
        $this->post('/admin/reroutes', [])->assertRedirect('/admin/login');
    }

    public function test_a_boarding_point_can_be_added_and_removed(): void
    {
        $this->signIn();

        $this->post('/admin/stops', [
            'type' => 'boarding',
            'route_id' => 'route-j01',
            'direction' => 'outbound',
            'landmark_id' => 'city-hall',
            'name' => 'TEST – City Hall loading bay',
            'description' => 'Automated test point.',
        ])->assertRedirect(route('admin.stops.index'))->assertSessionHas('status');

        $created = collect($this->data()->boardingPoints())
            ->firstWhere('name', 'TEST – City Hall loading bay');

        $this->assertNotNull($created);
        $this->assertSame('city-hall', $created['landmark_id']);
        $this->assertSame('route-j01', $created['route_id']);
        $this->assertSame('outbound', $created['direction']);

        $this->delete('/admin/stops/boarding/'.$created['id'])
            ->assertRedirect(route('admin.stops.index'));

        $this->assertNull(collect($this->data()->boardingPoints())->firstWhere('id', $created['id']));

        $actions = array_column($this->data()->logEntries(), 'action');
        $this->assertContains('stop.created', $actions);
        $this->assertContains('stop.deleted', $actions);
    }

    public function test_a_stop_needs_a_known_landmark_and_a_valid_type(): void
    {
        $this->signIn();

        $this->from('/admin/stops')->post('/admin/stops', [
            'type' => 'boarding',
            'route_id' => 'route-j01',
            'direction' => 'outbound',
            'landmark_id' => 'not-a-landmark',
            'name' => 'Invalid point',
        ])->assertSessionHasErrors('landmark_id');

        $this->from('/admin/stops')->post('/admin/stops', [
            'type' => 'teleporter',
            'landmark_id' => 'city-hall',
            'name' => 'Invalid type',
        ])->assertSessionHasErrors('type');

        $this->assertCount(8, $this->data()->boardingPoints());
    }

    public function test_a_transfer_point_records_the_routes_that_serve_it(): void
    {
        $this->signIn();

        $this->post('/admin/stops', [
            'type' => 'transfer',
            'landmark_id' => 'city-hall',
            'name' => 'TEST – City Hall transfer',
            'served_by_route_ids' => ['route-j01', 'route-j02'],
        ])->assertRedirect(route('admin.stops.index'));

        $created = collect($this->data()->transferPoints())
            ->firstWhere('name', 'TEST – City Hall transfer');

        $this->assertNotNull($created);
        $this->assertSame(['route-j01', 'route-j02'], $created['served_by_route_ids']);

        $this->delete('/admin/stops/transfer/'.$created['id'])->assertRedirect(route('admin.stops.index'));
        $this->assertNull(collect($this->data()->transferPoints())->firstWhere('id', $created['id']));
    }

    public function test_the_loading_point_page_lists_pinned_points_and_busy_barangays(): void
    {
        $this->signIn();

        $this->get('/admin/loading-points')
            ->assertOk()
            ->assertSee('Pin a loading or unloading point')
            ->assertSee('Where loading is busiest')
            ->assertSee('SAMPLE loading bay – City Hall frontage')
            ->assertSee('city-hall');
    }

    public function test_a_loading_point_can_be_pinned_and_removed(): void
    {
        $this->signIn();

        $this->post('/admin/loading-points', [
            'name' => 'TEST – Curbside loading bay',
            'kind' => 'both',
            'landmark_id' => 'city-hall',
            'lat' => 11.24412,
            'lng' => 125.00441,
            'description' => 'Automated test point.',
        ])->assertRedirect(route('admin.loading-points.index'))->assertSessionHas('status');

        $created = collect($this->data()->loadingPoints())
            ->firstWhere('name', 'TEST – Curbside loading bay');

        $this->assertNotNull($created);
        $this->assertSame('both', $created['kind']);
        $this->assertSame('city-hall', $created['landmark_id']);
        $this->assertSame('Downtown', $created['barangay']);
        $this->assertSame('admin@tomeco.local', $created['verified_by']);
        $this->assertSame(11.24412, $created['lat']);

        $this->delete('/admin/loading-points/'.$created['id'])
            ->assertRedirect(route('admin.loading-points.index'));

        $this->assertNull(collect($this->data()->loadingPoints())->firstWhere('id', $created['id']));

        $actions = array_column($this->data()->logEntries(), 'action');
        $this->assertContains('loading_point.created', $actions);
        $this->assertContains('loading_point.deleted', $actions);
    }

    public function test_a_loading_point_needs_a_known_landmark_and_a_valid_type(): void
    {
        $this->signIn();

        $before = count($this->data()->loadingPoints());

        $this->from('/admin/loading-points')->post('/admin/loading-points', [
            'name' => 'TEST – Unknown landmark',
            'kind' => 'loading',
            'landmark_id' => 'not-a-landmark',
            'lat' => 11.24412,
            'lng' => 125.00441,
        ])->assertSessionHasErrors('landmark_id');

        $this->from('/admin/loading-points')->post('/admin/loading-points', [
            'name' => 'TEST – Unknown type',
            'kind' => 'teleporter',
            'landmark_id' => 'city-hall',
            'lat' => 11.24412,
            'lng' => 125.00441,
        ])->assertSessionHasErrors('kind');

        $this->from('/admin/loading-points')->post('/admin/loading-points', [
            'name' => 'TEST – Off the map',
            'kind' => 'both',
            'landmark_id' => 'city-hall',
            'lat' => 12.5,
            'lng' => 125.00441,
        ])->assertSessionHasErrors('lat');

        $this->assertCount($before, $this->data()->loadingPoints());
    }

    public function test_a_schedule_can_be_created_edited_and_deleted(): void
    {
        $this->signIn();

        $this->post('/admin/schedules', [
            'route_id' => 'route-m02',
            'name' => 'TEST – Late night',
            'days' => ['mon', 'tue'],
            'start_time' => '23:00',
            'end_time' => '23:30',
            'status' => 'draft',
        ])->assertRedirect(route('admin.schedules.index'))->assertSessionHas('status');

        $created = collect($this->data()->schedules())->firstWhere('name', 'TEST – Late night');
        $this->assertNotNull($created);
        $this->assertSame(['mon', 'tue'], $created['days']);

        $this->put('/admin/schedules/'.$created['id'], [
            'route_id' => 'route-m02',
            'name' => 'TEST – Late night (revised)',
            'days' => ['mon', 'tue', 'wed'],
            'start_time' => '23:00',
            'end_time' => '23:30',
            'status' => 'for_review',
        ])->assertRedirect(route('admin.schedules.index'));

        $updated = collect($this->data()->schedules())->firstWhere('id', $created['id']);
        $this->assertSame('TEST – Late night (revised)', $updated['name']);
        $this->assertSame(['mon', 'tue', 'wed'], $updated['days']);
        $this->assertSame('for_review', $updated['status']);

        $this->delete('/admin/schedules/'.$created['id'])->assertRedirect(route('admin.schedules.index'));
        $this->assertNull(collect($this->data()->schedules())->firstWhere('id', $created['id']));
    }

    public function test_overlapping_schedule_windows_for_one_route_are_rejected(): void
    {
        $this->signIn();

        $this->from('/admin/schedules')->post('/admin/schedules', [
            'route_id' => 'route-j01',
            'name' => 'TEST – Overlap',
            'days' => ['mon'],
            'start_time' => '10:00',
            'end_time' => '11:00',
            'status' => 'draft',
        ])->assertSessionHasErrors('start_time');

        $this->assertNull(collect($this->data()->schedules())->firstWhere('name', 'TEST – Overlap'));

        // The same window is allowed on a different route.
        $this->post('/admin/schedules', [
            'route_id' => 'route-m02',
            'name' => 'TEST – Same window, other route',
            'days' => ['mon'],
            'start_time' => '10:00',
            'end_time' => '11:00',
            'status' => 'draft',
        ])->assertRedirect(route('admin.schedules.index'));
    }

    public function test_a_restriction_can_be_created_updated_and_deleted(): void
    {
        $this->signIn();

        $payload = [
            'name' => 'TEST – Bridge closure',
            'road' => 'Test Bridge Road',
            'description' => 'Automated test restriction.',
            'prohibited_variant_ids' => ['var-j01-out-day'],
            'days' => ['wed'],
            'start_time' => '09:00',
            'end_time' => '10:00',
            'status' => 'verified',
        ];

        $this->post('/admin/restrictions', $payload)
            ->assertRedirect(route('admin.restrictions.index'))
            ->assertSessionHas('status');

        $created = collect($this->data()->restrictions())->firstWhere('name', 'TEST – Bridge closure');
        $this->assertNotNull($created);
        $this->assertSame('admin@tomeco.local', $created['verified_by']);

        $this->put('/admin/restrictions/'.$created['id'], array_merge($payload, [
            'end_time' => '11:00',
            'status' => 'draft',
        ]))->assertRedirect(route('admin.restrictions.index'));

        $updated = collect($this->data()->restrictions())->firstWhere('id', $created['id']);
        $this->assertSame('11:00', $updated['end_time']);
        $this->assertSame('draft', $updated['status']);

        $this->delete('/admin/restrictions/'.$created['id'])
            ->assertRedirect(route('admin.restrictions.index'));
        $this->assertNull(collect($this->data()->restrictions())->firstWhere('id', $created['id']));
    }

    public function test_a_restriction_must_prohibit_at_least_one_known_variant(): void
    {
        $this->signIn();

        $this->from('/admin/restrictions')->post('/admin/restrictions', [
            'name' => 'TEST – Empty restriction',
            'road' => 'Test Road',
            'prohibited_variant_ids' => [],
            'days' => ['wed'],
            'start_time' => '09:00',
            'end_time' => '10:00',
            'status' => 'draft',
        ])->assertSessionHasErrors('prohibited_variant_ids');

        $this->from('/admin/restrictions')->post('/admin/restrictions', [
            'name' => 'TEST – Unknown variant',
            'road' => 'Test Road',
            'prohibited_variant_ids' => ['var-does-not-exist'],
            'days' => ['wed'],
            'start_time' => '09:00',
            'end_time' => '10:00',
            'status' => 'draft',
        ])->assertSessionHasErrors('prohibited_variant_ids.0');
    }

    public function test_a_reroute_can_be_created_updated_and_deleted(): void
    {
        $this->signIn();

        $payload = [
            'reason' => 'TEST – Road works',
            'route_ids' => ['route-j02'],
            'direction' => 'outbound',
            'start_at' => '2027-01-10 06:00',
            'end_at' => '2027-01-12 20:00',
            'geometry_id' => 'geom-j02-out',
            'stops' => ['city-hall', 'plaza-rizal'],
            'authorization_ref' => 'TEST-AUTH-001',
            'authority' => 'local_traffic_management',
            'status' => 'draft',
        ];

        $this->post('/admin/reroutes', $payload)
            ->assertRedirect(route('admin.reroutes.index'))
            ->assertSessionHas('status');

        $created = collect($this->data()->reroutes())->firstWhere('reason', 'TEST – Road works');
        $this->assertNotNull($created);
        $this->assertSame(['city-hall', 'plaza-rizal'], $created['stops']);

        $this->put('/admin/reroutes/'.$created['id'], array_merge($payload, [
            'direction' => 'return',
            'status' => 'approved',
        ]))->assertRedirect(route('admin.reroutes.index'));

        $updated = collect($this->data()->reroutes())->firstWhere('id', $created['id']);
        $this->assertSame('return', $updated['direction']);
        $this->assertSame('approved', $updated['status']);

        $this->delete('/admin/reroutes/'.$created['id'])
            ->assertRedirect(route('admin.reroutes.index'));
        $this->assertNull(collect($this->data()->reroutes())->firstWhere('id', $created['id']));
    }

    public function test_a_reroute_rejects_an_unknown_geometry_or_stop(): void
    {
        $this->signIn();

        $base = [
            'reason' => 'TEST – Invalid reroute',
            'route_ids' => ['route-j02'],
            'direction' => 'outbound',
            'start_at' => '2027-01-10 06:00',
            'end_at' => '2027-01-12 20:00',
            'geometry_id' => 'geom-does-not-exist',
            'authority' => 'ltfrb',
            'status' => 'draft',
        ];

        $this->from('/admin/reroutes')->post('/admin/reroutes', $base)
            ->assertSessionHasErrors('geometry_id');

        $this->from('/admin/reroutes')->post('/admin/reroutes', array_merge($base, [
            'geometry_id' => 'geom-j02-out',
            'stops' => ['not-a-landmark'],
        ]))->assertSessionHasErrors('stops.0');

        $this->assertNull(collect($this->data()->reroutes())->firstWhere('reason', 'TEST – Invalid reroute'));
    }

    public function test_an_exported_linestring_can_be_imported_back_onto_a_direction(): void
    {
        $this->signIn();

        $originalCount = count($this->data()->geometryById('geom-j01-ret')['coordinates']);

        $lineString = [
            'type' => 'LineString',
            'coordinates' => [
                [125.0040, 11.2400],
                [125.0050, 11.2420],
                [125.0060, 11.2440],
            ],
        ];

        $file = UploadedFile::fake()->createWithContent('path.json', json_encode($lineString));

        $this->post('/admin/routes/route-j01/import', [
            'direction' => 'return',
            'variant_id' => 'var-j01-ret-day',
            'file' => $file,
        ])->assertRedirect();

        $variant = $this->data()->variantById('var-j01-ret-day');
        $this->assertNotSame('geom-j01-ret', $variant['geometry_id']);

        $geometry = $this->data()->geometryById($variant['geometry_id']);
        $this->assertNotNull($geometry);
        $this->assertSame('return', $geometry['direction']);
        $this->assertCount(3, $geometry['coordinates']);

        // The original return geometry is untouched.
        $this->assertCount($originalCount, $this->data()->geometryById('geom-j01-ret')['coordinates']);
    }

    public function test_a_file_without_a_linestring_is_rejected(): void
    {
        $this->signIn();

        $file = UploadedFile::fake()->createWithContent('empty.json', json_encode(['type' => 'FeatureCollection', 'features' => []]));

        $this->from('/admin/routes/route-j01/editor')
            ->post('/admin/routes/route-j01/import', [
                'direction' => 'return',
                'file' => $file,
            ])
            ->assertSessionHasErrors('file');

        $this->assertSame('geom-j01-ret', $this->data()->variantById('var-j01-ret-day')['geometry_id']);
    }

    public function test_history_can_be_searched_by_action_or_actor(): void
    {
        $this->signIn();

        $this->post('/admin/stops', [
            'type' => 'dropoff',
            'route_id' => 'route-j01',
            'direction' => 'outbound',
            'landmark_id' => 'plaza-rizal',
            'name' => 'TEST – Searchable drop-off',
        ])->assertRedirect(route('admin.stops.index'));

        $this->get('/admin/history?q=Searchable')
            ->assertOk()
            ->assertSee('TEST – Searchable drop-off');

        $this->get('/admin/history?q=no-such-entry')
            ->assertOk()
            ->assertDontSee('TEST – Searchable drop-off');
    }
}

<?php

namespace Tests\Feature;

use App\Services\TransportationDataProvider;
use Tests\TestCase;

/**
 * Referential-integrity rules across the catalogue.
 *
 * Verifies that records still in use cannot be deleted (landmarks, fares),
 * duplicate landmark names and out-of-area coordinates are rejected, and a
 * route's fare reference must match its vehicle type.
 */
class AdminCatalogReferenceTest extends TestCase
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

    protected function farePayload(array $overrides = []): array
    {
        return array_merge([
            'vehicle_type' => 'jeepney',
            'label' => 'TEST fare reference',
            'base_fare' => '14.00',
            'base_km' => '4',
            'per_km' => '1.90',
            'increment_km' => '1',
            'round_to' => '0.25',
            'source' => 'Test source',
            'approval_reference' => 'TEST-2026-01',
            'effective_date' => '2026-12-01',
            'categories' => [
                'student' => ['multiplier' => '0.80', 'discount_verified' => '1'],
                'senior' => ['multiplier' => '0.80'],
                'pwd' => ['multiplier' => '0.80'],
            ],
        ], $overrides);
    }

    public function test_catalogue_writes_require_a_signed_in_administrator(): void
    {
        $this->post('/admin/landmarks', [])->assertRedirect('/admin/login');
        $this->post('/admin/fares', [])->assertRedirect('/admin/login');
    }

    public function test_admin_can_open_the_landmark_and_fare_screens(): void
    {
        $this->signIn();

        $this->get('/admin/landmarks')->assertOk()->assertSee('Landmark records');
        $this->get('/admin/fares')->assertOk()->assertSee('Stored fare references');
    }

    public function test_a_landmark_can_be_added_edited_and_removed(): void
    {
        $this->signIn();

        $this->post('/admin/landmarks', [
            'name' => 'TEST – Abucay waiting shed',
            'barangay' => 'Abucay',
            'lat' => '11.2411',
            'lng' => '124.9961',
            'aliases' => "Test Shed, Abucay Shed\ntest shed",
        ])->assertRedirect(route('admin.landmarks.index'))->assertSessionHas('status');

        $created = collect($this->data()->landmarks())->firstWhere('name', 'TEST – Abucay waiting shed');
        $this->assertNotNull($created);
        $this->assertSame('test-abucay-waiting-shed', $created['id']);
        $this->assertSame(['test shed', 'abucay shed'], $created['aliases']);
        $this->assertSame(11.2411, $created['lat']);

        $this->put('/admin/landmarks/'.$created['id'], [
            'name' => 'TEST – Abucay waiting shed',
            'barangay' => 'Abucay',
            'lat' => '11.2412',
            'lng' => '124.9962',
            'aliases' => 'abucay shed',
        ])->assertRedirect(route('admin.landmarks.index'));

        $updated = $this->data()->landmarkById($created['id']);
        $this->assertSame(11.2412, $updated['lat']);
        $this->assertSame(['abucay shed'], $updated['aliases']);

        $this->delete('/admin/landmarks/'.$created['id'])
            ->assertRedirect(route('admin.landmarks.index'));

        $this->assertNull($this->data()->landmarkById($created['id']));

        $actions = array_column($this->data()->logEntries(), 'action');
        $this->assertContains('landmark.created', $actions);
        $this->assertContains('landmark.updated', $actions);
        $this->assertContains('landmark.deleted', $actions);
    }

    public function test_landmark_validation_rejects_duplicate_names_and_out_of_area_coordinates(): void
    {
        $this->signIn();

        $this->from('/admin/landmarks')->post('/admin/landmarks', [
            'name' => 'Plaza Rizal',
            'lat' => '11.2437',
            'lng' => '125.0030',
        ])->assertSessionHasErrors('name');

        $this->from('/admin/landmarks')->post('/admin/landmarks', [
            'name' => 'TEST – Outside the city',
            'lat' => '14.5995',
            'lng' => '120.9842',
        ])->assertSessionHasErrors(['lat', 'lng']);
    }

    public function test_a_landmark_still_referenced_by_routes_and_points_cannot_be_deleted(): void
    {
        $this->signIn();

        $this->from('/admin/landmarks')
            ->delete('/admin/landmarks/city-hall')
            ->assertRedirect('/admin/landmarks')
            ->assertSessionHasErrors('landmark');

        $this->assertNotNull($this->data()->landmarkById('city-hall'));
    }

    public function test_a_fare_reference_can_be_added_edited_and_removed(): void
    {
        $this->signIn();

        $this->post('/admin/fares', $this->farePayload([
            'verified' => '1',
        ]))->assertRedirect(route('admin.fares.index'))->assertSessionHas('status');

        $created = collect($this->data()->all('fares'))->firstWhere('label', 'TEST fare reference');
        $this->assertNotNull($created);
        $this->assertTrue($created['verified']);
        $this->assertSame('admin@tomeco.local', $created['verified_by']);
        $this->assertEquals(14.0, $created['base_fare']);
        $this->assertEquals(0.25, $created['round_to']);
        $this->assertTrue($created['categories']['student']['discount_verified']);
        $this->assertFalse($created['categories']['senior']['discount_verified']);

        $this->put('/admin/fares/'.$created['id'], $this->farePayload([
            'label' => 'TEST fare reference (revised)',
            'base_fare' => '15.00',
            'verified' => '1',
        ]))->assertRedirect(route('admin.fares.index'));

        $updated = $this->data()->fareByRef($created['id']);
        $this->assertEquals(15.0, $updated['base_fare']);
        $this->assertSame('TEST fare reference (revised)', $updated['label']);

        $this->delete('/admin/fares/'.$created['id'])
            ->assertRedirect(route('admin.fares.index'));

        $this->assertNull($this->data()->fareByRef($created['id']));

        $actions = array_column($this->data()->logEntries(), 'action');
        $this->assertContains('fare.created', $actions);
        $this->assertContains('fare.updated', $actions);
        $this->assertContains('fare.deleted', $actions);
    }

    public function test_only_administrators_and_publishers_can_verify_a_fare_reference(): void
    {
        $this->signIn('editor@tomeco.local', 'Editor#2026');

        $this->from('/admin/fares')
            ->post('/admin/fares', $this->farePayload([
                'label' => 'TEST editor fare',
                'verified' => '1',
            ]))
            ->assertSessionHasErrors('verified');

        $this->post('/admin/fares', $this->farePayload([
            'label' => 'TEST editor fare',
        ]))->assertRedirect(route('admin.fares.index'));

        $fare = collect($this->data()->all('fares'))->firstWhere('label', 'TEST editor fare');
        $this->assertNotNull($fare);
        $this->assertFalse($fare['verified']);

        $this->put('/admin/fares/'.$fare['id'], $this->farePayload([
            'label' => 'TEST editor fare',
        ]))->assertRedirect(route('admin.fares.index'));

        $this->assertFalse($this->data()->fareByRef($fare['id'])['verified']);

        $this->post('/admin/logout');
        $this->signIn('publisher@tomeco.local', 'Publisher#2026');

        $this->put('/admin/fares/'.$fare['id'], $this->farePayload([
            'label' => 'TEST editor fare',
            'verified' => '1',
        ]))->assertRedirect(route('admin.fares.index'));

        $verified = $this->data()->fareByRef($fare['id']);
        $this->assertTrue($verified['verified']);
        $this->assertSame('publisher@tomeco.local', $verified['verified_by']);
    }

    public function test_a_route_cannot_use_a_fare_reference_for_another_vehicle_type(): void
    {
        $this->signIn();

        $this->from('/admin/routes/create')->post('/admin/routes', [
            'code' => 'T98',
            'name' => 'TEST mismatched fare route',
            'vehicle_type' => 'multicab',
            'origin_landmark_id' => 'city-hall',
            'destination_landmark_id' => 'sagkahan',
            'fare_reference' => 'fare-jeep-sample',
            'status' => 'draft',
        ])->assertSessionHasErrors('fare_reference');

        $this->assertNull($this->data()->routeByCode('T98'));
    }

    public function test_a_fare_reference_attached_to_a_route_cannot_be_deleted(): void
    {
        $this->signIn();

        $this->from('/admin/fares')
            ->delete('/admin/fares/fare-jeep-sample')
            ->assertRedirect('/admin/fares')
            ->assertSessionHasErrors('fare');

        $this->assertNotNull($this->data()->fareByRef('fare-jeep-sample'));
    }
}

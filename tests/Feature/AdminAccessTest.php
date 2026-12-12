<?php

namespace Tests\Feature;

use App\Services\TransportationDataProvider;
use Tests\TestCase;

/**
 * Sign-in, session and role enforcement for the TOMECO dashboard.
 *
 * Covers guest redirects, wrong credentials, successful login, editor vs
 * publisher publishing rights, sign-out and the fact that data/*.json is not
 * reachable over HTTP.
 */
class AdminAccessTest extends TestCase
{
    public function test_commuters_cannot_open_the_dashboard(): void
    {
        $this->get('/admin')->assertRedirect('/admin/login');
        $this->get('/admin/routes')->assertRedirect('/admin/login');
        $this->get('/admin/data')->assertRedirect('/admin/login');
    }

    public function test_wrong_credentials_are_rejected(): void
    {
        $this->from('/admin/login')
            ->post('/admin/login', [
                'email' => 'admin@tomeco.local',
                'password' => 'not-the-password',
            ])
            ->assertRedirect('/admin/login')
            ->assertSessionHasErrors('email');

        $this->get('/admin')->assertRedirect('/admin/login');
    }

    public function test_authorized_personnel_can_sign_in_and_open_pages(): void
    {
        $this->post('/admin/login', [
            'email' => 'admin@tomeco.local',
            'password' => 'SakayTacloban#2026',
        ])->assertRedirect('/admin');

        $this->get('/admin')->assertOk()->assertSee('Dashboard overview');
        $this->get('/admin/routes')->assertOk();
        $this->get('/admin/landmarks')->assertOk();
        $this->get('/admin/schedules')->assertOk();
        $this->get('/admin/restrictions')->assertOk();
        $this->get('/admin/reroutes')->assertOk();
        $this->get('/admin/history')->assertOk();
        $this->get('/admin/data')->assertOk();
        $this->get('/admin/routes/route-j01/editor')->assertOk();

        // Points management was replaced by Landmarks, so neither the page nor
        // its sidebar entry may survive.
        $this->get('/admin/stops')->assertNotFound();
        $this->get('/admin')->assertDontSee('>Points</a>', false);
    }

    public function test_editor_role_cannot_publish_a_route(): void
    {
        $this->post('/admin/login', [
            'email' => 'editor@tomeco.local',
            'password' => 'Editor#2026',
        ])->assertRedirect('/admin');

        $this->from('/admin/routes/route-j03/edit')
            ->post('/admin/routes/route-j03/status', [
                'status' => 'published',
            ])
            ->assertSessionHasErrors('authorization');

        $route = app(TransportationDataProvider::class)->routeById('route-j03');
        $this->assertNotContains($route['status'], ['published', 'verified']);
    }

    public function test_publisher_role_can_publish_a_route(): void
    {
        $this->post('/admin/login', [
            'email' => 'publisher@tomeco.local',
            'password' => 'Publisher#2026',
        ])->assertRedirect('/admin');

        $this->post('/admin/routes/route-j03/status', [
            'status' => 'published',
            'approval_reference' => 'TEST-REF',
            'approval_authority' => 'tomeco_local',
        ])->assertRedirect('/admin/routes/route-j03/edit');

        $route = app(TransportationDataProvider::class)->routeById('route-j03');
        $this->assertSame('published', $route['status']);
        $this->assertSame('publisher@tomeco.local', $route['verified_by']);
    }

    public function test_signing_out_clears_the_administrative_session(): void
    {
        $this->post('/admin/login', [
            'email' => 'admin@tomeco.local',
            'password' => 'SakayTacloban#2026',
        ]);

        $this->post('/admin/logout')->assertRedirect('/admin/login');
        $this->get('/admin')->assertRedirect('/admin/login');
    }

    public function test_administrative_data_files_are_not_public(): void
    {
        $this->get('/data/routes.json')->assertNotFound();
        $this->get('/data/activity_log.json')->assertNotFound();
    }
}

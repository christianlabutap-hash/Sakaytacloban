<?php

namespace Tests\Feature;

use App\Services\TransportationDataProvider;
use Tests\TestCase;

/**
 * Public route directory (/routes and /routes/{code}).
 *
 * Covers published-only visibility, draft hiding, search and vehicle filters,
 * empty state, card links, detail content, the map payload, 404s for unknown
 * or unpublished codes, draft variants, and the no-write guarantee.
 */
class PublicRouteDirectoryTest extends TestCase
{
    public function test_route_directory_lists_published_routes_without_login(): void
    {
        $this->get('/routes')
            ->assertOk()
            ->assertSee('Route directory')
            ->assertSee('J01')
            ->assertSee('Downtown – Marasbaras')
            ->assertSee('M01')
            ->assertSee('SAMPLE DATA');
    }

    public function test_route_directory_hides_draft_routes(): void
    {
        $this->get('/routes')
            ->assertOk()
            ->assertDontSee('J03')
            ->assertDontSee('Caibaan – Downtown');
    }

    public function test_route_directory_filters_by_vehicle_type(): void
    {
        $this->get('/routes?vehicle=jeepney')
            ->assertOk()
            ->assertSee('Downtown – Marasbaras')
            ->assertDontSee('City Hall – V&G');

        $this->get('/routes?vehicle=multicab')
            ->assertOk()
            ->assertSee('City Hall – V&G')
            ->assertDontSee('Downtown – Marasbaras');
    }

    public function test_route_directory_searches_route_names_and_stops(): void
    {
        $this->get('/routes?q=airport')
            ->assertOk()
            ->assertSee('Downtown – Airport')
            ->assertDontSee('Downtown – Marasbaras');

        $this->get('/routes?q=Real Street')
            ->assertOk()
            ->assertSee('Downtown – Marasbaras')
            ->assertDontSee('Downtown – Airport');
    }

    public function test_route_directory_shows_an_empty_state_for_no_match(): void
    {
        $this->get('/routes?q=no-such-place')
            ->assertOk()
            ->assertSee('No published route matches that search')
            ->assertDontSee('Downtown – Marasbaras');
    }

    public function test_route_directory_cards_link_to_working_detail_pages(): void
    {
        $provider = app(TransportationDataProvider::class);
        $publishedCodes = [];

        foreach ($provider->routes() as $route) {
            if (in_array($route['status'] ?? '', ['published', 'verified'], true)) {
                $publishedCodes[] = strtoupper($route['code']);
            }
        }

        sort($publishedCodes);

        $content = $this->get('/routes')->assertOk()->getContent();
        preg_match_all('#href="[^"]*/routes/([A-Za-z0-9_-]+)"#', $content, $matches);

        $linkedCodes = array_values(array_unique($matches[1]));
        sort($linkedCodes);

        $this->assertSame(
            $publishedCodes,
            $linkedCodes,
            'Every published route card should link to exactly one detail page.'
        );

        foreach ($linkedCodes as $code) {
            $this->get('/routes/'.$code)
                ->assertOk()
                ->assertSee($code);
        }
    }

    public function test_route_detail_shows_stops_schedules_and_fare_reference(): void
    {
        $this->get('/routes/J01')
            ->assertOk()
            ->assertSee('Tacloban City Hall')
            ->assertSee('Robinsons Place Marasbaras')
            ->assertSee('Monday to Friday')
            ->assertSee('5:00 AM – 8:59 AM')
            ->assertSee('Fare reference')
            ->assertSee('Base fare')
            ->assertSee('This is the stored reference, not a fare quote.');
    }

    public function test_route_detail_is_case_insensitive_on_the_code(): void
    {
        $this->get('/routes/j02')->assertOk()->assertSee('Abucay – Sagkahan');
    }

    public function test_route_detail_renders_the_direction_map_configuration(): void
    {
        $response = $this->get('/routes/J01')->assertOk();

        $response->assertSee('route-map-config', false);
        $response->assertSee('route-directory-map.js', false);
        $response->assertSee('var-j01-out-am', false);
    }

    public function test_route_detail_rejects_unknown_and_unpublished_routes(): void
    {
        $this->get('/routes/NO-SUCH-CODE')->assertNotFound();
        $this->get('/routes/J03')->assertNotFound();
    }

    public function test_route_detail_hides_draft_variants(): void
    {
        $provider = app(TransportationDataProvider::class);
        $variants = $provider->variants();

        $variants[] = [
            'id' => 'var-j01-draft-test',
            'route_id' => 'route-j01',
            'direction' => 'outbound',
            'schedule_id' => 'sched-j01-day',
            'geometry_id' => 'geom-j01-out',
            'stops' => ['caibaan', 'city-hall'],
            'status' => 'draft',
            'notes' => 'DRAFT-ONLY-NOTE',
        ];

        $provider->replace('route_variants', $variants, 'test', '', '');

        $this->get('/routes/J01')
            ->assertOk()
            ->assertDontSee('DRAFT-ONLY-NOTE')
            ->assertDontSee('var-j01-draft-test');
    }

    public function test_route_directory_does_not_write_transportation_data(): void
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

        $this->get('/routes')->assertOk();
        $this->get('/routes/J01')->assertOk();

        $this->assertSame($before, $hashAll());
        $this->assertSame([], glob($this->testDataPath.'/backups/*.json') ?: []);
    }
}

<?php

namespace Tests;

use Database\Seeders\AdminUserSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\File;

/**
 * Base test case for the whole suite.
 *
 * Each test boots Laravel, migrates a fresh in-memory database, seeds the
 * TOMECO accounts, copies data/*.json into a disposable
 * storage/framework/testing-data directory, and points sakay.data_path at the
 * copy with the time override enabled. tearDown() deletes the copy, so tests
 * never modify the real transportation records or activity log.
 */
abstract class TestCase extends BaseTestCase
{
    use RefreshDatabase;

    protected string $testDataPath;

    protected function setUp(): void
    {
        parent::setUp();

        // Administrative accounts come from the database; tests reuse the same
        // three seeded roles as a fresh installation.
        $this->seed(AdminUserSeeder::class);

        // Every test runs against a disposable copy of data/ so real
        // transportation records and the activity log are never modified.
        $this->testDataPath = storage_path('framework/testing-data');

        File::deleteDirectory($this->testDataPath);
        File::ensureDirectoryExists($this->testDataPath.'/backups');

        foreach (glob(base_path('data/*.json')) ?: [] as $file) {
            File::copy($file, $this->testDataPath.'/'.basename($file));
        }

        config([
            'sakay.data_path' => $this->testDataPath,
            'sakay.allow_time_override' => true,
        ]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->testDataPath);

        parent::tearDown();
    }
}

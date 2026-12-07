<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;

/**
 * Creates the prototype TOMECO accounts in the database.
 *
 * Passwords are hashed by the User model's "hashed" cast. Existing accounts are
 * left untouched, so re-running the seeder never resets a changed password.
 * Change these passwords before any real deployment.
 */
class AdminUserSeeder extends Seeder
{
    /**
     * Insert one account per role when the email is not already present.
     */
    public function run(): void
    {
        $accounts = [
            [
                'name' => 'System Administrator',
                'email' => 'admin@tomeco.local',
                'password' => 'SakayTacloban#2026',
                'role' => User::ROLE_ADMINISTRATOR,
            ],
            [
                'name' => 'TOMECO Route Editor',
                'email' => 'editor@tomeco.local',
                'password' => 'Editor#2026',
                'role' => User::ROLE_EDITOR,
            ],
            [
                'name' => 'TOMECO Publisher',
                'email' => 'publisher@tomeco.local',
                'password' => 'Publisher#2026',
                'role' => User::ROLE_PUBLISHER,
            ],
        ];

        foreach ($accounts as $account) {
            // firstOrCreate keeps a password that personnel have already changed.
            User::query()->firstOrCreate(
                ['email' => $account['email']],
                $account
            );
        }
    }
}

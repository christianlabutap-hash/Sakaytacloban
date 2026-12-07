<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Adds the TOMECO role to Laravel's users table.
 *
 * Every administrative account is a normal database user; the role decides
 * whether it may publish routes/fares or only prepare them for review.
 */
return new class extends Migration
{
    /**
     * Add the role column with the least-privileged role as the default.
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('role', 32)->default('tomeco_editor')->after('password')->index();
        });
    }

    /**
     * Remove the role column when the migration is rolled back.
     */
    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('role');
        });
    }
};

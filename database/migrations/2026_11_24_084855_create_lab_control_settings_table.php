<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Administrator lab controls: one settings row in `public.lab_control_settings`
 * on the application connection (application data, not the `lab` schema).
 *
 * Singleton: the primary key is an enum column whose only allowed value is
 * 'singleton'. Laravel creates `CHECK (id IN ('singleton'))` for it on both
 * PostgreSQL and SQLite, and the primary key forbids a duplicate, so a second
 * row can never exist.
 *
 * The row is created enabled, which keeps Vulnerable Mode's current behavior
 * in the local environment. The setting can only make Vulnerable Mode
 * stricter: it is never consulted outside `local`
 * (App\Demonstrations\VulnerableMode). The lab account receives nothing.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('lab_control_settings', function (Blueprint $table) {
            $table->enum('id', ['singleton'])->primary();
            $table->boolean('vulnerable_mode_enabled');
            $table->foreignId('updated_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampTz('updated_at')->useCurrent();
        });

        // The initial setting was not changed by an administrator, so it has no actor.
        DB::table('lab_control_settings')->insert([
            'id' => 'singleton',
            'vulnerable_mode_enabled' => true,
            'updated_by_user_id' => null,
        ]);
    }

    /**
     * Reverse the migrations.
     *
     * Rolling back removes the setting; Vulnerable Mode then fails closed.
     */
    public function down(): void
    {
        Schema::dropIfExists('lab_control_settings');
    }
};

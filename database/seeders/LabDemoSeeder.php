<?php

namespace Database\Seeders;

use App\Demonstrations\LabDemoDataResetter;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Repeatable, clearly fictitious records for the lab demonstration tables.
 * Run with `php artisan db:seed --class=LabDemoSeeder`.
 *
 * The data and the reset itself live in App\Demonstrations\LabDemoDataResetter,
 * the single authoritative definition shared with the administrator reset on
 * the Lab Controls page. Every run replaces the five lab tables' contents
 * with the same sample rows, in one transaction on the application
 * connection, and never touches application tables. Fake passwords other
 * than the published sample are regenerated on every run (see the resetter).
 */
class LabDemoSeeder extends Seeder
{
    public const int PUBLISHED_SAMPLE_ACCOUNT_ID = LabDemoDataResetter::PUBLISHED_SAMPLE_ACCOUNT_ID;

    /**
     * The one fake password that is intentionally public (tautology sample input).
     */
    public const string PUBLISHED_SAMPLE_PASSWORD = LabDemoDataResetter::PUBLISHED_SAMPLE_PASSWORD;

    public const int RANDOM_PASSWORD_LENGTH = LabDemoDataResetter::RANDOM_PASSWORD_LENGTH;

    /**
     * A new unguessable password; see LabDemoDataResetter::randomPassword().
     */
    public static function randomPassword(): string
    {
        return LabDemoDataResetter::randomPassword();
    }

    /**
     * Run the database seeds. Does nothing unless the application connection
     * is PostgreSQL (the SQLite test database has no `lab` schema).
     */
    public function run(LabDemoDataResetter $resetter): void
    {
        if (DB::connection(LabDemoDataResetter::CONNECTION)->getDriverName() !== 'pgsql') {
            return;
        }

        $resetter->reset();
    }
}

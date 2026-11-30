<?php

namespace Tests\Feature\Models;

use App\Models\LabControlSetting;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * The Lab Controls settings table (migrated on the in-memory SQLite test
 * database; the same migration runs on PostgreSQL).
 */
class LabControlSettingTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_the_migration_creates_exactly_one_enabled_setting_without_an_actor(): void
    {
        $this->assertSame(['id', 'vulnerable_mode_enabled', 'updated_by_user_id', 'updated_at'], Schema::getColumnListing('lab_control_settings'));

        $rows = DB::table('lab_control_settings')->get();
        $this->assertCount(1, $rows);
        $this->assertSame('singleton', $rows[0]->id);
        $this->assertTrue((bool) $rows[0]->vulnerable_mode_enabled);
        $this->assertNull($rows[0]->updated_by_user_id);
        $this->assertNotNull($rows[0]->updated_at);

        $foreignKeys = Schema::getForeignKeys('lab_control_settings');
        $this->assertSame(['updated_by_user_id'], $foreignKeys[0]['columns']);
        $this->assertSame('users', $foreignKeys[0]['foreign_table']);
    }

    public function test_a_second_setting_row_is_rejected_by_the_database(): void
    {
        foreach (['singleton', 'second', ''] as $id) {
            try {
                DB::table('lab_control_settings')->insert(['id' => $id, 'vulnerable_mode_enabled' => false]);
                $this->fail("A second setting row with id [{$id}] was accepted.");
            } catch (QueryException) {
                // Expected: primary key (duplicate) or CHECK (any other id).
            }
        }

        $this->assertSame(1, DB::table('lab_control_settings')->count());
    }

    public function test_the_model_casts_its_values_and_resolves_the_actor(): void
    {
        $administrator = User::factory()->administrator()->create();
        DB::table('lab_control_settings')->update(['vulnerable_mode_enabled' => false, 'updated_by_user_id' => $administrator->id]);

        $setting = LabControlSetting::query()->find(LabControlSetting::SINGLETON_ID);

        $this->assertFalse($setting->vulnerable_mode_enabled);
        $this->assertInstanceOf(CarbonImmutable::class, $setting->updated_at);
        $this->assertTrue($setting->updatedBy->is($administrator));
    }

    public function test_nothing_is_mass_assignable(): void
    {
        $setting = new LabControlSetting;

        foreach (['id', 'vulnerable_mode_enabled', 'updated_by_user_id', 'updated_at'] as $attribute) {
            $this->assertFalse($setting->isFillable($attribute), "[{$attribute}] must not be mass assignable.");
        }
    }

    public function test_an_administrator_who_changed_the_setting_cannot_be_deleted(): void
    {
        $administrator = User::factory()->administrator()->create();
        DB::table('lab_control_settings')->update(['updated_by_user_id' => $administrator->id]);

        $this->expectException(QueryException::class);

        $administrator->delete();
    }
}

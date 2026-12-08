<?php

namespace Tests\Feature\Http\Controllers\Admin;

use App\Enums\AuditAction;
use App\Enums\AuditActorSource;
use App\Enums\VulnerableModeState;
use App\Models\AuditLog;
use App\Models\LabControlSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Administrator Lab Controls: the Vulnerable Mode setting.
 */
class LabControlsControllerTest extends TestCase
{
    use LazilyRefreshDatabase;

    /** @var list<MessageLogged> */
    private array $logged = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        Log::setDefaultDriver('null');
        Event::listen(MessageLogged::class, function (MessageLogged $entry): void {
            $this->logged[] = $entry;
        });
    }

    private function storedSetting(): object
    {
        return DB::table('lab_control_settings')->sole();
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    private function update(User $user, mixed $value, array $extra = []): TestResponse
    {
        return $this->actingAs($user)->patch(route('admin.lab-controls.vulnerable-mode.update'), ['vulnerable_mode_enabled' => $value, ...$extra]);
    }

    public function test_guests_are_redirected_to_the_login_page(): void
    {
        $this->get(route('admin.lab-controls.show'))->assertRedirect(route('login'));
        $this->patch(route('admin.lab-controls.vulnerable-mode.update'), ['vulnerable_mode_enabled' => 0])->assertRedirect(route('login'));

        $this->assertTrue((bool) $this->storedSetting()->vulnerable_mode_enabled);
    }

    public function test_students_can_neither_view_nor_change_the_setting(): void
    {
        $student = User::factory()->create();

        $this->actingAs($student)->get(route('admin.lab-controls.show'))->assertForbidden();
        $this->update($student, 0)->assertForbidden();

        $this->assertTrue((bool) $this->storedSetting()->vulnerable_mode_enabled);
        $this->assertNull($this->storedSetting()->updated_by_user_id);
        $this->actingAs($student)->get(route('student.dashboard'))
            ->assertDontSee('Lab Controls')
            ->assertDontSee(route('admin.lab-controls.show'));
    }

    public function test_the_page_explains_that_the_setting_cannot_work_outside_the_local_environment(): void
    {
        $administrator = User::factory()->administrator()->create();

        $this->actingAs($administrator)->get(route('admin.lab-controls.show'))
            ->assertOk()
            ->assertSee('<h1 class="h3 mb-1">Lab Controls</h1>', false)
            ->assertSee('Vulnerable Mode is intentionally unsafe')
            ->assertSee('This setting cannot')
            ->assertSee('make it available outside the local environment, whatever its value.')
            ->assertSee('Not the local environment: Vulnerable Mode can never run here.')
            ->assertSee(VulnerableModeState::NotLocal->label())
            ->assertSee('data-availability="not_local"', false)
            ->assertSee('Initial setting, not changed by an administrator')
            ->assertSee('>Lab Controls</a>', false);
    }

    public function test_in_the_local_environment_the_page_shows_the_effective_availability(): void
    {
        $administrator = User::factory()->administrator()->create();
        $this->app->detectEnvironment(fn (): string => 'local');

        $this->actingAs($administrator)->get(route('admin.lab-controls.show'))
            ->assertOk()
            ->assertSee('Local environment: Vulnerable Mode may run when the setting is enabled.')
            ->assertSee('data-availability="available"', false)
            ->assertSee('Disable Vulnerable Mode')
            ->assertDontSee('Enable Vulnerable Mode')
            ->assertDontSee('This setting cannot');
    }

    public function test_an_administrator_disables_and_enables_vulnerable_mode(): void
    {
        $administrator = User::factory()->administrator()->create(['name' => 'Fictional Admin', 'email' => 'fictional.admin@example.test']);

        $this->update($administrator, '0')
            ->assertRedirect(route('admin.lab-controls.show'))
            ->assertSessionHas('status', 'Vulnerable Mode setting disabled.');
        $this->assertFalse((bool) $this->storedSetting()->vulnerable_mode_enabled);
        $this->assertSame($administrator->id, (int) $this->storedSetting()->updated_by_user_id);

        $this->actingAs($administrator)->get(route('admin.lab-controls.show'))
            ->assertSee('Enable Vulnerable Mode')
            ->assertDontSee('Disable Vulnerable Mode')
            ->assertSee('by Fictional Admin &lt;fictional.admin@example.test&gt;', false);

        $this->update($administrator, '1')->assertSessionHas('status', 'Vulnerable Mode setting enabled.');
        $this->assertTrue((bool) $this->storedSetting()->vulnerable_mode_enabled);
        $this->assertSame(1, DB::table('lab_control_settings')->count());
    }

    public function test_a_successful_change_logs_only_the_new_value_and_the_administrator(): void
    {
        $administrator = User::factory()->administrator()->create();

        $this->update($administrator, '0', ['note' => 'LOG-MARKER-1199']);

        $this->assertCount(1, $this->logged);
        $this->assertSame('info', $this->logged[0]->level);
        $this->assertSame('Vulnerable Mode setting changed.', $this->logged[0]->message);
        $this->assertSame(['vulnerable_mode_enabled' => false, 'administrator_id' => $administrator->id], $this->logged[0]->context);
    }

    public function test_the_actor_and_row_cannot_be_forged_by_submitted_fields(): void
    {
        $administrator = User::factory()->administrator()->create();
        $otherUser = User::factory()->administrator()->create();

        $this->update($administrator, '0', ['updated_by_user_id' => $otherUser->id, 'id' => 'second', 'updated_at' => '2000-01-01 00:00:00'])
            ->assertSessionHasNoErrors();

        $stored = $this->storedSetting();
        $this->assertSame('singleton', $stored->id);
        $this->assertSame($administrator->id, (int) $stored->updated_by_user_id);
        $this->assertStringStartsNotWith('2000-01-01', (string) $stored->updated_at);
        $this->assertSame(1, DB::table('lab_control_settings')->count());
    }

    /**
     * @return array<string, array{mixed}>
     */
    public static function invalidValues(): array
    {
        return [
            'word' => ['yes'],
            'number 2' => ['2'],
            'empty' => [''],
            'array' => [['1']],
            'null' => [null],
        ];
    }

    #[DataProvider('invalidValues')]
    public function test_only_a_boolean_setting_is_accepted(mixed $value): void
    {
        $administrator = User::factory()->administrator()->create();

        $this->update($administrator, $value)->assertSessionHasErrors('vulnerable_mode_enabled');

        $this->assertTrue((bool) $this->storedSetting()->vulnerable_mode_enabled);
        $this->assertNull($this->storedSetting()->updated_by_user_id);
        $this->assertSame([], $this->logged);
    }

    public function test_a_missing_field_is_rejected(): void
    {
        $administrator = User::factory()->administrator()->create();

        $this->actingAs($administrator)->patch(route('admin.lab-controls.vulnerable-mode.update'), [])
            ->assertSessionHasErrors('vulnerable_mode_enabled');
        $this->assertTrue((bool) $this->storedSetting()->vulnerable_mode_enabled);
    }

    public function test_updates_are_rate_limited(): void
    {
        $administrator = User::factory()->administrator()->create();

        foreach (range(1, 10) as $attempt) {
            $this->update($administrator, $attempt % 2)->assertRedirect(route('admin.lab-controls.show'));
        }

        $this->update($administrator, 1)->assertTooManyRequests();
    }

    public function test_updates_require_a_valid_csrf_token(): void
    {
        $administrator = User::factory()->administrator()->create();
        $this->app->detectEnvironment(fn (): string => 'local');

        $this->actingAs($administrator)
            ->withSession(['_token' => 'p5a-token'])
            ->patch(route('admin.lab-controls.vulnerable-mode.update'), ['vulnerable_mode_enabled' => 0, '_token' => 'wrong-token'])
            ->assertStatus(419);
        $this->assertTrue((bool) $this->storedSetting()->vulnerable_mode_enabled);

        $this->actingAs($administrator)
            ->withSession(['_token' => 'p5a-token'])
            ->patch(route('admin.lab-controls.vulnerable-mode.update'), ['vulnerable_mode_enabled' => 0, '_token' => 'p5a-token'])
            ->assertRedirect(route('admin.lab-controls.show'));
        $this->assertFalse((bool) $this->storedSetting()->vulnerable_mode_enabled);
    }

    public function test_a_missing_setting_is_shown_as_unknown_and_an_update_recreates_the_single_row(): void
    {
        $administrator = User::factory()->administrator()->create();
        DB::table('lab_control_settings')->delete();

        $this->actingAs($administrator)->get(route('admin.lab-controls.show'))
            ->assertOk()
            ->assertSee('Unknown')
            ->assertSee('Enable Vulnerable Mode')
            ->assertSee('Disable Vulnerable Mode');

        $this->update($administrator, '0')->assertSessionHas('status', 'Vulnerable Mode setting disabled.');

        $stored = $this->storedSetting();
        $this->assertSame('singleton', $stored->id);
        $this->assertFalse((bool) $stored->vulnerable_mode_enabled);
        $this->assertSame($administrator->id, (int) $stored->updated_by_user_id);
    }

    public function test_a_failed_save_shows_a_fixed_error_and_logs_no_details(): void
    {
        $administrator = User::factory()->administrator()->create();
        Schema::drop('lab_control_settings');

        $this->update($administrator, '0')
            ->assertRedirect(route('admin.lab-controls.show'))
            ->assertSessionHasErrors(['vulnerable_mode' => 'The Vulnerable Mode setting could not be saved. It has not been changed.']);

        $this->assertCount(1, $this->logged);
        $this->assertSame('warning', $this->logged[0]->level);
        $this->assertSame('The Vulnerable Mode setting could not be saved.', $this->logged[0]->message);
        $this->assertSame(['administrator_id' => $administrator->id], $this->logged[0]->context);
    }

    public function test_the_unreadable_setting_is_reported_on_the_page_without_details(): void
    {
        $administrator = User::factory()->administrator()->create();
        Schema::drop('lab_control_settings');

        $this->actingAs($administrator)->get(route('admin.lab-controls.show'))
            ->assertOk()
            ->assertSee('Unknown')
            ->assertSee('The setting could not be read, so Vulnerable Mode is refused (fails closed).')
            ->assertDontSee('SQLSTATE')
            ->assertDontSee('no such table');
        $this->assertSame(['The Vulnerable Mode setting could not be read for Lab Controls.'], array_map(fn (MessageLogged $entry): string => $entry->message, $this->logged));
    }

    public function test_the_administrator_dashboard_links_to_lab_controls(): void
    {
        $this->actingAs(User::factory()->administrator()->create())->get(route('admin.dashboard'))
            ->assertOk()
            ->assertSee(route('admin.lab-controls.show'))
            ->assertDontSee('Vulnerable Mode settings and dashboard summaries will be added');
    }

    public function test_the_setting_model_exists_with_its_singleton_id(): void
    {
        $this->assertSame('singleton', LabControlSetting::SINGLETON_ID);
        $this->assertNotNull(LabControlSetting::query()->find(LabControlSetting::SINGLETON_ID));
    }

    public function test_each_real_change_is_audited_with_the_previous_and_new_value(): void
    {
        $administrator = User::factory()->administrator()->create(['name' => 'Auditing Admin']);

        $this->update($administrator, '0')->assertSessionHas('status', 'Vulnerable Mode setting disabled.');
        $this->update($administrator, '1')->assertSessionHas('status', 'Vulnerable Mode setting enabled.');

        $entries = AuditLog::query()->orderBy('id')->get();
        $this->assertCount(2, $entries);
        foreach ($entries as $entry) {
            $this->assertSame(AuditAction::LabVulnerableModeChanged, $entry->action);
            $this->assertSame(AuditActorSource::Web, $entry->actor_source);
            $this->assertSame($administrator->id, $entry->actor_user_id);
            $this->assertSame('Auditing Admin', $entry->actor_name);
            $this->assertNull($entry->target_user_id);
            $this->assertNull($entry->target_name);
        }
        $this->assertSame(['from' => true, 'to' => false], $entries[0]->details);
        $this->assertSame(['from' => false, 'to' => true], $entries[1]->details);
    }

    public function test_saving_the_value_the_setting_already_has_writes_no_audit_entry(): void
    {
        $this->update(User::factory()->administrator()->create(), '1')->assertSessionHas('status', 'Vulnerable Mode setting enabled.');

        $this->assertDatabaseCount('audit_logs', 0);
    }

    public function test_recreating_a_missing_setting_is_audited_without_a_previous_value(): void
    {
        $administrator = User::factory()->administrator()->create();
        DB::table('lab_control_settings')->delete();

        $this->update($administrator, '0')->assertSessionHas('status', 'Vulnerable Mode setting disabled.');

        $this->assertSame(['to' => false], AuditLog::query()->sole()->details);
    }

    public function test_a_failed_save_writes_no_audit_entry(): void
    {
        $administrator = User::factory()->administrator()->create();
        Schema::drop('lab_control_settings');

        $this->update($administrator, '0')->assertSessionHasErrors('vulnerable_mode');

        $this->assertDatabaseCount('audit_logs', 0);
    }

    public function test_when_the_audit_entry_cannot_be_written_the_setting_is_not_changed(): void
    {
        $administrator = User::factory()->administrator()->create();
        $settingBefore = $this->storedSetting();
        Schema::drop('audit_logs');

        $this->update($administrator, '0')
            ->assertRedirect(route('admin.lab-controls.show'))
            ->assertSessionHasErrors(['vulnerable_mode' => 'The Vulnerable Mode setting could not be saved. It has not been changed.'])
            ->assertSessionMissing('status');

        $this->assertEquals($settingBefore, $this->storedSetting());
        $this->assertSame(['The Vulnerable Mode setting could not be saved.'], array_map(fn (MessageLogged $entry): string => $entry->message, $this->logged));
    }

    public function test_refused_and_rejected_changes_write_no_audit_entry(): void
    {
        $this->update(User::factory()->create(), '0')->assertForbidden();
        $this->update(User::factory()->administrator()->create(), 'yes')->assertSessionHasErrors('vulnerable_mode_enabled');
        $this->update(User::factory()->superAdministrator()->create(), 'yes')->assertSessionHasErrors('vulnerable_mode_enabled');

        $this->assertDatabaseCount('audit_logs', 0);
        $this->assertTrue((bool) $this->storedSetting()->vulnerable_mode_enabled);
    }

    public function test_a_super_admin_views_the_lab_controls(): void
    {
        $superAdministrator = User::factory()->superAdministrator()->create();
        $this->app->detectEnvironment(fn (): string => 'local');

        $this->actingAs($superAdministrator)->get(route('admin.lab-controls.show'))
            ->assertOk()
            ->assertSee('<h1 class="h3 mb-1">Lab Controls</h1>', false)
            ->assertSee('data-availability="available"', false)
            ->assertSee(VulnerableModeState::Available->label())
            ->assertSee('action="'.route('admin.lab-controls.vulnerable-mode.update').'"', false)
            ->assertSee('Disable Vulnerable Mode')
            ->assertSee('aria-label="Lab environment warning"', false)
            ->assertSee('>Lab Controls</a>', false);
    }

    public function test_a_super_admin_disables_and_enables_vulnerable_mode_and_each_change_is_audited(): void
    {
        $superAdministrator = User::factory()->superAdministrator()->create(['name' => 'Platform Owner']);

        $this->update($superAdministrator, '0')
            ->assertRedirect(route('admin.lab-controls.show'))
            ->assertSessionHas('status', 'Vulnerable Mode setting disabled.');
        $this->assertFalse((bool) $this->storedSetting()->vulnerable_mode_enabled);
        $this->assertSame($superAdministrator->id, (int) $this->storedSetting()->updated_by_user_id);

        $this->actingAs($superAdministrator)->get(route('admin.lab-controls.show'))
            ->assertSee('Enable Vulnerable Mode')
            ->assertDontSee('Disable Vulnerable Mode')
            ->assertSee('by Platform Owner', false);

        $this->update($superAdministrator, '1')->assertSessionHas('status', 'Vulnerable Mode setting enabled.');
        $this->assertTrue((bool) $this->storedSetting()->vulnerable_mode_enabled);

        $entries = AuditLog::query()->orderBy('id')->get();
        $this->assertCount(2, $entries);
        foreach ($entries as $entry) {
            $this->assertSame(AuditAction::LabVulnerableModeChanged, $entry->action);
            $this->assertSame(AuditActorSource::Web, $entry->actor_source);
            $this->assertSame($superAdministrator->id, $entry->actor_user_id);
            $this->assertSame('Platform Owner', $entry->actor_name);
            $this->assertNull($entry->target_user_id);
            $this->assertNull($entry->target_name);
        }
        $this->assertSame(['from' => true, 'to' => false], $entries[0]->details);
        $this->assertSame(['from' => false, 'to' => true], $entries[1]->details);

        $raw = json_encode(DB::table('audit_logs')->get());
        foreach ([$superAdministrator->email, $superAdministrator->password] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $raw);
        }
    }

    public function test_a_super_admin_saving_the_value_the_setting_already_has_writes_no_audit_entry(): void
    {
        $superAdministrator = User::factory()->superAdministrator()->create();

        $this->update($superAdministrator, '1')->assertSessionHas('status', 'Vulnerable Mode setting enabled.');

        $this->assertDatabaseCount('audit_logs', 0);
    }

    public function test_when_the_audit_entry_cannot_be_written_a_super_admins_change_is_rolled_back(): void
    {
        $superAdministrator = User::factory()->superAdministrator()->create();
        $settingBefore = $this->storedSetting();
        Schema::drop('audit_logs');

        $this->update($superAdministrator, '0')
            ->assertRedirect(route('admin.lab-controls.show'))
            ->assertSessionHasErrors(['vulnerable_mode' => 'The Vulnerable Mode setting could not be saved. It has not been changed.'])
            ->assertSessionMissing('status');

        $this->assertEquals($settingBefore, $this->storedSetting());
    }

    #[DataProvider('invalidValues')]
    public function test_a_super_admins_setting_is_validated_like_an_administrators(mixed $value): void
    {
        $this->update(User::factory()->superAdministrator()->create(), $value)
            ->assertSessionHasErrors('vulnerable_mode_enabled');

        $this->assertTrue((bool) $this->storedSetting()->vulnerable_mode_enabled);
        $this->assertDatabaseCount('audit_logs', 0);
    }

    public function test_a_super_admins_updates_are_rate_limited(): void
    {
        $superAdministrator = User::factory()->superAdministrator()->create();

        foreach (range(1, 10) as $attempt) {
            $this->update($superAdministrator, $attempt % 2)->assertRedirect(route('admin.lab-controls.show'));
        }

        $this->update($superAdministrator, 1)->assertTooManyRequests();
    }

    public function test_a_super_admins_update_requires_a_valid_csrf_token(): void
    {
        $superAdministrator = User::factory()->superAdministrator()->create();
        // CSRF verification is skipped in the testing environment.
        $this->app->detectEnvironment(fn (): string => 'local');

        $this->actingAs($superAdministrator)
            ->withSession(['_token' => 'sa-6a-token'])
            ->patch(route('admin.lab-controls.vulnerable-mode.update'), ['vulnerable_mode_enabled' => 0, '_token' => 'wrong-token'])
            ->assertStatus(419);

        $this->assertTrue((bool) $this->storedSetting()->vulnerable_mode_enabled);
        $this->assertDatabaseCount('audit_logs', 0);
    }

    public function test_the_audit_entry_ignores_submitted_fields_and_request_metadata(): void
    {
        $administrator = User::factory()->administrator()->create(['email' => 'audit.admin@example.test']);
        $other = User::factory()->administrator()->create();

        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.77'])
            ->withHeader('User-Agent', 'AUDIT-UA-MARKER/1.0')
            ->update($administrator, '0', [
                'note' => 'FORM-VALUE-MARKER-5521',
                'actor_user_id' => $other->id,
                'action' => 'account.created',
                'details' => ['from' => false, 'injected' => 'FORM-VALUE-MARKER-5521'],
            ])->assertSessionHasNoErrors();

        $entry = AuditLog::query()->sole();
        $this->assertSame($administrator->id, $entry->actor_user_id);
        $this->assertSame(AuditAction::LabVulnerableModeChanged, $entry->action);
        $this->assertSame(['from' => true, 'to' => false], $entry->details);

        $raw = json_encode(DB::table('audit_logs')->sole());
        foreach (['FORM-VALUE-MARKER-5521', '203.0.113.77', 'AUDIT-UA-MARKER', 'audit.admin@example.test', $administrator->password] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $raw);
        }
    }
}

<?php

namespace Tests\Feature\Http\Controllers\Admin;

use App\Demonstrations\LabDemoDataResetter;
use App\Http\Controllers\Admin\LabDataResetController;
use App\Models\ComparisonRecord;
use App\Models\LabControlSetting;
use App\Models\User;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\TestResponse;
use Mockery\MockInterface;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;
use Throwable;

/**
 * The administrator lab data reset (Lab Controls). The resetter is always a
 * mock, and the `pgsql` connection is pointed at a closed port, so no test
 * here can reset or reach sqliguardDB.
 */
class LabDataResetControllerTest extends TestCase
{
    use LazilyRefreshDatabase;

    private const string PHRASE = 'RESET LAB DATA';

    /** @var list<MessageLogged> */
    private array $logged = [];

    private MockInterface $resetter;

    protected function setUp(): void
    {
        parent::setUp();

        // Safety net: nothing in this test may reach the development database.
        DB::purge('pgsql');
        config([
            'database.connections.pgsql.host' => '127.0.0.1',
            'database.connections.pgsql.port' => 1,
            'database.connections.pgsql.database' => 'sqliguard_unreachable_test_target',
            'database.connections.pgsql.password' => '',
        ]);

        $this->withoutVite();
        $this->resetter = $this->mock(LabDemoDataResetter::class);

        Log::setDefaultDriver('null');
        Event::listen(MessageLogged::class, function (MessageLogged $entry): void {
            $this->logged[] = $entry;
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function reset(?User $user, array $data = ['confirmation' => self::PHRASE]): TestResponse
    {
        if ($user !== null) {
            $this->actingAs($user);
        }

        return $this->post(route('admin.lab-controls.lab-data.reset'), $data);
    }

    public function test_guests_are_redirected_to_login_and_nothing_is_reset(): void
    {
        $this->resetter->shouldNotReceive('reset');

        $this->reset(null)->assertRedirect(route('login'));
        $this->assertSame([], $this->logged);
    }

    public function test_students_can_neither_see_nor_invoke_the_reset(): void
    {
        $this->resetter->shouldNotReceive('reset');
        $student = User::factory()->create();

        $this->actingAs($student)->get(route('admin.lab-controls.show'))->assertForbidden();
        $this->reset($student)->assertForbidden();
        $this->actingAs($student)->get(route('student.dashboard'))
            ->assertDontSee('Reset lab data')
            ->assertDontSee(route('admin.lab-controls.lab-data.reset'));
        $this->assertSame([], $this->logged);
    }

    public function test_only_administrators_hold_the_reset_ability(): void
    {
        $this->assertTrue(User::factory()->administrator()->make()->can('resetLabData', LabControlSetting::class));
        $this->assertFalse(User::factory()->make()->can('resetLabData', LabControlSetting::class));
    }

    public function test_an_administrator_sees_the_reset_section_with_its_explanation_and_typed_confirmation(): void
    {
        $this->resetter->shouldNotReceive('reset');

        $response = $this->actingAs(User::factory()->administrator()->create())->get(route('admin.lab-controls.show'))->assertOk();

        $response->assertSee('<h2 id="lab-data-reset-heading" class="h5 mb-0">Reset lab demonstration data</h2>', false)
            ->assertSee('Restores the fictitious demonstration data to its original sample records.')
            ->assertSee('including any lab data that was added or changed by hand')
            ->assertSee('It does not affect application accounts, comparison history, the Vulnerable Mode setting or database permissions.')
            ->assertSee('action="'.route('admin.lab-controls.lab-data.reset').'"', false)
            ->assertSee('name="_token"', false)
            ->assertSee('Type <strong>RESET LAB DATA</strong> to confirm', false)
            ->assertSee('<label for="lab-data-reset-confirmation"', false)
            ->assertSee('aria-describedby="lab-data-reset-help"', false)
            ->assertSee('class="btn btn-danger">Reset lab data</button>', false);

        foreach (LabDemoDataResetter::expectedRowCounts() as $table => $count) {
            $response->assertSeeInOrder(['<code>'.$table.'</code>', '<td class="text-end">'.$count.'</td>'], false);
        }

        // The reset is a separate card from the Vulnerable Mode controls, after them.
        $response->assertSeeInOrder(['id="vulnerable-mode-heading"', 'Disable Vulnerable Mode', 'id="lab-data-reset-heading"', 'Reset lab data</button>'], false);
    }

    public function test_the_correct_confirmation_resets_once_and_logs_only_the_administrator(): void
    {
        $administrator = User::factory()->administrator()->create();
        $settingBefore = DB::table('lab_control_settings')->sole();
        ComparisonRecord::factory()->for($administrator)->normal()->create();
        $this->resetter->shouldReceive('reset')->once();

        $this->reset($administrator)
            ->assertRedirect(route('admin.lab-controls.show'))
            ->assertSessionHas('status', LabDataResetController::SUCCESS_MESSAGE)
            ->assertSessionHasNoErrors();

        $this->assertCount(1, $this->logged);
        $this->assertSame('info', $this->logged[0]->level);
        $this->assertSame('Lab demonstration data reset.', $this->logged[0]->message);
        $this->assertSame(['administrator_id' => $administrator->id], $this->logged[0]->context);

        $this->assertEquals($settingBefore, DB::table('lab_control_settings')->sole(), 'The Vulnerable Mode setting is untouched.');
        $this->assertSame(1, ComparisonRecord::query()->count(), 'Comparison history is untouched.');
        $this->assertSame(1, User::query()->count(), 'Application accounts are untouched.');
    }

    public function test_the_success_message_is_shown_on_the_lab_controls_page(): void
    {
        $this->resetter->shouldReceive('reset')->once();

        $this->followingRedirects()->reset(User::factory()->administrator()->create())
            ->assertOk()
            ->assertSee(LabDataResetController::SUCCESS_MESSAGE)
            ->assertDontSee(LabDataResetController::FAILURE_MESSAGE);
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function rejectedConfirmations(): array
    {
        return [
            'missing' => [[]],
            'empty' => [['confirmation' => '']],
            'lowercase' => [['confirmation' => 'reset lab data']],
            'mixed case' => [['confirmation' => 'Reset Lab Data']],
            'partial' => [['confirmation' => 'RESET']],
            'extra words' => [['confirmation' => 'RESET LAB DATA NOW']],
            'double inner space' => [['confirmation' => 'RESET  LAB DATA']],
            'trailing period' => [['confirmation' => 'RESET LAB DATA.']],
            'array' => [['confirmation' => [self::PHRASE]]],
            'number' => [['confirmation' => 1]],
            'other field' => [['reset' => self::PHRASE]],
        ];
    }

    #[DataProvider('rejectedConfirmations')]
    public function test_a_missing_incorrect_or_malformed_confirmation_is_rejected_without_resetting(array $data): void
    {
        $this->resetter->shouldNotReceive('reset');

        $this->reset(User::factory()->administrator()->create(), $data)
            ->assertSessionHasErrors(['confirmation' => 'Type RESET LAB DATA exactly, in capital letters, to confirm the reset.'])
            ->assertSessionMissing('status');

        $this->assertSame([], $this->logged, 'A rejected confirmation is not logged.');
    }

    public function test_surrounding_spaces_are_trimmed_like_all_administrator_input(): void
    {
        $this->resetter->shouldReceive('reset')->once();

        $this->reset(User::factory()->administrator()->create(), ['confirmation' => '  '.self::PHRASE.'  '])
            ->assertSessionHas('status', LabDataResetController::SUCCESS_MESSAGE);
    }

    public function test_a_rejected_confirmation_is_shown_on_the_page_without_repeating_the_value(): void
    {
        $this->resetter->shouldNotReceive('reset');

        $this->followingRedirects()
            ->from(route('admin.lab-controls.show'))
            ->reset(User::factory()->administrator()->create(), ['confirmation' => 'WRONG-PHRASE-7319'])
            ->assertOk()
            ->assertSee('<div id="lab-data-reset-error" class="invalid-feedback">Type RESET LAB DATA exactly, in capital letters, to confirm the reset.</div>', false)
            ->assertSee('aria-describedby="lab-data-reset-help lab-data-reset-error"', false)
            ->assertDontSee('WRONG-PHRASE-7319');
    }

    public function test_forged_actor_identifiers_are_ignored(): void
    {
        $administrator = User::factory()->administrator()->create();
        $other = User::factory()->administrator()->create();
        $this->resetter->shouldReceive('reset')->once();

        $this->reset($administrator, [
            'confirmation' => self::PHRASE,
            'administrator_id' => $other->id,
            'user_id' => $other->id,
            'updated_by_user_id' => $other->id,
        ])->assertSessionHas('status');

        $this->assertSame(['administrator_id' => $administrator->id], $this->logged[0]->context);
    }

    public function test_the_reset_requires_a_valid_csrf_token(): void
    {
        $administrator = User::factory()->administrator()->create();
        $this->app->detectEnvironment(fn (): string => 'local');
        $this->resetter->shouldReceive('reset')->once();

        $this->actingAs($administrator)
            ->withSession(['_token' => 'p5b-token'])
            ->post(route('admin.lab-controls.lab-data.reset'), ['confirmation' => self::PHRASE, '_token' => 'wrong-token'])
            ->assertStatus(419);

        $this->actingAs($administrator)
            ->withSession(['_token' => 'p5b-token'])
            ->post(route('admin.lab-controls.lab-data.reset'), ['confirmation' => self::PHRASE, '_token' => 'p5b-token'])
            ->assertRedirect(route('admin.lab-controls.show'));
    }

    public function test_resets_are_limited_to_three_attempts_per_minute_per_administrator(): void
    {
        $first = User::factory()->administrator()->create();
        $second = User::factory()->administrator()->create();
        $this->resetter->shouldReceive('reset')->times(3);

        // A rejected confirmation also counts as an attempt.
        $this->reset($first, ['confirmation' => 'wrong'])->assertSessionHasErrors('confirmation');
        $this->reset($first)->assertSessionHas('status');
        $this->reset($first)->assertSessionHas('status');
        $this->reset($first)->assertTooManyRequests();

        // The limit is per administrator.
        $this->reset($second)->assertSessionHas('status');
    }

    /**
     * @return array<string, array{Closure(): Throwable}>
     */
    public static function failures(): array
    {
        return [
            'reset failed' => [fn (): Throwable => new RuntimeException(LabDemoDataResetter::FAILURE_MESSAGE)],
            'unexpected exception with details' => [fn (): Throwable => new RuntimeException('SECRET-FAILURE-DETAIL-8812')],
            'query exception with SQL and bindings' => [fn (): Throwable => new QueryException(
                'pgsql',
                'insert into "lab"."demo_account_credentials" ("account_id", "password_digest") values (?, ?)',
                [1, str_repeat('ab', 32)],
                new PDOException('SQLSTATE[08006] host=db.internal.test password=hunter2'),
            )],
        ];
    }

    #[DataProvider('failures')]
    public function test_a_failed_reset_shows_and_logs_only_fixed_messages(Closure $failure): void
    {
        $administrator = User::factory()->administrator()->create();
        $this->resetter->shouldReceive('reset')->twice()->andThrow($failure());

        $this->reset($administrator)
            ->assertRedirect(route('admin.lab-controls.show'))
            ->assertSessionHasErrors(['lab_data_reset' => LabDataResetController::FAILURE_MESSAGE])
            ->assertSessionMissing('status');

        // The same failure, followed to the Lab Controls page.
        $page = $this->followingRedirects()->reset($administrator)->assertOk();

        $this->assertCount(2, $this->logged);
        foreach ($this->logged as $entry) {
            $this->assertSame('warning', $entry->level);
            $this->assertSame('The lab demonstration data could not be reset.', $entry->message);
            $this->assertSame(['administrator_id' => $administrator->id], $entry->context);
        }

        $page->assertSee('<div class="alert alert-danger" role="alert">'.LabDataResetController::FAILURE_MESSAGE.'</div>', false)
            ->assertDontSee(LabDataResetController::SUCCESS_MESSAGE);
        foreach (['SECRET-FAILURE-DETAIL-8812', 'SQLSTATE', 'demo_account_credentials", "password_digest', 'hunter2', 'db.internal.test', str_repeat('ab', 32)] as $detail) {
            $page->assertDontSee($detail, false);
        }
    }

    public function test_the_vulnerable_mode_controls_keep_their_own_authorization_and_behaviour(): void
    {
        $this->resetter->shouldNotReceive('reset');
        $administrator = User::factory()->administrator()->create();

        $this->actingAs($administrator)
            ->patch(route('admin.lab-controls.vulnerable-mode.update'), ['vulnerable_mode_enabled' => '0'])
            ->assertSessionHas('status', 'Vulnerable Mode setting disabled.');
        $this->assertFalse((bool) DB::table('lab_control_settings')->value('vulnerable_mode_enabled'));

        $this->actingAs(User::factory()->create())
            ->patch(route('admin.lab-controls.vulnerable-mode.update'), ['vulnerable_mode_enabled' => '1'])
            ->assertForbidden();
    }
}

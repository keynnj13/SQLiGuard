<?php

namespace Tests\Feature\Http\Controllers;

use App\Demonstrations\ModeResult;
use App\Enums\DemonstrationType;
use App\Enums\VulnerableModeState;
use App\Models\ComparisonRecord;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * The demonstration pages and runs under the administrator's Vulnerable Mode
 * setting. Real runs (lab-database) query the `lab` schema read-only; the
 * setting and history live on the in-memory SQLite test database.
 */
class DemonstrationVulnerableModeTest extends TestCase
{
    use LazilyRefreshDatabase;

    private const string BANNER = 'Lab environment warning';

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
    }

    private function setVulnerableMode(bool $enabled): void
    {
        DB::table('lab_control_settings')->update(['vulnerable_mode_enabled' => $enabled]);
    }

    /**
     * @param  array<string, string>  $input
     */
    private function runAs(User $user, DemonstrationType $type, array $input): TestResponse
    {
        return $this->actingAs($user)
            ->withSession(['_token' => 'p5a-run-token'])
            ->post(route('demonstrations.run', $type), [...$input, '_token' => 'p5a-run-token']);
    }

    /**
     * @return array<string, array{string, bool, ?string, bool}>
     */
    public static function pageStates(): array
    {
        return [
            'local, enabled' => ['local', true, null, true],
            'local, disabled by an administrator' => ['local', false, VulnerableModeState::DisabledByAdministrator->pageNotice(), false],
            'not local, setting enabled' => ['production', true, VulnerableModeState::NotLocal->pageNotice(), false],
            'not local, setting disabled' => ['production', false, VulnerableModeState::NotLocal->pageNotice(), false],
        ];
    }

    #[DataProvider('pageStates')]
    public function test_the_demonstration_pages_state_why_vulnerable_mode_is_unavailable(string $environment, bool $enabled, ?string $notice, bool $banner): void
    {
        $this->setVulnerableMode($enabled);
        $this->app->detectEnvironment(fn (): string => $environment);
        $student = User::factory()->create();

        foreach ([route('demonstrations.index'), route('demonstrations.show', DemonstrationType::Comment)] as $url) {
            $response = $this->actingAs($student)->get($url)->assertOk();

            $banner ? $response->assertSee(self::BANNER) : $response->assertDontSee(self::BANNER);
            if ($notice === null) {
                $response->assertDontSee('Only Secure Mode will run.');
            } else {
                $response->assertSee($notice);
            }
        }

        // Secure Mode stays available: the comparison form is always shown.
        $this->actingAs($student)->get(route('demonstrations.show', DemonstrationType::Comment))->assertSee('Run comparison');
    }

    public function test_the_lab_warning_is_a_note_not_an_alert(): void
    {
        $this->app->detectEnvironment(fn (): string => 'local');

        $this->get(route('home'))
            ->assertSee('role="note" aria-label="Lab environment warning"', false)
            ->assertDontSee('role="alert"', false);
    }

    #[Group('lab-database')]
    public function test_when_disabled_only_secure_mode_runs_and_history_stores_the_existing_refused_metadata(): void
    {
        $this->setVulnerableMode(false);
        $this->app->detectEnvironment(fn (): string => 'local');
        $student = User::factory()->create();

        $response = $this->runAs($student, DemonstrationType::Comment, ['team' => "team-alpha' --"]);

        $response->assertOk()
            ->assertSee(VulnerableModeState::DisabledByAdministrator->refusalMessage())
            ->assertSee(VulnerableModeState::DisabledByAdministrator->pageNotice())
            ->assertSee('Secure Mode only')
            ->assertSee('Skipped (restricted)')
            ->assertSee('data-classification="comment"', false)
            ->assertDontSee(self::BANNER);

        $comparison = $response->viewData('comparison');
        $this->assertSame(ModeResult::REFUSED, $comparison->vulnerable->status);
        $this->assertSame(ModeResult::EXECUTED, $comparison->secure->status, 'Secure Mode still runs.');
        $this->assertNull($comparison->inputAlteredQuery());

        $record = ComparisonRecord::query()->sole();
        $this->assertSame([ModeResult::REFUSED, null, false, null, null, null], [
            $record->vulnerable_status, $record->vulnerable_row_count, $record->vulnerable_truncated,
            $record->vulnerable_error_category, $record->vulnerable_duration_us, $record->results_differ,
        ]);
        $this->assertSame(ModeResult::EXECUTED, $record->secure_status);
        $this->assertSame(['id', 'user_id', 'demonstration_type', 'classification_category', 'classification_rules', 'classifier_version',
            'vulnerable_status', 'vulnerable_row_count', 'vulnerable_truncated', 'vulnerable_error_category', 'vulnerable_duration_us',
            'secure_status', 'secure_row_count', 'secure_error_category', 'secure_duration_us', 'results_differ', 'created_at'],
            Schema::getColumnListing('comparison_records'),
            'No refusal reason or other field is added to history.');
        $this->assertStringNotContainsString('administrator', json_encode(DB::table('comparison_records')->get()));
    }

    #[Group('lab-database')]
    public function test_outside_local_the_stored_setting_never_enables_vulnerable_mode(): void
    {
        $this->setVulnerableMode(true);
        $this->app->detectEnvironment(fn (): string => 'production');

        $response = $this->runAs(User::factory()->administrator()->create(), DemonstrationType::Comment, ['team' => "team-alpha' --"]);

        $response->assertOk()->assertSee(VulnerableModeState::NotLocal->refusalMessage())
            ->assertSee('Secure Mode only')
            ->assertSee('Skipped (restricted)');
        $this->assertSame(ModeResult::REFUSED, $response->viewData('comparison')->vulnerable->status);
        $this->assertSame(ModeResult::EXECUTED, $response->viewData('comparison')->secure->status);
    }

    #[Group('lab-database')]
    public function test_an_administrator_change_applies_to_the_next_request(): void
    {
        $this->app->detectEnvironment(fn (): string => 'local');
        $administrator = User::factory()->administrator()->create();
        $student = User::factory()->create();
        $input = ['team' => "team-alpha' --"];

        $this->assertSame(ModeResult::EXECUTED, $this->runAs($student, DemonstrationType::Comment, $input)->viewData('comparison')->vulnerable->status);

        $this->actingAs($administrator)
            ->withSession(['_token' => 'p5a-run-token'])
            ->patch(route('admin.lab-controls.vulnerable-mode.update'), ['vulnerable_mode_enabled' => '0', '_token' => 'p5a-run-token'])
            ->assertRedirect(route('admin.lab-controls.show'));

        $disabled = $this->runAs($student, DemonstrationType::Comment, $input);
        $this->assertSame(ModeResult::REFUSED, $disabled->viewData('comparison')->vulnerable->status);
        $this->assertSame(ModeResult::EXECUTED, $disabled->viewData('comparison')->secure->status);

        $this->actingAs($administrator)
            ->withSession(['_token' => 'p5a-run-token'])
            ->patch(route('admin.lab-controls.vulnerable-mode.update'), ['vulnerable_mode_enabled' => '1', '_token' => 'p5a-run-token']);

        $this->assertSame(ModeResult::EXECUTED, $this->runAs($student, DemonstrationType::Comment, $input)->viewData('comparison')->vulnerable->status);
        $this->assertSame(3, ComparisonRecord::query()->count());
    }
}

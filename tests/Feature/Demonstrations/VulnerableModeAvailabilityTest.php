<?php

namespace Tests\Feature\Demonstrations;

use App\Demonstrations\DemonstrationRunner;
use App\Demonstrations\ModeResult;
use App\Demonstrations\UnionDemonstration;
use App\Demonstrations\VulnerableMode;
use App\Demonstrations\VulnerableModeAvailability;
use App\Demonstrations\VulnerableQuery;
use App\Demonstrations\VulnerableQueryExecutor;
use App\Enums\DemonstrationType;
use App\Enums\VulnerableModeState;
use App\Models\LabControlSetting;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;
use Tests\TestCase;

/**
 * Vulnerable Mode availability: `local` AND the administrator setting, with
 * the environment checked first, failing closed, resolved once per request.
 */
class VulnerableModeAvailabilityTest extends TestCase
{
    use LazilyRefreshDatabase;

    /** @var list<MessageLogged> */
    private array $logged = [];

    /** @var list<string> */
    private array $settingQueries = [];

    protected function setUp(): void
    {
        parent::setUp();

        // Capture every log entry without writing to storage/logs.
        Log::setDefaultDriver('null');
        Event::listen(MessageLogged::class, function (MessageLogged $entry): void {
            $this->logged[] = $entry;
        });
        // Successful reads of the setting (a failing query fires no event).
        DB::listen(function (QueryExecuted $query): void {
            if (str_starts_with(strtolower($query->sql), 'select') && str_contains($query->sql, 'lab_control_settings')) {
                $this->settingQueries[] = $query->sql;
            }
        });
    }

    /**
     * Prepare the stored setting, then start a fresh request and environment.
     */
    private function given(string $environment, string $setting): void
    {
        match ($setting) {
            'enabled' => DB::table('lab_control_settings')->update(['vulnerable_mode_enabled' => true]),
            'disabled' => DB::table('lab_control_settings')->update(['vulnerable_mode_enabled' => false]),
            'missing' => DB::table('lab_control_settings')->delete(),
            'unreadable' => Schema::drop('lab_control_settings'),
        };

        $this->settingQueries = [];
        $this->logged = [];
        $this->app->detectEnvironment(fn (): string => $environment);
        $this->app->instance('request', Request::create('/demonstrations'));
    }

    /**
     * @return array<string, array{string, string, VulnerableModeState}>
     */
    public static function matrix(): array
    {
        return [
            'local, enabled' => ['local', 'enabled', VulnerableModeState::Available],
            'local, disabled' => ['local', 'disabled', VulnerableModeState::DisabledByAdministrator],
            'local, row missing' => ['local', 'missing', VulnerableModeState::SettingUnavailable],
            'local, read failure' => ['local', 'unreadable', VulnerableModeState::SettingUnavailable],
            'production, enabled' => ['production', 'enabled', VulnerableModeState::NotLocal],
            'production, disabled' => ['production', 'disabled', VulnerableModeState::NotLocal],
            'production, row missing' => ['production', 'missing', VulnerableModeState::NotLocal],
            'testing, enabled' => ['testing', 'enabled', VulnerableModeState::NotLocal],
            'staging, read failure' => ['staging', 'unreadable', VulnerableModeState::NotLocal],
        ];
    }

    #[DataProvider('matrix')]
    public function test_availability_requires_the_local_environment_and_the_enabled_setting(string $environment, string $setting, VulnerableModeState $expected): void
    {
        $this->given($environment, $setting);

        $this->assertSame($expected, VulnerableMode::state());
        $this->assertSame($expected === VulnerableModeState::Available, VulnerableMode::isAvailable());

        if ($environment !== 'local') {
            $this->assertSame([], $this->settingQueries, 'Outside local the setting must not be read.');
            $this->assertSame([], $this->logged, 'Outside local nothing about the setting is logged.');
        } elseif ($setting === 'unreadable') {
            $this->assertCount(1, $this->logged, 'The failed read is reported once.');
        } else {
            $this->assertCount(1, $this->settingQueries, 'Inside local the setting is read exactly once.');
        }
    }

    public function test_an_unexpected_resolution_error_fails_closed_with_a_fixed_message(): void
    {
        $this->given('local', 'enabled');
        LabControlSetting::retrieved(fn () => throw new RuntimeException('SECRET-ERROR-DETAIL-7731'));

        $this->assertSame(VulnerableModeState::SettingUnavailable, VulnerableMode::state());
        $this->assertCount(1, $this->logged);
        $this->assertSame('warning', $this->logged[0]->level);
        $this->assertSame('The Vulnerable Mode setting could not be read. Vulnerable Mode is disabled.', $this->logged[0]->message);
        $this->assertSame([], $this->logged[0]->context);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function failedReads(): array
    {
        return [
            'unreadable' => ['unreadable', 'The Vulnerable Mode setting could not be read. Vulnerable Mode is disabled.'],
            'missing' => ['missing', 'The Vulnerable Mode setting is missing. Vulnerable Mode is disabled.'],
        ];
    }

    #[DataProvider('failedReads')]
    public function test_failed_reads_log_one_fixed_warning_without_details(string $setting, string $message): void
    {
        $this->given('local', $setting);

        VulnerableMode::state();
        VulnerableMode::isAvailable();

        $this->assertCount(1, $this->logged, 'Logged once per request, not once per check.');
        $this->assertSame('warning', $this->logged[0]->level);
        $this->assertSame($message, $this->logged[0]->message);
        $this->assertSame([], $this->logged[0]->context);
        foreach (['select', 'lab_control_settings', 'SQLSTATE', 'sqlite', 'memory'] as $detail) {
            $this->assertStringNotContainsStringIgnoringCase($detail, $this->logged[0]->message);
        }
    }

    public function test_the_state_is_resolved_once_per_request_and_again_for_the_next_request(): void
    {
        $this->given('local', 'enabled');

        $this->assertTrue(VulnerableMode::isAvailable());
        DB::table('lab_control_settings')->update(['vulnerable_mode_enabled' => false]);

        $this->assertTrue(VulnerableMode::isAvailable(), 'A change during the request must not affect that request.');
        $this->assertSame(VulnerableModeState::Available, VulnerableMode::state());
        $this->assertCount(1, $this->settingQueries, 'Every check in one request reuses one read.');

        $this->app->instance('request', Request::create('/next-request'));

        $this->assertSame(VulnerableModeState::DisabledByAdministrator, VulnerableMode::state(), 'The next request observes the new setting.');
        $this->assertCount(2, $this->settingQueries);
    }

    public function test_clearing_scoped_instances_never_keeps_a_stale_state(): void
    {
        $this->given('local', 'enabled');
        $first = $this->app->make(VulnerableModeAvailability::class);
        $this->assertTrue(VulnerableMode::isAvailable());

        DB::table('lab_control_settings')->update(['vulnerable_mode_enabled' => false]);
        $this->app->forgetScopedInstances(); // as between queue jobs or Octane requests

        $this->assertNotSame($first, $this->app->make(VulnerableModeAvailability::class));
        $this->assertFalse(VulnerableMode::isAvailable());
    }

    public function test_the_executor_refuses_when_the_administrator_disabled_vulnerable_mode(): void
    {
        $this->given('local', 'disabled');

        $this->expectException(RuntimeException::class);

        $this->app->make(VulnerableQueryExecutor::class)->execute(
            VulnerableQuery::fromTemplate(UnionDemonstration::TEMPLATE, ['category' => 'stationery']),
            (new UnionDemonstration)->columns(),
        );
    }

    /**
     * The runner resolves availability before the executor checks it again.
     * Both use the request's resolved state, so a change between the two
     * checks can neither refuse halfway nor throw (no 500).
     */
    #[Group('lab-database')]
    public function test_runner_and_executor_agree_within_one_request_even_if_the_setting_changes(): void
    {
        $this->given('local', 'enabled');
        $this->assertTrue(VulnerableMode::isAvailable());
        DB::table('lab_control_settings')->update(['vulnerable_mode_enabled' => false]);

        $comparison = $this->app->make(DemonstrationRunner::class)->compare(DemonstrationType::Union, ['category' => 'stationery']);

        $this->assertSame(ModeResult::EXECUTED, $comparison->vulnerable->status);
        $this->assertSame(ModeResult::EXECUTED, $comparison->secure->status);

        $this->app->instance('request', Request::create('/next-request'));
        $next = $this->app->make(DemonstrationRunner::class)->compare(DemonstrationType::Union, ['category' => 'stationery']);

        $this->assertSame(ModeResult::REFUSED, $next->vulnerable->status);
        $this->assertSame(VulnerableModeState::DisabledByAdministrator->refusalMessage(), $next->vulnerable->message);
        $this->assertSame(ModeResult::EXECUTED, $next->secure->status, 'Secure Mode never depends on the setting.');
    }
}

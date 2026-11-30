<?php

namespace Tests\Feature\Demonstrations;

use App\Demonstrations\DemonstrationRunner;
use App\Demonstrations\ModeResult;
use App\Enums\DemonstrationErrorCategory;
use App\Enums\DemonstrationType;
use App\Models\ComparisonRecord;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

/**
 * A failed Secure Mode attempt keeps its measured duration and is recorded in
 * history. Secure Mode's parameterized query cannot be made to fail through
 * input, so the `lab` connection is pointed at an empty in-memory SQLite
 * database for these tests: the query fails without reaching PostgreSQL.
 * The `testing` environment refuses Vulnerable Mode before any execution.
 */
class DemonstrationRunnerDurationTest extends TestCase
{
    use LazilyRefreshDatabase;

    private const string MARKER = 'stationery-P5DUR-7781';

    /** @var list<MessageLogged> */
    private array $logged = [];

    protected function setUp(): void
    {
        parent::setUp();

        DB::purge('lab');
        config(['database.connections.lab' => [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
        ]]);

        $this->withoutVite();
        Log::setDefaultDriver('null');
        Event::listen(MessageLogged::class, function (MessageLogged $entry): void {
            $this->logged[] = $entry;
        });
    }

    protected function tearDown(): void
    {
        DB::purge('lab');

        parent::tearDown();
    }

    public function test_a_failed_secure_attempt_keeps_its_duration_and_a_refused_vulnerable_mode_has_none(): void
    {
        $comparison = $this->app->make(DemonstrationRunner::class)->compare(DemonstrationType::Union, ['category' => self::MARKER]);

        $this->assertSame(ModeResult::REFUSED, $comparison->vulnerable->status);
        $this->assertNull($comparison->vulnerable->durationMicroseconds, 'A refused mode made no attempt, so it has no duration.');
        $this->assertNull($comparison->vulnerable->errorCategory);

        $this->assertSame(ModeResult::FAILED, $comparison->secure->status);
        $this->assertIsInt($comparison->secure->durationMicroseconds, 'A failed attempt keeps its measured duration.');
        $this->assertGreaterThanOrEqual(0, $comparison->secure->durationMicroseconds);
        $this->assertSame(DemonstrationErrorCategory::Unexpected, $comparison->secure->errorCategory);
        $this->assertSame(DemonstrationErrorCategory::Unexpected->safeMessage(), $comparison->secure->message);
    }

    public function test_a_comparison_with_a_failed_secure_mode_creates_exactly_one_private_history_record(): void
    {
        $student = User::factory()->create();

        $this->actingAs($student)
            ->post(route('demonstrations.run', DemonstrationType::Union), ['category' => self::MARKER])
            ->assertOk()
            ->assertDontSee('Comparison completed, but its history could not be saved.');

        $record = ComparisonRecord::query()->sole();
        $this->assertTrue($record->user->is($student));
        $this->assertSame([ModeResult::REFUSED, null, null], [$record->vulnerable_status, $record->vulnerable_duration_us, $record->vulnerable_error_category]);
        $this->assertSame(ModeResult::FAILED, $record->secure_status);
        $this->assertIsInt($record->secure_duration_us);
        $this->assertGreaterThanOrEqual(0, $record->secure_duration_us);
        $this->assertSame(DemonstrationErrorCategory::Unexpected, $record->secure_error_category);
        $this->assertNull($record->secure_row_count);

        // Neither the stored record nor the log contains the input or any SQL.
        $stored = json_encode(DB::table('comparison_records')->get());
        foreach ([self::MARKER, 'select', 'demo_products'] as $forbidden) {
            $this->assertStringNotContainsStringIgnoringCase($forbidden, $stored);
        }
        foreach ($this->logged as $entry) {
            $this->assertStringNotContainsString(self::MARKER, $entry->message.json_encode($entry->context));
            $this->assertSame(['demonstration', 'mode', 'sqlstate'], array_keys($entry->context));
        }
    }
}

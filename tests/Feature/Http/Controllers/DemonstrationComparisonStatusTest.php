<?php

namespace Tests\Feature\Http\Controllers;

use App\Demonstrations\Classification\Classification;
use App\Demonstrations\Classification\PayloadClassifier;
use App\Demonstrations\Comparison;
use App\Demonstrations\ModeResult;
use App\Enums\DemonstrationErrorCategory;
use App\Enums\DemonstrationType;
use App\Enums\PayloadCategory;
use App\Enums\VulnerableModeState;
use Illuminate\Testing\TestView;
use Tests\TestCase;

/**
 * The comparison badge and mode status labels on the demonstration page,
 * rendered from hand-made results (no database, no query is executed).
 * Whether Vulnerable Mode may run is covered by DemonstrationVulnerableModeTest.
 */
class DemonstrationComparisonStatusTest extends TestCase
{
    private const string SECURE_ONLY_NOTICE = 'Secure Mode executed successfully. Vulnerable Mode was safely skipped because of the server restriction, so there is no vulnerable result to compare.';

    private static function executed(string $mode): ModeResult
    {
        return new ModeResult(mode: $mode, status: ModeResult::EXECUTED, sql: 'SELECT 1', rows: [['name' => 'team-alpha']], summary: '1 row(s).');
    }

    private static function failed(string $mode): ModeResult
    {
        $category = DemonstrationErrorCategory::Unexpected;

        return new ModeResult(mode: $mode, status: ModeResult::FAILED, sql: 'SELECT 1', summary: 'The database rejected the query.', message: $category->safeMessage(), errorCategory: $category);
    }

    private static function refused(): ModeResult
    {
        return new ModeResult(mode: ModeResult::VULNERABLE, status: ModeResult::REFUSED, sql: 'SELECT 1', summary: 'Not executed.', message: VulnerableModeState::NotLocal->refusalMessage());
    }

    private function render(ModeResult $vulnerable, ModeResult $secure): TestView
    {
        $type = DemonstrationType::Comment;
        $comparison = new Comparison($type, $type->demonstration(), ['team' => 'team-alpha'], $vulnerable, $secure);

        return $this->withViewErrors([])->view('demonstrations.show', [
            'type' => $type,
            'types' => DemonstrationType::cases(),
            'demonstration' => $type->demonstration(),
            'values' => $comparison->input,
            'comparison' => $comparison,
            'classification' => new Classification(PayloadCategory::Normal, [], [], PayloadClassifier::VERSION),
            'classificationRules' => [],
            'historyRecorded' => true,
            'vulnerableModeAvailable' => false,
            'vulnerableModeNotice' => VulnerableModeState::NotLocal->pageNotice(),
        ]);
    }

    public function test_a_refused_vulnerable_mode_with_an_executed_secure_mode_is_shown_as_secure_mode_only(): void
    {
        $this->render(self::refused(), self::executed(ModeResult::SECURE))
            ->assertSee('Secure Mode only')
            ->assertSee(self::SECURE_ONLY_NOTICE)
            ->assertSee('data-comparison-status="secure-only"', false)
            ->assertSee('Skipped (restricted)')
            ->assertSee(VulnerableModeState::NotLocal->refusalMessage())
            ->assertDontSee('Not compared')
            ->assertDontSee('Not executed');
    }

    public function test_a_refused_vulnerable_mode_is_labelled_skipped_restricted_in_its_panel(): void
    {
        $this->render(self::refused(), self::failed(ModeResult::SECURE))
            ->assertSeeInOrder(['Vulnerable Mode', 'Skipped (restricted)', 'Secure Mode', 'Database error']);
    }

    public function test_a_failed_secure_mode_is_still_shown_as_not_compared(): void
    {
        foreach ([self::refused(), self::executed(ModeResult::VULNERABLE)] as $vulnerable) {
            $this->render($vulnerable, self::failed(ModeResult::SECURE))
                ->assertSee('Not compared')
                ->assertSee('Secure Mode did not complete successfully, so no valid comparison is available.')
                ->assertDontSee('Secure Mode only')
                ->assertDontSee(self::SECURE_ONLY_NOTICE)
                ->assertDontSee('data-comparison-status="secure-only"', false);
        }
    }

    public function test_compared_outcomes_are_unchanged(): void
    {
        $this->render(self::executed(ModeResult::VULNERABLE), self::executed(ModeResult::SECURE))
            ->assertSee('Same behavior in both modes')
            ->assertDontSee('Secure Mode only')
            ->assertDontSee('Skipped (restricted)');

        $this->render(self::failed(ModeResult::VULNERABLE), self::executed(ModeResult::SECURE))
            ->assertSee('Input altered the vulnerable query')
            ->assertDontSee('Secure Mode only');
    }
}

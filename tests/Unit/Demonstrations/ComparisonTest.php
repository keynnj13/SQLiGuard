<?php

namespace Tests\Unit\Demonstrations;

use App\Demonstrations\Comparison;
use App\Demonstrations\ModeResult;
use App\Enums\DemonstrationErrorCategory;
use App\Enums\DemonstrationType;
use App\Enums\VulnerableModeState;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Comparison::secureOnly() and the explanation for a refused Vulnerable Mode,
 * built from hand-made results. Display only: inputAlteredQuery() keeps its
 * null result for every comparison that cannot be compared.
 */
class ComparisonTest extends TestCase
{
    private const string SECURE_ONLY_WHY = 'Secure Mode executed successfully. Vulnerable Mode was safely skipped because of the server restriction';

    private const string NOT_COMPARED_WHY = 'Secure Mode did not complete successfully, so no valid comparison is available. Secure Mode\'s result defines the intended behavior that Vulnerable Mode is compared against, and the Secure Mode panel shows why it could not run.';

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

    private static function comparison(ModeResult $vulnerable, ModeResult $secure): Comparison
    {
        $type = DemonstrationType::Comment;

        return new Comparison($type, $type->demonstration(), ['team' => 'team-alpha'], $vulnerable, $secure);
    }

    /**
     * @return array<string, array{ModeResult, ModeResult, bool}>
     */
    public static function modeOutcomes(): array
    {
        return [
            'vulnerable refused, secure executed' => [self::refused(), self::executed(ModeResult::SECURE), true],
            'vulnerable refused, secure failed' => [self::refused(), self::failed(ModeResult::SECURE), false],
            'both executed' => [self::executed(ModeResult::VULNERABLE), self::executed(ModeResult::SECURE), false],
            'vulnerable failed, secure executed' => [self::failed(ModeResult::VULNERABLE), self::executed(ModeResult::SECURE), false],
            'vulnerable executed, secure failed' => [self::executed(ModeResult::VULNERABLE), self::failed(ModeResult::SECURE), false],
        ];
    }

    #[DataProvider('modeOutcomes')]
    public function test_secure_only_is_true_only_when_vulnerable_mode_was_refused_and_secure_mode_executed(ModeResult $vulnerable, ModeResult $secure, bool $expected): void
    {
        $this->assertSame($expected, self::comparison($vulnerable, $secure)->secureOnly());
    }

    public function test_a_secure_only_comparison_is_still_not_compared(): void
    {
        $this->assertNull(self::comparison(self::refused(), self::executed(ModeResult::SECURE))->inputAlteredQuery());
    }

    public function test_a_secure_only_comparison_explains_that_vulnerable_mode_was_safely_skipped(): void
    {
        $explanations = self::comparison(self::refused(), self::executed(ModeResult::SECURE))->explanations();

        $this->assertStringStartsWith(self::SECURE_ONLY_WHY, $explanations['why']);
        $this->assertSame(VulnerableModeState::NotLocal->refusalMessage(), $explanations['vulnerable']);
    }

    /**
     * @return array<string, array{ModeResult}>
     */
    public static function vulnerableOutcomesWithFailedSecureMode(): array
    {
        return [
            'vulnerable refused' => [self::refused()],
            'vulnerable executed' => [self::executed(ModeResult::VULNERABLE)],
        ];
    }

    #[DataProvider('vulnerableOutcomesWithFailedSecureMode')]
    public function test_a_failed_secure_mode_explains_that_no_valid_comparison_is_available(ModeResult $vulnerable): void
    {
        $comparison = self::comparison($vulnerable, self::failed(ModeResult::SECURE));

        $this->assertNull($comparison->inputAlteredQuery());
        $this->assertFalse($comparison->secureOnly());
        $this->assertSame(self::NOT_COMPARED_WHY, $comparison->explanations()['why']);
        $this->assertStringNotContainsString('Only Secure Mode ran', $comparison->explanations()['why']);
    }
}

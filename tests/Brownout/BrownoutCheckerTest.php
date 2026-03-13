<?php

declare(strict_types=1);

namespace Tiime\ApiDeprecationBundle\Tests\Brownout;

use Innmind\BlackBox\PHPUnit\BlackBox;
use Innmind\BlackBox\Set;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use Tiime\ApiDeprecationBundle\Brownout\BrownoutChecker;
use Tiime\ApiDeprecationBundle\Brownout\PercentagePhase;
use Tiime\ApiDeprecationBundle\Brownout\Phase;
use Tiime\ApiDeprecationBundle\Brownout\Strategy;

final class BrownoutCheckerTest extends TestCase
{
    use BlackBox;

    private const SUNSET = '2025-01-01 00:00:00';

    public function testNoPhaseActiveWhenTooEarlyForAllPhases(): void
    {
        $strategy = $this->createProgressiveStrategy();
        $checker = $this->createChecker(['progressive' => $strategy], '2024-10-01 10:05:00');

        self::assertFalse($checker->isInBrownoutWindow('progressive', $this->sunsetDate()));
    }

    public function testPhase1ActiveAt30DaysBefore(): void
    {
        // 30 days before sunset = 2024-12-02. Clock is 2024-12-02 10:05 (Monday).
        // Phase 1: cron "0 10 * * 1" (Monday 10h), duration 15min.
        // 10:05 is inside [10:00, 10:15).
        $strategy = $this->createProgressiveStrategy();
        $checker = $this->createChecker(['progressive' => $strategy], '2024-12-02 10:05:00');

        self::assertTrue($checker->isInBrownoutWindow('progressive', $this->sunsetDate()));
    }

    public function testPhase2ActiveAt14DaysBefore(): void
    {
        // 14 days before sunset = 2024-12-18. Clock is 2024-12-20 12:05.
        // Phase 2: cron "0 */4 * * *" (every 4h), duration 30min.
        // Previous cron run: 12:00. 12:05 is inside [12:00, 12:30).
        $strategy = $this->createProgressiveStrategy();
        $checker = $this->createChecker(['progressive' => $strategy], '2024-12-20 12:05:00');

        self::assertTrue($checker->isInBrownoutWindow('progressive', $this->sunsetDate()));
    }

    public function testPhase3ActiveAt7DaysBefore(): void
    {
        // 7 days before sunset = 2024-12-25. Clock is 2024-12-26 15:10.
        // Phase 3: cron "0 * * * *" (every hour), duration 45min.
        // Previous cron run: 15:00. 15:10 is inside [15:00, 15:45).
        $strategy = $this->createProgressiveStrategy();
        $checker = $this->createChecker(['progressive' => $strategy], '2024-12-26 15:10:00');

        self::assertTrue($checker->isInBrownoutWindow('progressive', $this->sunsetDate()));
    }

    public function testOutsideCronWindowInActivePhase(): void
    {
        // Phase 3 active (7 days before). Cron every hour, duration 45min.
        // Clock: 15:50 -> outside [15:00, 15:45).
        $strategy = $this->createProgressiveStrategy();
        $checker = $this->createChecker(['progressive' => $strategy], '2024-12-26 15:50:00');

        self::assertFalse($checker->isInBrownoutWindow('progressive', $this->sunsetDate()));
    }

    public function testSinglePhaseStrategy(): void
    {
        $strategy = new Strategy([
            new Phase(\DateInterval::createFromDateString('60 days'), '0 10 * * 1', 15),
        ]);
        // 60 days before 2025-01-01 = 2024-11-02. Clock: 2024-11-04 10:05 (Monday).
        $checker = $this->createChecker(['weekly' => $strategy], '2024-11-04 10:05:00');

        self::assertTrue($checker->isInBrownoutWindow('weekly', $this->sunsetDate()));
    }

    public function testUnknownStrategyThrowsException(): void
    {
        $checker = $this->createChecker([], '2024-12-20 10:00:00');

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Unknown brownout strategy "nonexistent"');

        $checker->isInBrownoutWindow('nonexistent', $this->sunsetDate());
    }

    public function testExactStartOfWindow(): void
    {
        $strategy = new Strategy([
            new Phase(\DateInterval::createFromDateString('30 days'), '0 * * * *', 15),
        ]);
        $checker = $this->createChecker(['test' => $strategy], '2024-12-10 10:00:00');

        self::assertTrue($checker->isInBrownoutWindow('test', $this->sunsetDate()));
    }

    public function testExactEndOfWindowIsExclusive(): void
    {
        $strategy = new Strategy([
            new Phase(\DateInterval::createFromDateString('30 days'), '0 * * * *', 15),
        ]);
        $checker = $this->createChecker(['test' => $strategy], '2024-12-10 10:15:00');

        self::assertFalse($checker->isInBrownoutWindow('test', $this->sunsetDate()));
    }

    public function testBrownoutWindowBoundariesForAnyDuration(): void
    {
        $this
            ->forAll(
                Set::integers()->between(1, 59),
                Set::integers()->between(0, 23),
            )
            ->then(function (int $duration, int $hour): void {
                $strategy = new Strategy([
                    new Phase(\DateInterval::createFromDateString('30 days'), '0 * * * *', $duration),
                ]);

                $sunsetDate = $this->sunsetDate();

                // Exact start of window: previousRun + 0s -> inside
                $atStart = \sprintf('2024-12-10 %02d:00:00', $hour);
                $checker = $this->createChecker(['test' => $strategy], $atStart);
                $this->assertTrue(
                    $checker->isInBrownoutWindow('test', $sunsetDate),
                    \sprintf('Expected inside window at start (hour=%d, duration=%d)', $hour, $duration),
                );

                // previousRun + duration - 1 min -> inside
                $beforeEnd = \sprintf('2024-12-10 %02d:%02d:00', $hour, $duration - 1);
                $checker = $this->createChecker(['test' => $strategy], $beforeEnd);
                $this->assertTrue(
                    $checker->isInBrownoutWindow('test', $sunsetDate),
                    \sprintf('Expected inside window at duration-1 (hour=%d, duration=%d)', $hour, $duration),
                );

                // previousRun + duration -> outside (exclusive end)
                $atEnd = \sprintf('2024-12-10 %02d:%02d:00', $hour, $duration);
                $checker = $this->createChecker(['test' => $strategy], $atEnd);
                $this->assertFalse(
                    $checker->isInBrownoutWindow('test', $sunsetDate),
                    \sprintf('Expected outside window at end (hour=%d, duration=%d)', $hour, $duration),
                );
            });
    }

    public function testActivePhaseIsSmallestStartsBeforeStillActive(): void
    {
        $this
            ->forAll(
                Set::integers()->between(1, 10),
                Set::integers()->between(11, 20),
                Set::integers()->between(21, 30),
            )
            ->then(function (int $days1, int $days2, int $days3): void {
                $sunsetDate = $this->sunsetDate();

                // Phases sorted by startsBefore descending (largest first) as Strategy expects
                $phases = [
                    new Phase(\DateInterval::createFromDateString(\sprintf('%d days', $days3)), '0 * * * *', 30),
                    new Phase(\DateInterval::createFromDateString(\sprintf('%d days', $days2)), '0 * * * *', 30),
                    new Phase(\DateInterval::createFromDateString(\sprintf('%d days', $days1)), '0 * * * *', 30),
                ];
                $strategy = new Strategy($phases);

                // Set "now" to days2 days before sunset + 1 hour (inside cron window)
                // This means phase3 (days3) and phase2 (days2) are both active,
                // but phase2 should win because it has smaller startsBefore
                $activationDate = $sunsetDate->sub(\DateInterval::createFromDateString(\sprintf('%d days', $days2)));
                $now = $activationDate->format('Y-m-d') . ' 00:05:00';

                $checker = $this->createChecker(['test' => $strategy], $now);

                // Phase2 (middle) is active, so brownout should be triggered
                // (we're at 00:05 which is inside [00:00, 00:30))
                $this->assertTrue($checker->isInBrownoutWindow('test', $sunsetDate));
            });
    }

    public function testPhaseActivationAtExactBoundary(): void
    {
        // Sunset = 2025-01-01, phase startsBefore = 30 days -> activation = 2024-12-02 00:00:00
        // Set clock to exactly 2024-12-02 00:00:00 (the activation moment)
        // Cron "0 * * * *" (every hour), duration 15 -> 00:00 is inside [00:00, 00:15)
        // This kills the >= to > mutant on line 56: with >, $now == $activationDate would be false
        $strategy = new Strategy([
            new Phase(\DateInterval::createFromDateString('30 days'), '0 * * * *', 15),
        ]);
        $checker = $this->createChecker(['test' => $strategy], '2024-12-02 00:00:00');

        self::assertTrue($checker->isInBrownoutWindow('test', $this->sunsetDate()));
    }

    public function testUnknownStrategyAlwaysThrows(): void
    {
        $this
            ->forAll(Set::strings()->atLeast(1))
            ->then(function (string $strategyName): void {
                $checker = $this->createChecker([], '2024-12-20 10:00:00');

                $this->expectException(\InvalidArgumentException::class);
                $checker->isInBrownoutWindow($strategyName, $this->sunsetDate());
            });
    }

    public function testPercentagePhaseRejectsWhenRandomBelowThreshold(): void
    {
        $strategy = new Strategy([
            new PercentagePhase(\DateInterval::createFromDateString('30 days'), 50),
        ]);
        // fixedRandom=25 <= 50 -> should reject
        $checker = $this->createDeterministicChecker(['test' => $strategy], '2024-12-10 10:00:00', 25);

        self::assertTrue($checker->isInBrownoutWindow('test', $this->sunsetDate()));
    }

    public function testPercentagePhaseAllowsWhenRandomAboveThreshold(): void
    {
        $strategy = new Strategy([
            new PercentagePhase(\DateInterval::createFromDateString('30 days'), 50),
        ]);
        // fixedRandom=75 > 50 -> should allow
        $checker = $this->createDeterministicChecker(['test' => $strategy], '2024-12-10 10:00:00', 75);

        self::assertFalse($checker->isInBrownoutWindow('test', $this->sunsetDate()));
    }

    public function testPercentagePhaseAtExactThreshold(): void
    {
        $strategy = new Strategy([
            new PercentagePhase(\DateInterval::createFromDateString('30 days'), 50),
        ]);
        // fixedRandom=50 <= 50 -> should reject
        $checker = $this->createDeterministicChecker(['test' => $strategy], '2024-12-10 10:00:00', 50);

        self::assertTrue($checker->isInBrownoutWindow('test', $this->sunsetDate()));
    }

    public function testPercentagePhaseNotActiveBeforeStartsBefore(): void
    {
        $strategy = new Strategy([
            new PercentagePhase(\DateInterval::createFromDateString('30 days'), 100),
        ]);
        // Too early: more than 30 days before sunset
        $checker = $this->createDeterministicChecker(['test' => $strategy], '2024-10-01 10:00:00', 1);

        self::assertFalse($checker->isInBrownoutWindow('test', $this->sunsetDate()));
    }

    public function testPercentagePhaseFullReject(): void
    {
        $strategy = new Strategy([
            new PercentagePhase(\DateInterval::createFromDateString('30 days'), 100),
        ]);
        // 100% reject rate with any random value should always return true
        $checker = $this->createDeterministicChecker(['test' => $strategy], '2024-12-10 10:00:00', 100);

        self::assertTrue($checker->isInBrownoutWindow('test', $this->sunsetDate()));
    }

    public function testPercentagePhaseMinimalRejectAllows(): void
    {
        $strategy = new Strategy([
            new PercentagePhase(\DateInterval::createFromDateString('30 days'), 1),
        ]);
        // 1% reject rate, random=2 > 1 -> should allow
        $checker = $this->createDeterministicChecker(['test' => $strategy], '2024-12-10 10:00:00', 2);

        self::assertFalse($checker->isInBrownoutWindow('test', $this->sunsetDate()));
    }

    public function testPercentagePhaseMinimalRejectRejects(): void
    {
        $strategy = new Strategy([
            new PercentagePhase(\DateInterval::createFromDateString('30 days'), 1),
        ]);
        // 1% reject rate, random=1 <= 1 -> should reject
        $checker = $this->createDeterministicChecker(['test' => $strategy], '2024-12-10 10:00:00', 1);

        self::assertTrue($checker->isInBrownoutWindow('test', $this->sunsetDate()));
    }

    public function testMixedCronAndPercentagePhases(): void
    {
        // Strategy with cron phase at 30 days, percentage phase at 7 days
        $strategy = new Strategy([
            new Phase(\DateInterval::createFromDateString('30 days'), '0 10 * * 1', 15),
            new PercentagePhase(\DateInterval::createFromDateString('7 days'), 50),
        ]);

        // 7 days before sunset -> percentage phase is active, random=25 <= 50 -> reject
        $checker = $this->createDeterministicChecker(['test' => $strategy], '2024-12-26 15:00:00', 25);

        self::assertTrue($checker->isInBrownoutWindow('test', $this->sunsetDate()));
    }

    public function testMixedPhasesUseCronWhenPercentageNotYetActive(): void
    {
        // Strategy with cron phase at 30 days, percentage phase at 7 days
        $strategy = new Strategy([
            new Phase(\DateInterval::createFromDateString('30 days'), '0 * * * *', 15),
            new PercentagePhase(\DateInterval::createFromDateString('7 days'), 50),
        ]);

        // 20 days before sunset -> only cron phase is active
        // Clock: 2024-12-12 10:05 -> inside cron window [10:00, 10:15)
        $checker = $this->createChecker(['test' => $strategy], '2024-12-12 10:05:00');

        self::assertTrue($checker->isInBrownoutWindow('test', $this->sunsetDate()));
    }

    public function testPercentagePhaseRejectRateBoundaries(): void
    {
        $this
            ->forAll(
                Set::integers()->between(1, 100),
            )
            ->then(function (int $percentage): void {
                $strategy = new Strategy([
                    new PercentagePhase(\DateInterval::createFromDateString('30 days'), $percentage),
                ]);

                // When random = percentage, should reject (<=)
                $checker = $this->createDeterministicChecker(['test' => $strategy], '2024-12-10 10:00:00', $percentage);
                $this->assertTrue($checker->isInBrownoutWindow('test', $this->sunsetDate()));

                // When random = percentage + 1 (if <= 100), should allow (>)
                if ($percentage < 100) {
                    $checker = $this->createDeterministicChecker(['test' => $strategy], '2024-12-10 10:00:00', $percentage + 1);
                    $this->assertFalse($checker->isInBrownoutWindow('test', $this->sunsetDate()));
                }
            });
    }

    public function testPercentagePhaseActivationAtExactBoundary(): void
    {
        // Sunset = 2025-01-01, phase startsBefore = 30 days -> activation = 2024-12-02 00:00:00
        // Set clock to exactly 2024-12-02 00:00:00 (the activation moment)
        $strategy = new Strategy([
            new PercentagePhase(\DateInterval::createFromDateString('30 days'), 100),
        ]);
        $checker = $this->createDeterministicChecker(['test' => $strategy], '2024-12-02 00:00:00', 1);

        self::assertTrue($checker->isInBrownoutWindow('test', $this->sunsetDate()));
    }

    private function createProgressiveStrategy(): Strategy
    {
        return new Strategy([
            new Phase(\DateInterval::createFromDateString('30 days'), '0 10 * * 1', 15),
            new Phase(\DateInterval::createFromDateString('14 days'), '0 */4 * * *', 30),
            new Phase(\DateInterval::createFromDateString('7 days'), '0 * * * *', 45),
        ]);
    }

    private function sunsetDate(): \DateTimeImmutable
    {
        return new \DateTimeImmutable(self::SUNSET, new \DateTimeZone('UTC'));
    }

    /**
     * @param array<string, Strategy> $strategies
     */
    private function createChecker(array $strategies, string $datetime): BrownoutChecker
    {
        return new BrownoutChecker($strategies, $this->createClock($datetime));
    }

    /**
     * @param array<string, Strategy> $strategies
     */
    private function createDeterministicChecker(array $strategies, string $datetime, int $fixedRandom): BrownoutChecker
    {
        $testCase = $this;

        return new class($strategies, $this->createClock($datetime), $fixedRandom, $testCase) extends BrownoutChecker {
            public function __construct(
                array $namedStrategies,
                ?ClockInterface $clock,
                private readonly int $fixedRandom,
                private readonly TestCase $testCase,
            ) {
                parent::__construct($namedStrategies, $clock);
            }

            protected function randomInt(int $min, int $max): int
            {
                $this->testCase::assertSame(1, $min, 'randomInt min must be 1');
                $this->testCase::assertSame(100, $max, 'randomInt max must be 100');

                return $this->fixedRandom;
            }
        };
    }

    private function createClock(string $datetime): ClockInterface
    {
        return new class($datetime) implements ClockInterface {
            private \DateTimeImmutable $now;

            public function __construct(string $datetime)
            {
                $this->now = new \DateTimeImmutable($datetime, new \DateTimeZone('UTC'));
            }

            public function now(): \DateTimeImmutable
            {
                return $this->now;
            }
        };
    }
}

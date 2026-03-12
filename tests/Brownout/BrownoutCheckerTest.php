<?php

declare(strict_types=1);

namespace Tiime\ApiDeprecationBundle\Tests\Brownout;

use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use Tiime\ApiDeprecationBundle\Brownout\BrownoutChecker;
use Tiime\ApiDeprecationBundle\Brownout\Phase;
use Tiime\ApiDeprecationBundle\Brownout\Strategy;

final class BrownoutCheckerTest extends TestCase
{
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

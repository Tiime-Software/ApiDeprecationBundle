<?php

declare(strict_types=1);

namespace Tiime\ApiDeprecationBundle\Brownout;

use Cron\CronExpression;
use Psr\Clock\ClockInterface;

class BrownoutChecker
{
    /**
     * @param array<string, Strategy> $namedStrategies
     */
    public function __construct(
        private readonly array $namedStrategies,
        private readonly ?ClockInterface $clock = null,
    ) {
    }

    public function isInBrownoutWindow(string $strategyName, \DateTimeImmutable $sunsetDate): bool
    {
        if (!isset($this->namedStrategies[$strategyName])) {
            throw new \InvalidArgumentException(\sprintf('Unknown brownout strategy "%s".', $strategyName));
        }

        $strategy = $this->namedStrategies[$strategyName];
        $activePhase = $this->resolveActivePhase($strategy, $sunsetDate);

        if ($activePhase === null) {
            return false;
        }

        if ($activePhase instanceof PercentagePhase) {
            return $this->randomInt(1, 100) <= $activePhase->rejectPercentage;
        }

        $now = $this->now();
        $cron = new CronExpression($activePhase->cron);

        if ($cron->isDue($now)) {
            $previousRun = $now;
        } else {
            $previousRun = \DateTimeImmutable::createFromMutable($cron->getPreviousRunDate($now));
        }

        $windowEnd = $previousRun->modify(\sprintf('+%d minutes', $activePhase->durationMinutes));

        return $now >= $previousRun && $now < $windowEnd;
    }

    protected function randomInt(int $min, int $max): int
    {
        return random_int($min, $max);
    }

    private function resolveActivePhase(Strategy $strategy, \DateTimeImmutable $sunsetDate): Phase|PercentagePhase|null
    {
        $now = $this->now();
        $activePhase = null;

        foreach ($strategy->phases as $phase) {
            $activationDate = $sunsetDate->sub($phase->startsBefore);

            if ($now >= $activationDate) {
                $activePhase = $phase;
            }
        }

        return $activePhase;
    }

    private function now(): \DateTimeImmutable
    {
        if ($this->clock !== null) {
            return $this->clock->now();
        }

        return new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    }
}

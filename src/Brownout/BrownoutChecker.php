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
        return $this->getBrownoutWindowEnd($strategyName, $sunsetDate) !== null;
    }

    public function getBrownoutWindowEnd(string $strategyName, \DateTimeImmutable $sunsetDate): ?\DateTimeImmutable
    {
        if (!isset($this->namedStrategies[$strategyName])) {
            throw new \InvalidArgumentException(\sprintf('Unknown brownout strategy "%s".', $strategyName));
        }

        $strategy = $this->namedStrategies[$strategyName];
        $activePhase = $this->resolveActivePhase($strategy, $sunsetDate);

        if ($activePhase === null) {
            return null;
        }

        $now = $this->now();
        $cron = new CronExpression($activePhase->cron);

        if ($cron->isDue($now)) {
            $previousRun = $now;
        } else {
            $previousRun = \DateTimeImmutable::createFromMutable($cron->getPreviousRunDate($now));
        }

        $windowEnd = $previousRun->modify(\sprintf('+%d minutes', $activePhase->durationMinutes));

        if ($now >= $previousRun && $now < $windowEnd) {
            return $windowEnd;
        }

        return null;
    }

    private function resolveActivePhase(Strategy $strategy, \DateTimeImmutable $sunsetDate): ?Phase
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

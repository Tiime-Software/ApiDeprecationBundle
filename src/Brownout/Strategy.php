<?php

declare(strict_types=1);

namespace Tiime\ApiDeprecationBundle\Brownout;

final class Strategy
{
    /**
     * @param list<Phase|PercentagePhase> $phases Sorted by startsBefore descending (largest interval first)
     */
    public function __construct(
        public readonly array $phases,
    ) {
    }
}

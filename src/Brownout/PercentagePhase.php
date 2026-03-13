<?php

declare(strict_types=1);

namespace Tiime\ApiDeprecationBundle\Brownout;

final class PercentagePhase
{
    public function __construct(
        public readonly \DateInterval $startsBefore,
        public readonly int $rejectPercentage,
    ) {
    }
}

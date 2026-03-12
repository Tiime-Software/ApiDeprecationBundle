<?php

declare(strict_types=1);

namespace Tiime\ApiDeprecationBundle\Brownout;

final class Phase
{
    public function __construct(
        public readonly \DateInterval $startsBefore,
        public readonly string $cron,
        public readonly int $durationMinutes,
    ) {
    }
}

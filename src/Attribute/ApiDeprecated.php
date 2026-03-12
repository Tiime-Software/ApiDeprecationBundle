<?php

declare(strict_types=1);

namespace Tiime\ApiDeprecationBundle\Attribute;

#[\Attribute(\Attribute::TARGET_CLASS | \Attribute::TARGET_METHOD)]
final class ApiDeprecated
{
    public readonly ?\DateTimeImmutable $parsedSince;
    public readonly ?\DateTimeImmutable $parsedSunset;

    /**
     * @param string|null $since   ISO 8601 date when the endpoint was deprecated (e.g. '2024-06-01')
     * @param string|null $sunset  ISO 8601 date when the endpoint will be removed (e.g. '2025-01-01')
     * @param string|null $link    URL to deprecation documentation (RFC 9745 Section 3)
     * @param string|null $brownout Named brownout strategy (e.g. 'progressive', 'weekly')
     */
    public function __construct(
        public readonly ?string $since = null,
        public readonly ?string $sunset = null,
        public readonly ?string $link = null,
        public readonly ?string $brownout = null,
    ) {
        $this->parsedSince = $since !== null ? new \DateTimeImmutable($since) : null;
        $this->parsedSunset = $sunset !== null ? new \DateTimeImmutable($sunset) : null;
    }
}

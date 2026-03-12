<?php

declare(strict_types=1);

namespace Tiime\ApiDeprecationBundle\Header;

final class HeaderBuilder
{
    /**
     * Deprecation header value per RFC 9745.
     */
    public function buildDeprecationHeader(\DateTimeInterface $date): string
    {
        return '@' . $date->getTimestamp();
    }

    /**
     * Sunset header value per RFC 8594 (HTTP-date format, RFC 7231).
     */
    public function buildSunsetHeader(\DateTimeInterface $date): string
    {
        return \DateTimeImmutable::createFromInterface($date)
            ->setTimezone(new \DateTimeZone('UTC'))
            ->format('D, d M Y H:i:s \G\M\T');
    }

    /**
     * Link header value per RFC 9745 Section 3.
     */
    public function buildLinkHeader(string $url): string
    {
        return \sprintf('<%s>; rel="deprecation"; type="text/html"', $url);
    }
}

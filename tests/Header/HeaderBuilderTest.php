<?php

declare(strict_types=1);

namespace Tiime\ApiDeprecationBundle\Tests\Header;

use PHPUnit\Framework\TestCase;
use Tiime\ApiDeprecationBundle\Header\HeaderBuilder;

final class HeaderBuilderTest extends TestCase
{
    private HeaderBuilder $builder;

    protected function setUp(): void
    {
        $this->builder = new HeaderBuilder();
    }

    public function testDeprecationHeader(): void
    {
        $date = new \DateTimeImmutable('2024-06-01T00:00:00Z');

        self::assertSame('@1717200000', $this->builder->buildDeprecationHeader($date));
    }

    public function testSunsetHeader(): void
    {
        $date = new \DateTimeImmutable('2024-12-31T23:59:59Z');

        self::assertSame('Tue, 31 Dec 2024 23:59:59 GMT', $this->builder->buildSunsetHeader($date));
    }

    public function testSunsetHeaderConvertsToUtc(): void
    {
        $date = new \DateTimeImmutable('2025-01-01T01:00:00+02:00');

        self::assertSame('Tue, 31 Dec 2024 23:00:00 GMT', $this->builder->buildSunsetHeader($date));
    }

    public function testLinkHeader(): void
    {
        self::assertSame(
            '<https://docs.example.com/api/v1/users-deprecation>; rel="deprecation"; type="text/html"',
            $this->builder->buildLinkHeader('https://docs.example.com/api/v1/users-deprecation'),
        );
    }
}

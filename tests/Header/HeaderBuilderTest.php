<?php

declare(strict_types=1);

namespace Tiime\ApiDeprecationBundle\Tests\Header;

use Innmind\BlackBox\PHPUnit\BlackBox;
use Innmind\BlackBox\Set;
use PHPUnit\Framework\TestCase;
use Tiime\ApiDeprecationBundle\Header\HeaderBuilder;

final class HeaderBuilderTest extends TestCase
{
    use BlackBox;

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

    public function testDeprecationHeaderAlwaysMatchesRfcFormat(): void
    {
        $this
            ->forAll(Set::integers()->between(0, 2_147_483_647))
            ->then(function (int $timestamp): void {
                $date = (new \DateTimeImmutable())->setTimestamp($timestamp);
                $header = $this->builder->buildDeprecationHeader($date);

                $this->assertMatchesRegularExpression('/^@\d+$/', $header);
                $this->assertSame('@' . $timestamp, $header);
            });
    }

    public function testSunsetHeaderAlwaysUtcRfc7231(): void
    {
        $timezones = [
            'UTC', 'Europe/Paris', 'America/New_York', 'Asia/Tokyo',
            'Australia/Sydney', 'Pacific/Auckland', 'America/Los_Angeles',
            'Europe/London', 'Asia/Kolkata', 'Africa/Cairo',
        ];

        $this
            ->forAll(
                Set::integers()->between(0, 2_147_483_647),
                Set::of(...$timezones),
            )
            ->then(function (int $timestamp, string $timezone): void {
                $date = (new \DateTimeImmutable())
                    ->setTimestamp($timestamp)
                    ->setTimezone(new \DateTimeZone($timezone));

                $header = $this->builder->buildSunsetHeader($date);

                $this->assertStringEndsWith('GMT', $header);

                $parsed = \DateTimeImmutable::createFromFormat(
                    'D, d M Y H:i:s \G\M\T',
                    $header,
                    new \DateTimeZone('UTC'),
                );
                $this->assertInstanceOf(\DateTimeImmutable::class, $parsed);

                // Roundtrip: parsed header timestamp matches input timestamp
                $this->assertSame($timestamp, $parsed->getTimestamp());
            });
    }

    public function testLinkHeaderPreservesUrl(): void
    {
        $this
            ->forAll(Set::strings()->atLeast(1))
            ->then(function (string $url): void {
                $header = $this->builder->buildLinkHeader($url);

                $this->assertStringContainsString('; rel="deprecation"; type="text/html"', $header);
                $this->assertStringStartsWith('<' . $url . '>', $header);
            });
    }
}

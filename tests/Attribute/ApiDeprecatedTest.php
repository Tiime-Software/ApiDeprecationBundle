<?php

declare(strict_types=1);

namespace Tiime\ApiDeprecationBundle\Tests\Attribute;

use Innmind\BlackBox\PHPUnit\BlackBox;
use Innmind\BlackBox\Set;
use PHPUnit\Framework\TestCase;
use Tiime\ApiDeprecationBundle\Attribute\ApiDeprecated;

final class ApiDeprecatedTest extends TestCase
{
    use BlackBox;

    public function testDefaults(): void
    {
        $attr = new ApiDeprecated();

        self::assertNull($attr->since);
        self::assertNull($attr->sunset);
        self::assertNull($attr->link);
        self::assertNull($attr->brownout);
        self::assertNull($attr->parsedSince);
        self::assertNull($attr->parsedSunset);
    }

    public function testWithAllParameters(): void
    {
        $attr = new ApiDeprecated(
            since: '2024-06-01',
            sunset: '2025-01-01',
            link: 'https://docs.example.com/api/v1/users-deprecation',
            brownout: 'progressive',
        );

        self::assertSame('2024-06-01', $attr->since);
        self::assertSame('2025-01-01', $attr->sunset);
        self::assertSame('https://docs.example.com/api/v1/users-deprecation', $attr->link);
        self::assertSame('progressive', $attr->brownout);

        self::assertInstanceOf(\DateTimeImmutable::class, $attr->parsedSince);
        self::assertSame('2024-06-01', $attr->parsedSince->format('Y-m-d'));

        self::assertInstanceOf(\DateTimeImmutable::class, $attr->parsedSunset);
        self::assertSame('2025-01-01', $attr->parsedSunset->format('Y-m-d'));
    }

    public function testInvalidDateThrows(): void
    {
        $this->expectException(\DateMalformedStringException::class);

        new ApiDeprecated(since: 'not-a-date');
    }

    public function testDateRoundtrip(): void
    {
        $this
            ->forAll(Set::integers()->between(0, 2_147_483_647))
            ->then(function (int $timestamp): void {
                $date = (new \DateTimeImmutable())->setTimestamp($timestamp);
                $isoDate = $date->format('Y-m-d');

                $attr = new ApiDeprecated(since: $isoDate);

                $this->assertInstanceOf(\DateTimeImmutable::class, $attr->parsedSince);
                $this->assertSame($isoDate, $attr->parsedSince->format('Y-m-d'));
            });
    }
}

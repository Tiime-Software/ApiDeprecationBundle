<?php

declare(strict_types=1);

namespace Tiime\ApiDeprecationBundle\Tests\Attribute;

use PHPUnit\Framework\TestCase;
use Tiime\ApiDeprecationBundle\Attribute\ApiDeprecated;
use Tiime\ApiDeprecationBundle\Attribute\ApiDeprecatedResolver;

#[ApiDeprecated(since: '2024-01-01')]
class ClassWithDeprecation
{
    public function inheritedMethod(): void {}

    #[ApiDeprecated(since: '2024-06-01', sunset: '2025-01-01')]
    public function overriddenMethod(): void {}
}

class ClassWithoutDeprecation
{
    public function plainMethod(): void {}

    #[ApiDeprecated(since: '2024-06-01')]
    public function deprecatedMethod(): void {}
}

final class ApiDeprecatedResolverTest extends TestCase
{
    public function testResolveFromMethod(): void
    {
        $reflection = new \ReflectionMethod(ClassWithoutDeprecation::class, 'deprecatedMethod');
        $attribute = ApiDeprecatedResolver::resolve($reflection);

        self::assertNotNull($attribute);
        self::assertSame('2024-06-01', $attribute->since);
    }

    public function testResolveFromClass(): void
    {
        $reflection = new \ReflectionMethod(ClassWithDeprecation::class, 'inheritedMethod');
        $attribute = ApiDeprecatedResolver::resolve($reflection);

        self::assertNotNull($attribute);
        self::assertSame('2024-01-01', $attribute->since);
    }

    public function testMethodOverridesClass(): void
    {
        $reflection = new \ReflectionMethod(ClassWithDeprecation::class, 'overriddenMethod');
        $attribute = ApiDeprecatedResolver::resolve($reflection);

        self::assertNotNull($attribute);
        self::assertSame('2024-06-01', $attribute->since);
        self::assertSame('2025-01-01', $attribute->sunset);
    }

    public function testReturnsNullWhenNoAttribute(): void
    {
        $reflection = new \ReflectionMethod(ClassWithoutDeprecation::class, 'plainMethod');
        $attribute = ApiDeprecatedResolver::resolve($reflection);

        self::assertNull($attribute);
    }
}

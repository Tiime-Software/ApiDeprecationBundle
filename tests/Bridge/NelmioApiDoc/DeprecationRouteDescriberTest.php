<?php

declare(strict_types=1);

namespace Tiime\ApiDeprecationBundle\Tests\Bridge\NelmioApiDoc;

use Nelmio\ApiDocBundle\OpenApiPhp\Util;
use OpenApi\Annotations\OpenApi;
use OpenApi\Context;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Routing\Route;
use Tiime\ApiDeprecationBundle\Attribute\ApiDeprecated;
use Tiime\ApiDeprecationBundle\Bridge\NelmioApiDoc\DeprecationRouteDescriber;

#[ApiDeprecated(since: '2024-01-01')]
class ClassLevelDeprecatedController
{
    public function list(): void {}
}

class MethodLevelController
{
    #[ApiDeprecated(since: '2024-06-01', sunset: '2025-01-01', link: 'https://docs.example.com/migration')]
    public function deprecatedAction(): void {}

    #[ApiDeprecated(since: '2024-06-01')]
    public function sinceOnlyAction(): void {}

    public function notDeprecatedAction(): void {}
}

#[ApiDeprecated(since: '2024-01-01')]
class ClassWithMethodOverrideController
{
    #[ApiDeprecated(since: '2024-06-01', sunset: '2025-06-01')]
    public function overriddenAction(): void {}
}

final class DeprecationRouteDescriberTest extends TestCase
{
    private DeprecationRouteDescriber $describer;

    protected function setUp(): void
    {
        $this->describer = new DeprecationRouteDescriber();
    }

    public function testFullDeprecationMetadata(): void
    {
        $api = $this->createOpenApi();
        $route = new Route('/api/users', methods: ['GET']);
        $reflection = new \ReflectionMethod(MethodLevelController::class, 'deprecatedAction');

        $this->describer->describe($api, $route, $reflection);

        $operation = Util::getOperation(Util::getPath($api, '/api/users'), 'get');

        self::assertTrue($operation->deprecated);
        self::assertStringContainsString('Deprecated since: 2024-06-01', $operation->description);
        self::assertStringContainsString('Sunset date: 2025-01-01', $operation->description);
        self::assertStringContainsString('Migration guide: https://docs.example.com/migration', $operation->description);
    }

    public function testSinceOnly(): void
    {
        $api = $this->createOpenApi();
        $route = new Route('/api/items', methods: ['POST']);
        $reflection = new \ReflectionMethod(MethodLevelController::class, 'sinceOnlyAction');

        $this->describer->describe($api, $route, $reflection);

        $operation = Util::getOperation(Util::getPath($api, '/api/items'), 'post');

        self::assertTrue($operation->deprecated);
        self::assertStringContainsString('Deprecated since: 2024-06-01', $operation->description);
        self::assertStringNotContainsString('Sunset date', $operation->description);
        self::assertStringNotContainsString('Migration guide', $operation->description);
    }

    public function testNoAttribute(): void
    {
        $api = $this->createOpenApi();
        $route = new Route('/api/healthy', methods: ['GET']);
        $reflection = new \ReflectionMethod(MethodLevelController::class, 'notDeprecatedAction');

        $this->describer->describe($api, $route, $reflection);

        $path = Util::getPath($api, '/api/healthy');
        $operation = Util::getOperation($path, 'get');

        // Operation should not be marked as deprecated
        self::assertNotTrue($operation->deprecated);
    }

    public function testClassLevelAttribute(): void
    {
        $api = $this->createOpenApi();
        $route = new Route('/api/legacy', methods: ['GET']);
        $reflection = new \ReflectionMethod(ClassLevelDeprecatedController::class, 'list');

        $this->describer->describe($api, $route, $reflection);

        $operation = Util::getOperation(Util::getPath($api, '/api/legacy'), 'get');

        self::assertTrue($operation->deprecated);
        self::assertStringContainsString('Deprecated since: 2024-01-01', $operation->description);
    }

    public function testMethodOverridesClassAttribute(): void
    {
        $api = $this->createOpenApi();
        $route = new Route('/api/override', methods: ['GET']);
        $reflection = new \ReflectionMethod(ClassWithMethodOverrideController::class, 'overriddenAction');

        $this->describer->describe($api, $route, $reflection);

        $operation = Util::getOperation(Util::getPath($api, '/api/override'), 'get');

        self::assertTrue($operation->deprecated);
        self::assertStringContainsString('Deprecated since: 2024-06-01', $operation->description);
        self::assertStringContainsString('Sunset date: 2025-06-01', $operation->description);
    }

    public function testOnlySpecifiedMethodsAreDeprecated(): void
    {
        $api = $this->createOpenApi();
        $route = new Route('/api/users', methods: ['GET']);
        $reflection = new \ReflectionMethod(MethodLevelController::class, 'deprecatedAction');

        $this->describer->describe($api, $route, $reflection);

        $pathItem = Util::getPath($api, '/api/users');

        // GET should be deprecated
        $getOp = Util::getOperation($pathItem, 'get');
        self::assertTrue($getOp->deprecated);

        // POST should NOT be marked deprecated (it was not in route methods)
        $postOp = Util::getOperation($pathItem, 'post');
        self::assertNotTrue($postOp->deprecated);
    }

    public function testFreshOperationDescriptionIsSetExactly(): void
    {
        $api = $this->createOpenApi();
        $route = new Route('/api/items', methods: ['GET']);
        $reflection = new \ReflectionMethod(MethodLevelController::class, 'sinceOnlyAction');

        $this->describer->describe($api, $route, $reflection);

        $operation = Util::getOperation(Util::getPath($api, '/api/items'), 'get');

        // Description should be exactly the notice, no "\n\n" prefix
        self::assertSame('Deprecated since: 2024-06-01', $operation->description);
    }

    public function testAppendsToExistingDescription(): void
    {
        $api = $this->createOpenApi();
        $route = new Route('/api/documented', methods: ['GET']);
        $reflection = new \ReflectionMethod(MethodLevelController::class, 'sinceOnlyAction');

        // Pre-populate the operation with a description
        $operation = Util::getOperation(Util::getPath($api, '/api/documented'), 'get');
        $operation->description = 'Returns a list of items.';

        $this->describer->describe($api, $route, $reflection);

        self::assertSame("Returns a list of items.\n\nDeprecated since: 2024-06-01", $operation->description);
    }

    private function createOpenApi(): OpenApi
    {
        return new OpenApi(['_context' => new Context()]);
    }
}

<?php

declare(strict_types=1);

namespace Tiime\ApiDeprecationBundle\Bridge\NelmioApiDoc;

use Nelmio\ApiDocBundle\OpenApiPhp\Util;
use Nelmio\ApiDocBundle\RouteDescriber\RouteDescriberInterface;
use OpenApi\Annotations\OpenApi;
use OpenApi\Generator;
use Symfony\Component\Routing\Route;
use Tiime\ApiDeprecationBundle\Attribute\ApiDeprecatedResolver;

final class DeprecationRouteDescriber implements RouteDescriberInterface
{
    public function describe(OpenApi $api, Route $route, \ReflectionMethod $reflectionMethod): void
    {
        $attribute = ApiDeprecatedResolver::resolve($reflectionMethod);

        if ($attribute === null) {
            return;
        }

        $deprecationNotice = $this->buildDeprecationNotice($attribute->since, $attribute->sunset, $attribute->link);
        $pathItem = Util::getPath($api, $route->getPath());
        $methods = $route->getMethods() !== [] ? array_map('strtolower', $route->getMethods()) : Util::OPERATIONS;

        foreach ($methods as $method) {
            if (!\in_array($method, Util::OPERATIONS, true)) {
                continue;
            }

            $operation = Util::getOperation($pathItem, $method);
            $operation->deprecated = true;

            if ($deprecationNotice === '') {
                continue;
            }

            if ($operation->description !== Generator::UNDEFINED && $operation->description !== '') {
                $operation->description .= "\n\n" . $deprecationNotice;
            } else {
                $operation->description = $deprecationNotice;
            }
        }
    }

    private function buildDeprecationNotice(?string $since, ?string $sunset, ?string $link): string
    {
        $lines = [];

        if ($since !== null) {
            $lines[] = \sprintf('Deprecated since: %s', $since);
        }

        if ($sunset !== null) {
            $lines[] = \sprintf('Sunset date: %s — this endpoint will be removed after this date.', $sunset);
        }

        if ($link !== null) {
            $lines[] = \sprintf('Migration guide: %s', $link);
        }

        return implode("\n", $lines);
    }
}

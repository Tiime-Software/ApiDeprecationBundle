<?php

declare(strict_types=1);

namespace Tiime\ApiDeprecationBundle\Attribute;

final class ApiDeprecatedResolver
{
    public static function resolve(\ReflectionMethod $reflectionMethod): ?ApiDeprecated
    {
        $methodAttributes = $reflectionMethod->getAttributes(ApiDeprecated::class);
        if ($methodAttributes !== []) {
            return $methodAttributes[0]->newInstance();
        }

        $classReflection = $reflectionMethod->getDeclaringClass();
        $classAttributes = $classReflection->getAttributes(ApiDeprecated::class);
        if ($classAttributes !== []) {
            return $classAttributes[0]->newInstance();
        }

        return null;
    }
}

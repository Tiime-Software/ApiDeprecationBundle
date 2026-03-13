<?php

declare(strict_types=1);

namespace Tiime\ApiDeprecationBundle\Event;

use Symfony\Component\HttpFoundation\Response;
use Tiime\ApiDeprecationBundle\Attribute\ApiDeprecated;

abstract class ApiDeprecationEvent
{
    private ?Response $response = null;

    /**
     * @param array<string, string> $headers
     */
    public function __construct(
        public readonly ApiDeprecated $attribute,
        public readonly array $headers,
    ) {
    }

    public function getResponse(): ?Response
    {
        return $this->response;
    }

    public function setResponse(Response $response): void
    {
        $this->response = $response;
    }
}

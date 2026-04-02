<?php

declare(strict_types=1);

namespace Tiime\ApiDeprecationBundle\Bridge\HttpClient;

use Symfony\Component\HttpClient\AsyncDecoratorTrait;
use Symfony\Component\HttpClient\Response\AsyncContext;
use Symfony\Component\HttpClient\Response\AsyncResponse;
use Symfony\Contracts\HttpClient\ChunkInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

final class DeprecationDetectorClient implements HttpClientInterface
{
    use AsyncDecoratorTrait;

    /**
     * @param array<string, mixed> $options
     */
    public function request(string $method, string $url, array $options = []): ResponseInterface
    {
        return new AsyncResponse($this->client, $method, $url, $options, function (ChunkInterface $chunk, AsyncContext $context) use ($method, $url): \Generator {
            if ($chunk->isFirst()) {
                /** @var array<string, list<string>> $headers */
                $headers = $context->getHeaders();
                $this->checkDeprecationHeaders($method, $url, $headers);
            }

            yield $chunk;
        });
    }

    /**
     * @param array<string, list<string>> $headers
     */
    private function checkDeprecationHeaders(string $method, string $url, array $headers): void
    {
        $deprecation = $headers['deprecation'][0] ?? null;
        $sunset = $headers['sunset'][0] ?? null;
        $link = $this->findDeprecationLink($headers['link'] ?? []);

        if ($deprecation === null && $sunset === null && $link === null) {
            return;
        }

        $parts = [\sprintf('%s %s is deprecated.', $method, $url)];

        if ($deprecation !== null) {
            $parts[] = \sprintf('Deprecated since: %s.', $deprecation);
        }

        if ($sunset !== null) {
            $parts[] = \sprintf('Sunset: %s.', $sunset);
        }

        if ($link !== null) {
            $parts[] = \sprintf('Link: %s.', $link);
        }

        trigger_deprecation('tiime/api-deprecation-bundle', '', implode(' ', $parts));
    }

    /**
     * @param list<string> $linkHeaders
     */
    private function findDeprecationLink(array $linkHeaders): ?string
    {
        foreach ($linkHeaders as $link) {
            if (str_contains($link, 'rel="deprecation"')) {
                return $link;
            }
        }

        return null;
    }
}

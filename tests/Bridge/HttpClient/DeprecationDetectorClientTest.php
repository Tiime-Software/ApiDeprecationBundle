<?php

declare(strict_types=1);

namespace Tiime\ApiDeprecationBundle\Tests\Bridge\HttpClient;

use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Tiime\ApiDeprecationBundle\Bridge\HttpClient\DeprecationDetectorClient;

final class DeprecationDetectorClientTest extends TestCase
{
    public function testTriggersDeprecationOnDeprecationHeader(): void
    {
        $client = new DeprecationDetectorClient(new MockHttpClient(new MockResponse('', [
            'response_headers' => ['Deprecation' => '@1718236800'],
        ])));

        $deprecation = $this->catchDeprecation(fn () => $client->request('GET', 'https://api.example.com/users')->getHeaders());

        self::assertNotNull($deprecation);
        self::assertStringContainsString('GET https://api.example.com/users is deprecated', $deprecation);
        self::assertStringContainsString('@1718236800', $deprecation);
    }

    public function testTriggersDeprecationOnSunsetHeader(): void
    {
        $client = new DeprecationDetectorClient(new MockHttpClient(new MockResponse('', [
            'response_headers' => ['Sunset' => 'Wed, 01 Jan 2025 00:00:00 GMT'],
        ])));

        $deprecation = $this->catchDeprecation(fn () => $client->request('POST', 'https://api.example.com/orders')->getHeaders());

        self::assertNotNull($deprecation);
        self::assertStringContainsString('POST https://api.example.com/orders is deprecated', $deprecation);
        self::assertStringContainsString('Wed, 01 Jan 2025 00:00:00 GMT', $deprecation);
    }

    public function testTriggersDeprecationOnLinkHeaderWithDeprecationRel(): void
    {
        $client = new DeprecationDetectorClient(new MockHttpClient(new MockResponse('', [
            'response_headers' => ['Link' => '</api/v2/users>; rel="deprecation"; type="text/html"'],
        ])));

        $deprecation = $this->catchDeprecation(fn () => $client->request('GET', 'https://api.example.com/users')->getHeaders());

        self::assertNotNull($deprecation);
        self::assertStringContainsString('rel="deprecation"', $deprecation);
    }

    public function testTriggersDeprecationWithAllHeaders(): void
    {
        $client = new DeprecationDetectorClient(new MockHttpClient(new MockResponse('', [
            'response_headers' => [
                'Deprecation' => '@1718236800',
                'Sunset' => 'Wed, 01 Jan 2025 00:00:00 GMT',
                'Link' => '</api/v2/users>; rel="deprecation"; type="text/html"',
            ],
        ])));

        $deprecation = $this->catchDeprecation(fn () => $client->request('GET', 'https://api.example.com/users')->getHeaders());

        self::assertNotNull($deprecation);
        self::assertStringContainsString('@1718236800', $deprecation);
        self::assertStringContainsString('Wed, 01 Jan 2025 00:00:00 GMT', $deprecation);
        self::assertStringContainsString('rel="deprecation"', $deprecation);
    }

    public function testDoesNotTriggerDeprecationWithoutHeaders(): void
    {
        $client = new DeprecationDetectorClient(new MockHttpClient(new MockResponse('', [
            'response_headers' => ['Content-Type' => 'application/json'],
        ])));

        $deprecation = $this->catchDeprecation(fn () => $client->request('GET', 'https://api.example.com/users')->getHeaders());

        self::assertNull($deprecation);
    }

    public function testDoesNotTriggerDeprecationOnLinkWithoutDeprecationRel(): void
    {
        $client = new DeprecationDetectorClient(new MockHttpClient(new MockResponse('', [
            'response_headers' => ['Link' => '</api/v2/users>; rel="next"'],
        ])));

        $deprecation = $this->catchDeprecation(fn () => $client->request('GET', 'https://api.example.com/users')->getHeaders());

        self::assertNull($deprecation);
    }

    private function catchDeprecation(callable $callback): ?string
    {
        $deprecation = null;

        set_error_handler(static function (int $errno, string $errstr) use (&$deprecation): bool {
            if ($errno === \E_USER_DEPRECATED) {
                $deprecation = $errstr;

                return true;
            }

            return false;
        });

        try {
            $callback();
        } finally {
            restore_error_handler();
        }

        return $deprecation;
    }
}

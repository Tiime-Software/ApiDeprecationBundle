<?php

declare(strict_types=1);

namespace Tiime\ApiDeprecationBundle\Tests\EventListener;

use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\Exception\GoneHttpException;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\KernelEvents;
use Tiime\ApiDeprecationBundle\Attribute\ApiDeprecated;
use Tiime\ApiDeprecationBundle\Brownout\BrownoutChecker;
use Tiime\ApiDeprecationBundle\EventListener\DeprecationHeaderListener;
use Tiime\ApiDeprecationBundle\Header\HeaderBuilder;

final class DeprecationHeaderListenerTest extends TestCase
{
    private HeaderBuilder $headerBuilder;

    protected function setUp(): void
    {
        $this->headerBuilder = new HeaderBuilder();
    }

    public function testSubscribedEvents(): void
    {
        $events = DeprecationHeaderListener::getSubscribedEvents();

        self::assertArrayHasKey(KernelEvents::CONTROLLER, $events);
        self::assertArrayHasKey(KernelEvents::RESPONSE, $events);
    }

    public function testHeadersAddedOnResponse(): void
    {
        $checker = $this->createBrownoutChecker(false);
        $listener = new DeprecationHeaderListener($this->headerBuilder, $checker, false);

        $controller = new #[ApiDeprecated(since: '2024-06-01', sunset: '2025-01-01', link: '/api/v2/users')] class {
            public function __invoke(): void {}
        };

        $request = new Request();
        $kernel = $this->createMock(HttpKernelInterface::class);

        $controllerEvent = new ControllerEvent($kernel, $controller, $request, HttpKernelInterface::MAIN_REQUEST);
        $listener->onKernelController($controllerEvent);

        $response = new Response('OK');
        $responseEvent = new ResponseEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, $response);
        $listener->onKernelResponse($responseEvent);

        self::assertTrue($response->headers->has('Deprecation'));
        self::assertTrue($response->headers->has('Sunset'));
        self::assertTrue($response->headers->has('Link'));
        self::assertStringStartsWith('@', $response->headers->get('Deprecation'));
        self::assertStringContainsString('GMT', $response->headers->get('Sunset'));
        self::assertStringContainsString('rel="deprecation"', $response->headers->get('Link'));
    }

    public function testBrownoutThrowsGoneException(): void
    {
        $checker = $this->createBrownoutChecker(true);
        $listener = new DeprecationHeaderListener($this->headerBuilder, $checker, false);

        $controller = new #[ApiDeprecated(since: '2024-06-01', sunset: '2030-01-01', brownout: 'progressive')] class {
            public function __invoke(): void {}
        };

        $request = new Request();
        $kernel = $this->createMock(HttpKernelInterface::class);
        $event = new ControllerEvent($kernel, $controller, $request, HttpKernelInterface::MAIN_REQUEST);

        $this->expectException(GoneHttpException::class);
        $this->expectExceptionMessage('brownout');

        $listener->onKernelController($event);
    }

    public function testBrownoutWithoutSunsetThrowsLogicException(): void
    {
        $checker = $this->createBrownoutChecker(false);
        $listener = new DeprecationHeaderListener($this->headerBuilder, $checker, false);

        $controller = new #[ApiDeprecated(since: '2024-06-01', brownout: 'progressive')] class {
            public function __invoke(): void {}
        };

        $request = new Request();
        $kernel = $this->createMock(HttpKernelInterface::class);
        $event = new ControllerEvent($kernel, $controller, $request, HttpKernelInterface::MAIN_REQUEST);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('requires a sunset date');

        $listener->onKernelController($event);
    }

    public function testNoAttributeDoesNothing(): void
    {
        $checker = $this->createBrownoutChecker(false);
        $listener = new DeprecationHeaderListener($this->headerBuilder, $checker, false);

        $controller = new class {
            public function __invoke(): void {}
        };

        $request = new Request();
        $kernel = $this->createMock(HttpKernelInterface::class);

        $controllerEvent = new ControllerEvent($kernel, $controller, $request, HttpKernelInterface::MAIN_REQUEST);
        $listener->onKernelController($controllerEvent);

        self::assertNull($request->attributes->get('_api_deprecated'));

        $response = new Response('OK');
        $responseEvent = new ResponseEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, $response);
        $listener->onKernelResponse($responseEvent);

        self::assertFalse($response->headers->has('Deprecation'));
        self::assertFalse($response->headers->has('Sunset'));
    }

    public function testSubRequestIsIgnored(): void
    {
        $checker = $this->createBrownoutChecker(false);
        $listener = new DeprecationHeaderListener($this->headerBuilder, $checker, false);

        $controller = new #[ApiDeprecated(since: '2024-06-01')] class {
            public function __invoke(): void {}
        };

        $request = new Request();
        $kernel = $this->createMock(HttpKernelInterface::class);
        $event = new ControllerEvent($kernel, $controller, $request, HttpKernelInterface::SUB_REQUEST);

        $listener->onKernelController($event);

        self::assertNull($request->attributes->get('_api_deprecated'));
    }

    public function testLinkHeaderAppendsToExisting(): void
    {
        $checker = $this->createBrownoutChecker(false);
        $listener = new DeprecationHeaderListener($this->headerBuilder, $checker, false);

        $attribute = new ApiDeprecated(link: '/api/v2/users');
        $request = new Request();
        $request->attributes->set('_api_deprecated', $attribute);

        $response = new Response('OK');
        $response->headers->set('Link', '</page/2>; rel="next"');

        $kernel = $this->createMock(HttpKernelInterface::class);
        $event = new ResponseEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, $response);

        $listener->onKernelResponse($event);

        self::assertStringContainsString('</page/2>; rel="next"', $response->headers->get('Link'));
        self::assertStringContainsString('</api/v2/users>; rel="deprecation"; type="text/html"', $response->headers->get('Link'));
    }

    public function testResponseOnSunsetThrows410(): void
    {
        $checker = $this->createBrownoutChecker(false);
        $listener = new DeprecationHeaderListener($this->headerBuilder, $checker, true);

        $controller = new #[ApiDeprecated(sunset: '2020-01-01')] class {
            public function __invoke(): void {}
        };

        $request = new Request();
        $kernel = $this->createMock(HttpKernelInterface::class);
        $event = new ControllerEvent($kernel, $controller, $request, HttpKernelInterface::MAIN_REQUEST);

        $this->expectException(GoneHttpException::class);
        $this->expectExceptionMessage('removed');

        $listener->onKernelController($event);
    }

    private function createBrownoutChecker(bool $inWindow): BrownoutChecker&\PHPUnit\Framework\MockObject\MockObject
    {
        $checker = $this->createMock(BrownoutChecker::class);
        $checker->method('isInBrownoutWindow')->willReturn($inWindow);

        return $checker;
    }
}

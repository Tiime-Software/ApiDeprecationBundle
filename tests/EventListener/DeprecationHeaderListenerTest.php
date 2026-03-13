<?php

declare(strict_types=1);

namespace Tiime\ApiDeprecationBundle\Tests\EventListener;

use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\Exception\GoneHttpException;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\KernelEvents;
use Tiime\ApiDeprecationBundle\Attribute\ApiDeprecated;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Tiime\ApiDeprecationBundle\Brownout\BrownoutChecker;
use Tiime\ApiDeprecationBundle\Event\ApiBrownoutEvent;
use Tiime\ApiDeprecationBundle\Event\ApiSunsetEvent;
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

    public function testGoneAfterSunsetThrows410(): void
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

    public function testSubscribedEventsStructure(): void
    {
        $events = DeprecationHeaderListener::getSubscribedEvents();

        self::assertSame(['onKernelResponse', -10], $events[KernelEvents::RESPONSE]);
    }

    public function testNoBrownoutWhenBrownoutAttributeIsNull(): void
    {
        // Brownout checker returns true, but attribute has no brownout strategy set.
        // The condition requires $attribute->brownout !== null, so no exception should be thrown.
        $checker = $this->createBrownoutChecker(true);
        $listener = new DeprecationHeaderListener($this->headerBuilder, $checker, false);

        $controller = new #[ApiDeprecated(sunset: '2030-01-01')] class {
            public function __invoke(): void {}
        };

        $request = new Request();
        $kernel = $this->createMock(HttpKernelInterface::class);
        $event = new ControllerEvent($kernel, $controller, $request, HttpKernelInterface::MAIN_REQUEST);

        $listener->onKernelController($event);

        self::assertInstanceOf(ApiDeprecated::class, $request->attributes->get('_api_deprecated'));
    }

    public function testLinkHeaderConcatenationFormat(): void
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

        self::assertSame(
            '</page/2>; rel="next", </api/v2/users>; rel="deprecation"; type="text/html"',
            $response->headers->get('Link'),
        );
    }

    public function testArrayControllerWithMethodAttribute(): void
    {
        $checker = $this->createBrownoutChecker(false);
        $listener = new DeprecationHeaderListener($this->headerBuilder, $checker, false);

        $controller = new ArrayControllerFixture();
        $request = new Request();
        $kernel = $this->createMock(HttpKernelInterface::class);

        $controllerEvent = new ControllerEvent($kernel, [$controller, 'deprecatedAction'], $request, HttpKernelInterface::MAIN_REQUEST);
        $listener->onKernelController($controllerEvent);

        self::assertInstanceOf(ApiDeprecated::class, $request->attributes->get('_api_deprecated'));

        $response = new Response('OK');
        $responseEvent = new ResponseEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, $response);
        $listener->onKernelResponse($responseEvent);

        self::assertTrue($response->headers->has('Deprecation'));
        self::assertTrue($response->headers->has('Sunset'));
        self::assertTrue($response->headers->has('Link'));
    }

    public function testArrayControllerWithClassAttribute(): void
    {
        $checker = $this->createBrownoutChecker(false);
        $listener = new DeprecationHeaderListener($this->headerBuilder, $checker, false);

        $controller = new ArrayControllerClassAttributeFixture();
        $request = new Request();
        $kernel = $this->createMock(HttpKernelInterface::class);

        $controllerEvent = new ControllerEvent($kernel, [$controller, 'someAction'], $request, HttpKernelInterface::MAIN_REQUEST);
        $listener->onKernelController($controllerEvent);

        self::assertInstanceOf(ApiDeprecated::class, $request->attributes->get('_api_deprecated'));

        $response = new Response('OK');
        $responseEvent = new ResponseEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, $response);
        $listener->onKernelResponse($responseEvent);

        self::assertTrue($response->headers->has('Deprecation'));
        self::assertTrue($response->headers->has('Sunset'));
    }

    public function testArrayControllerWithoutAttributeDoesNothing(): void
    {
        $checker = $this->createBrownoutChecker(false);
        $listener = new DeprecationHeaderListener($this->headerBuilder, $checker, false);

        $controller = new ArrayControllerFixture();
        $request = new Request();
        $kernel = $this->createMock(HttpKernelInterface::class);

        $controllerEvent = new ControllerEvent($kernel, [$controller, 'normalAction'], $request, HttpKernelInterface::MAIN_REQUEST);
        $listener->onKernelController($controllerEvent);

        self::assertNull($request->attributes->get('_api_deprecated'));
    }

    public function testNonLinkHeaderNotConcatenatedWhenLinkExists(): void
    {
        // Pre-existing Link header + deprecation headers (Deprecation, Sunset) that are NOT Link.
        // This kills the && -> || mutant: with ||, when $name === 'Deprecation' and
        // $response->headers->has('Link') is true, it would wrongly concatenate onto the Link header.
        $checker = $this->createBrownoutChecker(false);
        $listener = new DeprecationHeaderListener($this->headerBuilder, $checker, false);

        $attribute = new ApiDeprecated(since: '2024-06-01', sunset: '2030-01-01');
        $request = new Request();
        $request->attributes->set('_api_deprecated', $attribute);

        $response = new Response('OK');
        $response->headers->set('Link', '</page/2>; rel="next"');

        $kernel = $this->createMock(HttpKernelInterface::class);
        $event = new ResponseEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, $response);

        $listener->onKernelResponse($event);

        // Deprecation and Sunset headers should be set independently, not concatenated onto Link
        self::assertSame('</page/2>; rel="next"', $response->headers->get('Link'));
        self::assertTrue($response->headers->has('Deprecation'));
        self::assertTrue($response->headers->has('Sunset'));
        self::assertStringNotContainsString(',', $response->headers->get('Deprecation'));
    }

    public function testGoneAfterSunsetAtExactSunsetTime(): void
    {
        $checker = $this->createBrownoutChecker(false);
        $clock = $this->createClock('2025-01-01 00:00:00');
        $listener = new DeprecationHeaderListener($this->headerBuilder, $checker, true, null, $clock);

        $controller = new #[ApiDeprecated(sunset: '2025-01-01')] class {
            public function __invoke(): void {}
        };

        $request = new Request();
        $kernel = $this->createMock(HttpKernelInterface::class);
        $event = new ControllerEvent($kernel, $controller, $request, HttpKernelInterface::MAIN_REQUEST);

        $this->expectException(GoneHttpException::class);
        $this->expectExceptionMessage('removed');

        $listener->onKernelController($event);
    }

    public function testStringControllerIsIgnored(): void
    {
        $checker = $this->createBrownoutChecker(false);
        $listener = new DeprecationHeaderListener($this->headerBuilder, $checker, false);

        $request = new Request();
        $kernel = $this->createMock(HttpKernelInterface::class);

        $controllerEvent = new ControllerEvent($kernel, 'strlen', $request, HttpKernelInterface::MAIN_REQUEST);
        $listener->onKernelController($controllerEvent);

        self::assertNull($request->attributes->get('_api_deprecated'));
    }

    public function testLoggerInfoCalledOnDeprecatedEndpoint(): void
    {
        $checker = $this->createBrownoutChecker(false);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('info')->with(
            'Deprecated API endpoint called.',
            ['since' => '2024-06-01', 'sunset' => '2030-01-01'],
        );

        $listener = new DeprecationHeaderListener($this->headerBuilder, $checker, false, $logger);

        $controller = new #[ApiDeprecated(since: '2024-06-01', sunset: '2030-01-01')] class {
            public function __invoke(): void {}
        };

        $request = new Request();
        $kernel = $this->createMock(HttpKernelInterface::class);
        $event = new ControllerEvent($kernel, $controller, $request, HttpKernelInterface::MAIN_REQUEST);

        $listener->onKernelController($event);
    }

    public function testLoggerWarningCalledOnBrownout(): void
    {
        $checker = $this->createBrownoutChecker(true);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('info');
        $logger->expects(self::once())->method('warning')->with(
            'Brownout active, returning 410 Gone.',
            ['brownout' => 'progressive', 'sunset' => '2030-01-01'],
        );

        $listener = new DeprecationHeaderListener($this->headerBuilder, $checker, false, $logger);

        $controller = new #[ApiDeprecated(since: '2024-06-01', sunset: '2030-01-01', brownout: 'progressive')] class {
            public function __invoke(): void {}
        };

        $request = new Request();
        $kernel = $this->createMock(HttpKernelInterface::class);
        $event = new ControllerEvent($kernel, $controller, $request, HttpKernelInterface::MAIN_REQUEST);

        $this->expectException(GoneHttpException::class);

        $listener->onKernelController($event);
    }

    public function testLoggerNoticeCalledOnSunset(): void
    {
        $checker = $this->createBrownoutChecker(false);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('info');
        $logger->expects(self::once())->method('notice')->with(
            'Sunset endpoint called, returning 410 Gone.',
            ['sunset' => '2020-01-01'],
        );

        $listener = new DeprecationHeaderListener($this->headerBuilder, $checker, true, $logger);

        $controller = new #[ApiDeprecated(sunset: '2020-01-01')] class {
            public function __invoke(): void {}
        };

        $request = new Request();
        $kernel = $this->createMock(HttpKernelInterface::class);
        $event = new ControllerEvent($kernel, $controller, $request, HttpKernelInterface::MAIN_REQUEST);

        $this->expectException(GoneHttpException::class);

        $listener->onKernelController($event);
    }

    public function testBrownoutIncludesRetryAfterHeader(): void
    {
        $checker = $this->createMock(BrownoutChecker::class);
        $checker->method('getBrownoutWindowEnd')
            ->willReturn(new \DateTimeImmutable('2024-12-20 10:05:00', new \DateTimeZone('UTC')));

        $clock = $this->createClock('2024-12-20 10:00:00');
        $listener = new DeprecationHeaderListener($this->headerBuilder, $checker, false, null, $clock);

        $controller = new #[ApiDeprecated(since: '2024-06-01', sunset: '2030-01-01', brownout: 'progressive')] class {
            public function __invoke(): void {}
        };

        $request = new Request();
        $kernel = $this->createMock(HttpKernelInterface::class);
        $event = new ControllerEvent($kernel, $controller, $request, HttpKernelInterface::MAIN_REQUEST);

        try {
            $listener->onKernelController($event);
            self::fail('Expected GoneHttpException');
        } catch (GoneHttpException $e) {
            $headers = $e->getHeaders();
            self::assertArrayHasKey('Retry-After', $headers);
            self::assertSame('300', $headers['Retry-After']);
        }
    }

    public function testBrownoutRetryAfterIsZeroWhenWindowEndsPast(): void
    {
        $checker = $this->createMock(BrownoutChecker::class);
        $checker->method('getBrownoutWindowEnd')
            ->willReturn(new \DateTimeImmutable('2024-12-20 09:59:59', new \DateTimeZone('UTC')));

        $clock = $this->createClock('2024-12-20 10:00:00');
        $listener = new DeprecationHeaderListener($this->headerBuilder, $checker, false, null, $clock);

        $controller = new #[ApiDeprecated(since: '2024-06-01', sunset: '2030-01-01', brownout: 'progressive')] class {
            public function __invoke(): void {}
        };

        $request = new Request();
        $kernel = $this->createMock(HttpKernelInterface::class);
        $event = new ControllerEvent($kernel, $controller, $request, HttpKernelInterface::MAIN_REQUEST);

        try {
            $listener->onKernelController($event);
            self::fail('Expected GoneHttpException');
        } catch (GoneHttpException $e) {
            $headers = $e->getHeaders();
            self::assertArrayHasKey('Retry-After', $headers);
            self::assertSame('0', $headers['Retry-After']);
        }
    }

    public function testSunsetEventDispatchedWithCustomResponse(): void
    {
        $checker = $this->createBrownoutChecker(false);
        $customResponse = new Response('{"error": "gone"}', Response::HTTP_GONE, ['Content-Type' => 'application/json']);

        $dispatcher = $this->createMock(EventDispatcherInterface::class);
        $dispatcher->expects(self::once())
            ->method('dispatch')
            ->with(self::isInstanceOf(ApiSunsetEvent::class))
            ->willReturnCallback(function (ApiSunsetEvent $event) use ($customResponse) {
                $event->setResponse($customResponse);

                return $event;
            });

        $listener = new DeprecationHeaderListener($this->headerBuilder, $checker, true, eventDispatcher: $dispatcher);

        $controller = new #[ApiDeprecated(sunset: '2020-01-01')] class {
            public function __invoke(): void {}
        };

        $request = new Request();
        $kernel = $this->createMock(HttpKernelInterface::class);
        $event = new ControllerEvent($kernel, $controller, $request, HttpKernelInterface::MAIN_REQUEST);

        $listener->onKernelController($event);

        // Controller should have been replaced
        $result = ($event->getController())();
        self::assertSame($customResponse, $result);
    }

    public function testSunsetEventFallsBackToExceptionWhenNoResponseSet(): void
    {
        $checker = $this->createBrownoutChecker(false);

        $dispatcher = $this->createMock(EventDispatcherInterface::class);
        $dispatcher->expects(self::once())
            ->method('dispatch')
            ->with(self::isInstanceOf(ApiSunsetEvent::class));

        $listener = new DeprecationHeaderListener($this->headerBuilder, $checker, true, eventDispatcher: $dispatcher);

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

    public function testBrownoutEventDispatchedWithCustomResponse(): void
    {
        $checker = $this->createBrownoutChecker(true);
        $customResponse = new Response('{"error": "brownout"}', Response::HTTP_GONE, ['Content-Type' => 'application/json']);

        $dispatcher = $this->createMock(EventDispatcherInterface::class);
        $dispatcher->expects(self::once())
            ->method('dispatch')
            ->with(self::isInstanceOf(ApiBrownoutEvent::class))
            ->willReturnCallback(function (ApiBrownoutEvent $event) use ($customResponse) {
                $event->setResponse($customResponse);

                return $event;
            });

        $listener = new DeprecationHeaderListener($this->headerBuilder, $checker, false, eventDispatcher: $dispatcher);

        $controller = new #[ApiDeprecated(since: '2024-06-01', sunset: '2030-01-01', brownout: 'progressive')] class {
            public function __invoke(): void {}
        };

        $request = new Request();
        $kernel = $this->createMock(HttpKernelInterface::class);
        $event = new ControllerEvent($kernel, $controller, $request, HttpKernelInterface::MAIN_REQUEST);

        $listener->onKernelController($event);

        $result = ($event->getController())();
        self::assertSame($customResponse, $result);
    }

    public function testBrownoutEventFallsBackToExceptionWhenNoResponseSet(): void
    {
        $checker = $this->createBrownoutChecker(true);

        $dispatcher = $this->createMock(EventDispatcherInterface::class);
        $dispatcher->expects(self::once())
            ->method('dispatch')
            ->with(self::isInstanceOf(ApiBrownoutEvent::class));

        $listener = new DeprecationHeaderListener($this->headerBuilder, $checker, false, eventDispatcher: $dispatcher);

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

    public function testSunsetCustomResponseDoesNotDuplicateLinkHeader(): void
    {
        $checker = $this->createBrownoutChecker(false);
        $customResponse = new Response('{"error": "gone"}', Response::HTTP_GONE, [
            'Content-Type' => 'application/json',
            'Link' => '</api/v2/users>; rel="deprecation"; type="text/html"',
        ]);

        $dispatcher = $this->createMock(EventDispatcherInterface::class);
        $dispatcher->expects(self::once())
            ->method('dispatch')
            ->with(self::isInstanceOf(ApiSunsetEvent::class))
            ->willReturnCallback(function (ApiSunsetEvent $event) use ($customResponse) {
                $event->setResponse($customResponse);

                return $event;
            });

        $listener = new DeprecationHeaderListener($this->headerBuilder, $checker, true, eventDispatcher: $dispatcher);

        $controller = new #[ApiDeprecated(sunset: '2020-01-01', link: '/api/v2/users')] class {
            public function __invoke(): void {}
        };

        $request = new Request();
        $kernel = $this->createMock(HttpKernelInterface::class);

        $controllerEvent = new ControllerEvent($kernel, $controller, $request, HttpKernelInterface::MAIN_REQUEST);
        $listener->onKernelController($controllerEvent);

        // Simulate the full lifecycle: controller returns the custom response, then onKernelResponse fires
        $responseEvent = new ResponseEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, $customResponse);
        $listener->onKernelResponse($responseEvent);

        // Link header must appear exactly once, not duplicated
        self::assertSame(
            '</api/v2/users>; rel="deprecation"; type="text/html"',
            $customResponse->headers->get('Link'),
        );
    }

    public function testSunsetExceptionRemovesAttributeFromRequest(): void
    {
        $checker = $this->createBrownoutChecker(false);
        $listener = new DeprecationHeaderListener($this->headerBuilder, $checker, true);

        $controller = new #[ApiDeprecated(sunset: '2020-01-01', link: '/api/v2/users')] class {
            public function __invoke(): void {}
        };

        $request = new Request();
        $kernel = $this->createMock(HttpKernelInterface::class);
        $event = new ControllerEvent($kernel, $controller, $request, HttpKernelInterface::MAIN_REQUEST);

        try {
            $listener->onKernelController($event);
            self::fail('Expected GoneHttpException');
        } catch (GoneHttpException $e) {
            // After the exception, the attribute should have been removed
            // so onKernelResponse won't re-add headers to the error response
            self::assertNull($request->attributes->get('_api_deprecated'));

            // The exception itself should carry the headers
            $headers = $e->getHeaders();
            self::assertArrayHasKey('Link', $headers);
            self::assertArrayHasKey('Sunset', $headers);
        }
    }

    public function testBrownoutCustomResponseDoesNotDuplicateLinkHeader(): void
    {
        $checker = $this->createBrownoutChecker(true);
        $customResponse = new Response('{"error": "brownout"}', Response::HTTP_GONE, [
            'Content-Type' => 'application/json',
            'Link' => '</api/v2/users>; rel="deprecation"; type="text/html"',
        ]);

        $dispatcher = $this->createMock(EventDispatcherInterface::class);
        $dispatcher->expects(self::once())
            ->method('dispatch')
            ->with(self::isInstanceOf(ApiBrownoutEvent::class))
            ->willReturnCallback(function (ApiBrownoutEvent $event) use ($customResponse) {
                $event->setResponse($customResponse);

                return $event;
            });

        $listener = new DeprecationHeaderListener($this->headerBuilder, $checker, false, eventDispatcher: $dispatcher);

        $controller = new #[ApiDeprecated(since: '2024-06-01', sunset: '2030-01-01', brownout: 'progressive', link: '/api/v2/users')] class {
            public function __invoke(): void {}
        };

        $request = new Request();
        $kernel = $this->createMock(HttpKernelInterface::class);

        $controllerEvent = new ControllerEvent($kernel, $controller, $request, HttpKernelInterface::MAIN_REQUEST);
        $listener->onKernelController($controllerEvent);

        // Simulate the full lifecycle: controller returns the custom response, then onKernelResponse fires
        $responseEvent = new ResponseEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, $customResponse);
        $listener->onKernelResponse($responseEvent);

        // Link header must appear exactly once, not duplicated
        self::assertSame(
            '</api/v2/users>; rel="deprecation"; type="text/html"',
            $customResponse->headers->get('Link'),
        );
    }

    public function testBrownoutExceptionRemovesAttributeFromRequest(): void
    {
        $checker = $this->createBrownoutChecker(true);
        $listener = new DeprecationHeaderListener($this->headerBuilder, $checker, false);

        $controller = new #[ApiDeprecated(since: '2024-06-01', sunset: '2030-01-01', brownout: 'progressive', link: '/api/v2/users')] class {
            public function __invoke(): void {}
        };

        $request = new Request();
        $kernel = $this->createMock(HttpKernelInterface::class);
        $event = new ControllerEvent($kernel, $controller, $request, HttpKernelInterface::MAIN_REQUEST);

        try {
            $listener->onKernelController($event);
            self::fail('Expected GoneHttpException');
        } catch (GoneHttpException $e) {
            // After the exception, the attribute should have been removed
            self::assertNull($request->attributes->get('_api_deprecated'));

            // The exception itself should carry the headers
            $headers = $e->getHeaders();
            self::assertArrayHasKey('Link', $headers);
            self::assertArrayHasKey('Retry-After', $headers);
        }
    }

    private function createBrownoutChecker(bool $inWindow): BrownoutChecker&\PHPUnit\Framework\MockObject\MockObject
    {
        $checker = $this->createMock(BrownoutChecker::class);
        $checker->method('isInBrownoutWindow')->willReturn($inWindow);

        if ($inWindow) {
            $checker->method('getBrownoutWindowEnd')
                ->willReturn(new \DateTimeImmutable('2024-12-20 10:10:00', new \DateTimeZone('UTC')));
        } else {
            $checker->method('getBrownoutWindowEnd')->willReturn(null);
        }

        return $checker;
    }

    private function createClock(string $datetime): ClockInterface
    {
        return new class($datetime) implements ClockInterface {
            private \DateTimeImmutable $now;

            public function __construct(string $datetime)
            {
                $this->now = new \DateTimeImmutable($datetime, new \DateTimeZone('UTC'));
            }

            public function now(): \DateTimeImmutable
            {
                return $this->now;
            }
        };
    }
}

class ArrayControllerFixture
{
    #[ApiDeprecated(since: '2024-06-01', sunset: '2030-01-01', link: '/api/v2/items')]
    public function deprecatedAction(): void {}

    public function normalAction(): void {}
}

#[ApiDeprecated(since: '2024-06-01', sunset: '2030-01-01')]
class ArrayControllerClassAttributeFixture
{
    public function someAction(): void {}
}

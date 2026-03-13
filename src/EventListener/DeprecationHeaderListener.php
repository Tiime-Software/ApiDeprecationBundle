<?php

declare(strict_types=1);

namespace Tiime\ApiDeprecationBundle\EventListener;

use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\Exception\GoneHttpException;
use Symfony\Component\HttpKernel\KernelEvents;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Tiime\ApiDeprecationBundle\Attribute\ApiDeprecated;
use Tiime\ApiDeprecationBundle\Attribute\ApiDeprecatedResolver;
use Tiime\ApiDeprecationBundle\Brownout\BrownoutChecker;
use Tiime\ApiDeprecationBundle\Event\ApiBrownoutEvent;
use Tiime\ApiDeprecationBundle\Event\ApiSunsetEvent;
use Tiime\ApiDeprecationBundle\Header\HeaderBuilder;

final class DeprecationHeaderListener implements EventSubscriberInterface
{
    public function __construct(
        private readonly HeaderBuilder $headerBuilder,
        private readonly BrownoutChecker $brownoutChecker,
        private readonly bool $goneAfterSunset,
        private readonly ?LoggerInterface $logger = null,
        private readonly ?ClockInterface $clock = null,
        private readonly ?EventDispatcherInterface $eventDispatcher = null,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            KernelEvents::CONTROLLER => 'onKernelController',
            KernelEvents::RESPONSE => ['onKernelResponse', -10],
        ];
    }

    public function onKernelController(ControllerEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $attribute = $this->resolveAttribute($event);

        if ($attribute === null) {
            return;
        }

        $event->getRequest()->attributes->set('_api_deprecated', $attribute);

        $this->logger?->info('Deprecated API endpoint called.', ['since' => $attribute->since, 'sunset' => $attribute->sunset]);

        $headers = $this->buildHeaders($attribute);
        $now = $this->now();
        $sunsetPassed = $attribute->parsedSunset !== null && $now >= $attribute->parsedSunset;

        // After sunset: permanent 410, brownouts no longer relevant
        if ($this->goneAfterSunset && $sunsetPassed) {
            $this->logger?->notice('Sunset endpoint called, returning 410 Gone.', ['sunset' => $attribute->sunset]);

            $customResponse = $this->dispatchSunsetEvent($attribute, $headers);

            if ($customResponse !== null) {
                $event->getRequest()->attributes->remove('_api_deprecated');
                $event->setController(static fn () => $customResponse);

                return;
            }

            $event->getRequest()->attributes->remove('_api_deprecated');

            throw new GoneHttpException(
                'This endpoint has been removed.',
                headers: $headers,
            );
        }

        // Before sunset: brownouts require both a strategy name and a sunset date
        if ($attribute->brownout !== null && $attribute->parsedSunset === null) {
            throw new \LogicException(\sprintf(
                'Brownout strategy "%s" requires a sunset date on #[ApiDeprecated].',
                $attribute->brownout,
            ));
        }

        if ($attribute->brownout !== null && $attribute->parsedSunset !== null && !$sunsetPassed) {
            $windowEnd = $this->brownoutChecker->getBrownoutWindowEnd($attribute->brownout, $attribute->parsedSunset);

            if ($windowEnd !== null) {
                $retryAfter = $windowEnd->getTimestamp() - $now->getTimestamp();
                $headers['Retry-After'] = (string) max(0, $retryAfter);

                $this->logger?->warning('Brownout active, returning 410 Gone.', ['brownout' => $attribute->brownout, 'sunset' => $attribute->sunset]);

                $customResponse = $this->dispatchBrownoutEvent($attribute, $headers);

                if ($customResponse !== null) {
                    $event->getRequest()->attributes->remove('_api_deprecated');
                    $event->setController(static fn () => $customResponse);

                    return;
                }

                $event->getRequest()->attributes->remove('_api_deprecated');

                throw new GoneHttpException(
                    'This endpoint is deprecated and currently unavailable (brownout).',
                    headers: $headers,
                );
            }
        }
    }

    public function onKernelResponse(ResponseEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $attribute = $event->getRequest()->attributes->get('_api_deprecated');

        if (!$attribute instanceof ApiDeprecated) {
            return;
        }

        $response = $event->getResponse();

        foreach ($this->buildHeaders($attribute) as $name => $value) {
            if ($name === 'Link' && $response->headers->has('Link')) {
                $existing = $response->headers->get('Link');
                $response->headers->set('Link', $existing . ', ' . $value);
            } else {
                $response->headers->set($name, $value);
            }
        }
    }

    /**
     * @param array<string, string> $headers
     */
    private function dispatchSunsetEvent(ApiDeprecated $attribute, array $headers): ?Response
    {
        if ($this->eventDispatcher === null) {
            return null;
        }

        $sunsetEvent = new ApiSunsetEvent($attribute, $headers);
        $this->eventDispatcher->dispatch($sunsetEvent);

        return $sunsetEvent->getResponse();
    }

    /**
     * @param array<string, string> $headers
     */
    private function dispatchBrownoutEvent(ApiDeprecated $attribute, array $headers): ?Response
    {
        if ($this->eventDispatcher === null) {
            return null;
        }

        $brownoutEvent = new ApiBrownoutEvent($attribute, $headers);
        $this->eventDispatcher->dispatch($brownoutEvent);

        return $brownoutEvent->getResponse();
    }

    private function resolveAttribute(ControllerEvent $event): ?ApiDeprecated
    {
        $controller = $event->getController();

        if (\is_array($controller) && isset($controller[0], $controller[1]) && \is_object($controller[0]) && \is_string($controller[1])) {
            $reflection = new \ReflectionMethod($controller[0], $controller[1]);
        } elseif (\is_object($controller) && method_exists($controller, '__invoke')) {
            $reflection = new \ReflectionMethod($controller, '__invoke');
        } else {
            return null;
        }

        return ApiDeprecatedResolver::resolve($reflection);
    }

    /**
     * @return array<string, string>
     */
    private function buildHeaders(ApiDeprecated $attribute): array
    {
        $headers = [];

        if ($attribute->parsedSince !== null) {
            $headers['Deprecation'] = $this->headerBuilder->buildDeprecationHeader($attribute->parsedSince);
        }

        if ($attribute->parsedSunset !== null) {
            $headers['Sunset'] = $this->headerBuilder->buildSunsetHeader($attribute->parsedSunset);
        }

        if ($attribute->link !== null) {
            $headers['Link'] = $this->headerBuilder->buildLinkHeader($attribute->link);
        }

        return $headers;
    }

    private function now(): \DateTimeImmutable
    {
        if ($this->clock !== null) {
            return $this->clock->now();
        }

        return new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    }
}

<?php

declare(strict_types=1);

namespace Tiime\ApiDeprecationBundle;

use Symfony\Component\Config\Definition\Configurator\DefinitionConfigurator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Bundle\AbstractBundle;
use Tiime\ApiDeprecationBundle\Bridge\HttpClient\DeprecationDetectorClient;
use Tiime\ApiDeprecationBundle\Bridge\NelmioApiDoc\DeprecationRouteDescriber;
use Tiime\ApiDeprecationBundle\Brownout\BrownoutChecker;
use Tiime\ApiDeprecationBundle\Brownout\Phase;
use Tiime\ApiDeprecationBundle\Brownout\Strategy;
use Tiime\ApiDeprecationBundle\EventListener\DeprecationHeaderListener;
use Tiime\ApiDeprecationBundle\Header\HeaderBuilder;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

final class ApiDeprecationBundle extends AbstractBundle
{
    public function configure(DefinitionConfigurator $definition): void
    {
        $definition->import('../config/definition.php');
    }

    /**
     * @param array{enabled: bool, brownout_strategies: array<string, array{phases: list<array{starts_before: string, cron: string, duration: int}>}>, gone_after_sunset: bool} $config
     */
    public function loadExtension(array $config, ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        if (!$config['enabled']) {
            return;
        }

        $namedStrategies = [];
        foreach ($config['brownout_strategies'] as $name => $strategyConfig) {
            $phases = [];
            foreach ($strategyConfig['phases'] as $phaseConfig) {
                $interval = \DateInterval::createFromDateString($phaseConfig['starts_before']);
                if ($interval === false) {
                    throw new \InvalidArgumentException(\sprintf('Invalid date interval string: "%s".', $phaseConfig['starts_before']));
                }

                $phases[] = new Phase(
                    $interval,
                    $phaseConfig['cron'],
                    $phaseConfig['duration'],
                );
            }

            usort($phases, static function (Phase $a, Phase $b): int {
                $ref = new \DateTimeImmutable();

                return ($ref->add($b->startsBefore) <=> $ref->add($a->startsBefore));
            });

            $namedStrategies[$name] = new Strategy($phases);
        }

        $container->services()
            ->set('api_deprecation.header_builder', HeaderBuilder::class)

            ->set('api_deprecation.brownout_checker', BrownoutChecker::class)
                ->args([
                    $namedStrategies,
                    $builder->has('clock') ? service('clock') : null,
                ])

            ->set('api_deprecation.listener', DeprecationHeaderListener::class)
                ->args([
                    service('api_deprecation.header_builder'),
                    service('api_deprecation.brownout_checker'),
                    $config['gone_after_sunset'],
                    $builder->has('logger') ? service('logger') : null,
                    $builder->has('clock') ? service('clock') : null,
                    service('event_dispatcher')->nullOnInvalid(),
                ])
                ->tag('kernel.event_subscriber')
        ;

        if (class_exists(\Symfony\Component\HttpClient\AsyncDecoratorTrait::class) && $builder->has('http_client')) {
            $container->services()
                ->set('api_deprecation.http_client', DeprecationDetectorClient::class)
                    ->decorate('http_client')
                    ->args([service('.inner')])
            ;
        }

        if (class_exists(\Nelmio\ApiDocBundle\NelmioApiDocBundle::class)) {
            $container->services()
                ->set('api_deprecation.route_describer', DeprecationRouteDescriber::class)
                    ->tag('nelmio_api_doc.route_describer')
            ;
        }
    }
}

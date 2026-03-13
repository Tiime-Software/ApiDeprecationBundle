<?php

declare(strict_types=1);

namespace Tiime\ApiDeprecationBundle;

use Symfony\Component\Config\Definition\Configurator\DefinitionConfigurator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Bundle\AbstractBundle;
use Tiime\ApiDeprecationBundle\Bridge\NelmioApiDoc\DeprecationRouteDescriber;
use Tiime\ApiDeprecationBundle\Brownout\BrownoutChecker;
use Tiime\ApiDeprecationBundle\Brownout\PercentagePhase;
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
     * @param array{enabled: bool, brownout_strategies: array<string, array{phases: list<array{starts_before: string, type: string, cron: ?string, duration: ?int, reject_percentage: ?int}>}>, response_on_sunset: bool} $config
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

                if ($phaseConfig['type'] === 'percentage') {
                    \assert(\is_int($phaseConfig['reject_percentage']));

                    $phases[] = new PercentagePhase(
                        $interval,
                        $phaseConfig['reject_percentage'],
                    );
                } else {
                    \assert(\is_string($phaseConfig['cron']));
                    \assert(\is_int($phaseConfig['duration']));

                    $phases[] = new Phase(
                        $interval,
                        $phaseConfig['cron'],
                        $phaseConfig['duration'],
                    );
                }
            }

            usort($phases, static function (Phase|PercentagePhase $a, Phase|PercentagePhase $b): int {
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
                    $config['response_on_sunset'],
                ])
                ->tag('kernel.event_subscriber')
        ;

        if (class_exists(\Nelmio\ApiDocBundle\NelmioApiDocBundle::class)) {
            $container->services()
                ->set('api_deprecation.route_describer', DeprecationRouteDescriber::class)
                    ->tag('nelmio_api_doc.route_describer')
            ;
        }
    }
}

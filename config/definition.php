<?php

declare(strict_types=1);

use Symfony\Component\Config\Definition\Configurator\DefinitionConfigurator;

return static function (DefinitionConfigurator $definition): void {
    $definition->rootNode()
        ->children()
            ->booleanNode('enabled')
                ->defaultTrue()
            ->end()
            ->booleanNode('response_on_sunset')
                ->defaultTrue()
                ->info('Return 410 Gone after the sunset date has passed')
            ->end()
            ->arrayNode('brownout_strategies')
                ->useAttributeAsKey('name')
                ->arrayPrototype()
                    ->children()
                        ->arrayNode('phases')
                            ->isRequired()
                            ->requiresAtLeastOneElement()
                            ->arrayPrototype()
                                ->children()
                                    ->scalarNode('starts_before')
                                        ->isRequired()
                                        ->cannotBeEmpty()
                                        ->info('Duration before sunset when this phase activates (e.g. "30 days", "14 days")')
                                    ->end()
                                    ->scalarNode('cron')
                                        ->isRequired()
                                        ->cannotBeEmpty()
                                        ->info('Cron expression for the brownout window')
                                    ->end()
                                    ->integerNode('duration')
                                        ->isRequired()
                                        ->info('Duration in minutes')
                                    ->end()
                                ->end()
                            ->end()
                        ->end()
                    ->end()
                ->end()
            ->end()
        ->end()
    ;
};

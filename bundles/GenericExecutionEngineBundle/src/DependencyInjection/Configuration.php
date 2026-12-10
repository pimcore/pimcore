<?php
declare(strict_types=1);

/**
 * This source file is available under the terms of the
 * Pimcore Open Core License (POCL)
 * Full copyright and license information is available in
 * LICENSE.md which is distributed with this source code.
 *
 *  @copyright  Copyright (c) Pimcore GmbH (https://www.pimcore.com)
 *  @license    Pimcore Open Core License (POCL)
 */

namespace Pimcore\Bundle\GenericExecutionEngineBundle\DependencyInjection;

use Pimcore\Bundle\GenericExecutionEngineBundle\Utils\Enums\ErrorHandlingMode;
use Symfony\Component\Config\Definition\Builder\TreeBuilder;
use Symfony\Component\Config\Definition\ConfigurationInterface;

class Configuration implements ConfigurationInterface
{
    public function getConfigTreeBuilder(): TreeBuilder
    {
        $treeBuilder = new TreeBuilder('pimcore_generic_execution_engine');

        $rootNode = $treeBuilder->getRootNode();
        $rootNode->addDefaultsIfNotSet();

        $rootNode->children()
            ->enumNode('error_handling')
                ->values([ErrorHandlingMode::CONTINUE_ON_ERROR->value, ErrorHandlingMode::STOP_ON_FIRST_ERROR->value])
                ->info('Specifies how errors should be handled for all job run executions.')
                ->defaultValue(ErrorHandlingMode::CONTINUE_ON_ERROR->value)
            ->end()
            ->arrayNode('cleanup')
                ->addDefaultsIfNotSet()
                ->info('Opt-in deletion of old job runs. The newest run of every job name is always kept.')
                ->children()
                    ->booleanNode('enabled')
                        ->info('Runs the cleanup with the maintenance task.')
                        ->defaultFalse()
                    ->end()
                    ->scalarNode('older_than_days')
                        ->info(
                            'Deletes runs in a final state (finished, finished with errors, failed, cancelled)'
                            . ' older than this many days. Null or 0 means no age limit.'
                        )
                        ->defaultNull()
                        ->validate()
                            ->ifTrue(self::isInvalidLimit(...))
                            ->thenInvalid('older_than_days must be null or an integer of 0 or higher.')
                        ->end()
                    ->end()
                    ->scalarNode('max_entries')
                        ->info('Deletes the oldest runs in a final state while there are more runs than this.'
                            . ' Null or 0 means no count limit.')
                        ->defaultNull()
                        ->validate()
                            ->ifTrue(self::isInvalidLimit(...))
                            ->thenInvalid('max_entries must be null or an integer of 0 or higher.')
                        ->end()
                    ->end()
                ->end()
            ->end()
            ->arrayNode('execution_context')
                ->prototype('array')
                    ->children()
                        ->scalarNode('translations_domain')
                            ->info('Translation domain which should be used by the job run. Default value is "admin".')
                            ->defaultValue('admin')
                        ->end()
                        ->enumNode('error_handling')
                            ->values(
                                [
                                    ErrorHandlingMode::CONTINUE_ON_ERROR->value,
                                    ErrorHandlingMode::STOP_ON_FIRST_ERROR->value,
                                ]
                            )
                            ->info(
                                'Error handling behavior which should be used by the job run.' .
                                ' Overrides the global value.'
                            )
                        ->end()
                    ->end()
                ->end()
            ->end();

        return $treeBuilder;
    }

    private static function isInvalidLimit(mixed $value): bool
    {
        return $value !== null && (!is_int($value) || $value < 0);
    }
}

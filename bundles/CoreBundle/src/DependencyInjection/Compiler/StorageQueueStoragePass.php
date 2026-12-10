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

namespace Pimcore\Bundle\CoreBundle\DependencyInjection\Compiler;

use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * The queue-aware adapters (services.yaml) decorate the Flysystem adapter services of the asset,
 * thumbnail and asset_cache storages. league/flysystem-bundle registers no such service for a
 * storage using its `lazy` adapter, which only forwards to another storage chosen at runtime, so
 * the decoration is skipped for it (`decoration_on_invalid: ignore`). That is harmless while the
 * queue is disabled; with the queue enabled it would silently fall back to the synchronous
 * per-object folder moves and deletes, so it is refused instead.
 *
 * Only a literal `true` is refused: an environment placeholder cannot be resolved at compile time.
 *
 * @internal
 */
final class StorageQueueStoragePass implements CompilerPassInterface
{
    /**
     * @var array<string, string> the Flysystem storage service of each storage => the adapter service that is decorated
     */
    private const STORAGES = [
        'pimcore.asset.storage' => 'flysystem.adapter.pimcore.asset.storage',
        'pimcore.thumbnail.storage' => 'flysystem.adapter.pimcore.thumbnail.storage',
        'pimcore.asset_cache.storage' => 'flysystem.adapter.pimcore.asset_cache.storage',
    ];

    public function process(ContainerBuilder $container): void
    {
        if (!$container->hasParameter('pimcore.assets.storage_operation_queue.enabled')
            || $container->getParameter('pimcore.assets.storage_operation_queue.enabled') !== true
        ) {
            return;
        }

        foreach (self::STORAGES as $storage => $adapterId) {
            if ($container->hasDefinition($adapterId) || $container->hasAlias($adapterId)) {
                continue;
            }

            throw new InvalidConfigurationException(sprintf(
                'The asset storage operation queue (pimcore.assets.storage_operation_queue.enabled) cannot be enabled: '
                . 'the flysystem storage "%s" has no adapter service to decorate, which is the case for the "lazy" adapter. '
                . 'Configure a regular adapter for this storage, or disable the queue.',
                $storage
            ));
        }
    }
}

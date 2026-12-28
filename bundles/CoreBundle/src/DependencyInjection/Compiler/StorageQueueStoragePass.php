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
 * Only a literal `false` lets such a storage through: the value of an environment placeholder is
 * not known while the container is compiled and may turn out to be `true` at runtime.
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
        if ($container->getParameter('pimcore.assets.storage_operation_queue.enabled') === false) {
            return;
        }

        foreach (self::STORAGES as $storage => $adapterId) {
            if ($container->hasDefinition($adapterId) || $container->hasAlias($adapterId)) {
                continue;
            }

            throw new InvalidConfigurationException(sprintf(
                'The asset storage operation queue (pimcore.assets.storage_operation_queue.enabled) is not disabled, '
                . 'but the flysystem storage "%s" has no adapter service to decorate, which is the case for the "lazy" adapter. '
                . 'Configure a regular adapter for this storage, or set the queue to a literal false '
                . '(the value of an environment variable is not known while the container is compiled).',
                $storage
            ));
        }
    }
}

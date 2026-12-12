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

namespace Pimcore\Tests\Unit\Messenger;

use Pimcore\Messenger\AssetUpdateTasksMessage;
use Pimcore\Messenger\OptimizeImageMessage;
use Pimcore\Tests\Support\Test\TestCase;
use Symfony\Component\Yaml\Yaml;
use function array_keys;
use function array_search;
use function dirname;

/**
 * Guards the messenger transports and routing that core ships in `config/pimcore/default.yaml`.
 *
 * @internal
 */
class MessengerTransportConfigTest extends TestCase
{
    private const LEGACY_IMAGE_OPTIMIZE_TRANSPORT = 'pimcore_image_optimize';

    private const ASSET_UPDATE_TRANSPORT = 'pimcore_asset_update';

    /**
     * @return array{transports: array<string, mixed>, routing: array<string, string>}
     */
    private function messengerConfig(): array
    {
        $file = dirname(__DIR__, 3) . '/bundles/CoreBundle/config/pimcore/default.yaml';
        $config = Yaml::parseFile($file, Yaml::PARSE_CONSTANT);

        return $config['framework']['messenger'];
    }

    /**
     * A message routed to a transport that is not declared fails at dispatch time, in the request.
     */
    public function testEveryRoutedTransportIsDeclared(): void
    {
        $config = $this->messengerConfig();
        $declared = array_keys($config['transports']);

        foreach ($config['routing'] as $message => $transport) {
            $this->assertContains($transport, $declared, $message . ' is routed to an undeclared transport');
        }
    }

    /**
     * One worker for `pimcore_asset_update` processes the update tasks and the thumbnail optimization.
     */
    public function testImageOptimizationSharesTheAssetUpdateTransport(): void
    {
        $routing = $this->messengerConfig()['routing'];

        $this->assertSame(self::ASSET_UPDATE_TRANSPORT, $routing[AssetUpdateTasksMessage::class]);
        $this->assertSame(self::ASSET_UPDATE_TRANSPORT, $routing[OptimizeImageMessage::class]);
    }

    /**
     * Messages that were queued on the former transport before an upgrade have to stay consumable, and
     * a worker command that still names it must not fail with an unknown receiver.
     */
    public function testFormerImageOptimizeTransportStaysDeclaredButUnrouted(): void
    {
        $config = $this->messengerConfig();

        $this->assertArrayHasKey(self::LEGACY_IMAGE_OPTIMIZE_TRANSPORT, $config['transports']);
        $this->assertFalse(
            array_search(self::LEGACY_IMAGE_OPTIMIZE_TRANSPORT, $config['routing'], true),
            'nothing may be routed to the deprecated transport anymore',
        );
    }
}

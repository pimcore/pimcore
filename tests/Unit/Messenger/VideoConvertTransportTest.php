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

use Pimcore\Messenger\VideoConvertMessage;
use Pimcore\Telemetry\Snapshot\QueueCollector;
use Pimcore\Tests\Support\Test\TestCase;
use ReflectionClassConstant;
use Symfony\Component\Yaml\Yaml;

/**
 * Video transcoding is CPU intensive and long running, so its messages use their own transport: they must not
 * delay the messages of `pimcore_core`, and the workers that transcode can be scaled or placed on their own.
 */
class VideoConvertTransportTest extends TestCase
{
    private const TRANSPORT = 'pimcore_video_convert';

    /**
     * @var array<string, mixed>
     */
    private array $messengerConfig;

    protected function setUp(): void
    {
        parent::setUp();

        $config = Yaml::parseFile(__DIR__ . '/../../../bundles/CoreBundle/config/pimcore/default.yaml', Yaml::PARSE_CONSTANT);
        $this->messengerConfig = $config['framework']['messenger'];
    }

    public function testVideoConvertMessageIsRoutedToItsOwnTransport(): void
    {
        $this->assertSame(
            self::TRANSPORT,
            $this->messengerConfig['routing'][VideoConvertMessage::class]
        );
    }

    public function testTheTransportIsDeclaredWithTheDefaultDsnPrefix(): void
    {
        $this->assertSame(
            '%pimcore.messenger.transport_dsn_prefix%' . self::TRANSPORT,
            $this->messengerConfig['transports'][self::TRANSPORT]
        );
    }

    public function testTheTransportIsReportedByTheQueueTelemetry(): void
    {
        $namedQueues = (new ReflectionClassConstant(QueueCollector::class, 'NAMED_QUEUES'))->getValue();

        $this->assertContains(self::TRANSPORT, $namedQueues);
    }
}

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

namespace Pimcore\Tests\Unit\ApplicationLoggerBundle;

use Pimcore\Bundle\ApplicationLoggerBundle\ApplicationLogger;
use Pimcore\Model\Asset;
use Pimcore\Model\DataObject;
use Pimcore\Model\Document;
use Pimcore\Model\Element\ElementInterface;
use Pimcore\Tests\Support\Test\TestCase;
use Psr\Log\AbstractLogger;
use RuntimeException;
use Stringable;

/**
 * The exception helpers have to accept the same related elements as `setRelatedObject()` and `log()`:
 * data objects, assets and documents.
 *
 * @internal
 */
final class ApplicationLoggerTest extends TestCase
{
    /**
     * @dataProvider relatedElementProvider
     */
    public function testLogExceptionAcceptsRelatedElement(ElementInterface $element, string $expectedType): void
    {
        $writer = $this->createRecordingLogger();
        $logger = new ApplicationLogger();
        $logger->addWriter($writer);

        $logger->logException('Oh no!', new RuntimeException('failed'), 'error', $element, 'test');

        $this->assertCount(1, $writer->records);
        $this->assertSame('Oh no! : failed', $writer->records[0]['message']);
        $this->assertSame(42, $writer->records[0]['context']['relatedObject']);
        $this->assertSame($expectedType, $writer->records[0]['context']['relatedObjectType']);
    }

    /**
     * @dataProvider relatedElementProvider
     */
    public function testLogExceptionObjectAcceptsRelatedElement(ElementInterface $element, string $expectedType): void
    {
        $writer = $this->createRecordingLogger();
        $logger = new ApplicationLogger();
        $logger->addWriter($writer);

        ApplicationLogger::logExceptionObject($logger, 'Oh no!', new RuntimeException('failed'), 'error', $element);

        $this->assertCount(1, $writer->records);
        $this->assertSame('Oh no! : failed', $writer->records[0]['message']);
        $this->assertSame(42, $writer->records[0]['context']['relatedObject']);
        $this->assertSame($expectedType, $writer->records[0]['context']['relatedObjectType']);
    }

    public static function relatedElementProvider(): array
    {
        $object = new DataObject\Folder();
        $object->setId(42);

        $asset = new Asset();
        $asset->setId(42);

        $document = new Document\Page();
        $document->setId(42);

        return [
            'data object' => [$object, 'object'],
            'asset' => [$asset, 'asset'],
            'document' => [$document, 'document'],
        ];
    }

    private function createRecordingLogger(): AbstractLogger
    {
        return new class() extends AbstractLogger {
            public array $records = [];

            public function log($level, string|Stringable $message, array $context = []): void
            {
                $this->records[] = ['level' => $level, 'message' => (string) $message, 'context' => $context];
            }
        };
    }
}

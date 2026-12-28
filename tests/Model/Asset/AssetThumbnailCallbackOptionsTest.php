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

namespace Pimcore\Tests\Model\Asset;

use Pimcore\Model\Asset\Image;
use Pimcore\Model\Asset\Image\Thumbnail\Config;
use Pimcore\Tests\Support\Test\TestCase;
use Pimcore\Tests\Support\Util\TestHelper;

/**
 * The thumbnail callback options (imgCallback, pictureCallback, sourceCallback) accept closures only.
 */
final class AssetThumbnailCallbackOptionsTest extends TestCase
{
    private const CONFIG_NAME = 'assettest_callback_options';

    private static int $calls = 0;

    private Image $testAsset;

    protected function setUp(): void
    {
        parent::setUp();

        self::$calls = 0;
        $this->testAsset = TestHelper::createImageAsset('', null, true, 'assets/images/image1.jpg');

        TestHelper::clearThumbnailConfiguration(self::CONFIG_NAME);
        $config = new Config();
        $config->setName(self::CONFIG_NAME);
        $config->addItem('scaleByWidth', ['width' => 100], 'default');
        $config->addItem('scaleByWidth', ['width' => 50], '320w');
        $config->save(true);
    }

    protected function tearDown(): void
    {
        $this->testAsset->clearThumbnails(true);
        TestHelper::clearThumbnailConfiguration(self::CONFIG_NAME);

        parent::tearDown();
    }

    protected function needsDb(): bool
    {
        return true;
    }

    public static function record(array $attributes): array
    {
        self::$calls++;

        return $attributes;
    }

    public function recordInstance(array $attributes): array
    {
        self::$calls++;

        return $attributes;
    }

    private function thumbnail(): Image\Thumbnail
    {
        return $this->testAsset->getThumbnail(self::CONFIG_NAME, false);
    }

    public function testClosureCallbacksAreApplied(): void
    {
        $add = static function (array $attributes): array {
            $attributes['data-cb'] = 'applied';

            return $attributes;
        };

        $img = $this->thumbnail()->getImageTag(['imgCallback' => $add]);
        $this->assertStringContainsString('data-cb="applied"', $img);

        $picture = $this->thumbnail()->getHtml(['pictureCallback' => $add, 'sourceCallback' => $add]);
        $this->assertStringContainsString('<picture data-cb="applied">', $picture);
        $this->assertStringContainsString('data-cb="applied" />', $picture);
    }

    /**
     * @return array<string, array{0: mixed}>
     */
    public static function nonClosureProvider(): array
    {
        return [
            'static method string' => [self::class . '::record'],
            'static method array' => [[self::class, 'record']],
        ];
    }

    /**
     * @dataProvider nonClosureProvider
     */
    public function testNonClosureCallbacksAreIgnored(mixed $callback): void
    {
        $img = $this->thumbnail()->getImageTag(['imgCallback' => $callback]);
        $this->assertStringContainsString('<img ', $img);

        $picture = $this->thumbnail()->getHtml([
            'imgCallback' => $callback,
            'pictureCallback' => $callback,
            'sourceCallback' => $callback,
        ]);
        $this->assertStringContainsString('<picture', $picture);

        $this->assertSame(0, self::$calls);
    }

    public function testInstanceArrayCallableIsIgnored(): void
    {
        $callback = [$this, 'recordInstance'];

        $this->thumbnail()->getHtml([
            'imgCallback' => $callback,
            'pictureCallback' => $callback,
            'sourceCallback' => $callback,
        ]);

        $this->assertSame(0, self::$calls);
    }
}

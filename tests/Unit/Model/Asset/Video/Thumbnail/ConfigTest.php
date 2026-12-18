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

namespace Pimcore\Tests\Unit\Model\Asset\Video\Thumbnail;

use InvalidArgumentException;
use Pimcore\Model\Asset\Video\Thumbnail\Config;
use Pimcore\Tests\Support\Test\TestCase;

/**
 * @internal
 */
class ConfigTest extends TestCase
{
    private const BAD = '.5:0,metadata=mode=print:file=/tmp/x';

    public function testValidEffectIsStored(): void
    {
        $config = new Config();
        $this->assertTrue($config->addItem('colorChannelMixer', ['effect' => '.393:.769:.189'], 'mobile'));
        $this->assertTrue($config->addItem('colorChannelMixer', ['effect' => '.393:.769:.189']));
        $this->assertTrue($config->addItemAt(0, 'colorChannelMixer', ['effect' => '1:0']));
        $this->assertTrue($config->addItem('resize', ['width' => 10, 'height' => 10]));
    }

    public function testInvalidEffectIsRejected(): void
    {
        foreach ([null, 'mobile'] as $media) {
            $config = new Config();

            try {
                $config->addItem('colorChannelMixer', ['effect' => self::BAD], $media);
                $this->fail('Expected InvalidArgumentException');
            } catch (InvalidArgumentException) {
                $this->assertSame([], $config->getItems());
            }
        }
    }

    public function testInvalidEffectIsRejectedByAddItemAt(): void
    {
        $config = new Config();
        $this->expectException(InvalidArgumentException::class);
        $config->addItemAt(0, 'colorChannelMixer', ['effect' => self::BAD]);
    }

    public function testInvalidEffectViaItemsSetterIsRejectedBeforePersisting(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $config = new Config();
        $config->setName('regression_items');
        $config->setItems([['method' => 'colorChannelMixer', 'arguments' => ['effect' => self::BAD]]]);
        $config->save();
    }

    public function testInvalidEffectViaMediasSetterIsRejectedBeforePersisting(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $config = new Config();
        $config->setName('regression_medias');
        $config->setMedias([
            'mobile' => [['method' => 'colorChannelMixer', 'arguments' => ['effect' => self::BAD]]],
        ]);
        $config->save();
    }
}

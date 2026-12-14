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

namespace Pimcore\Tests\Unit\Video\Adapter;

use InvalidArgumentException;
use Pimcore\Tests\Support\Test\TestCase;
use Pimcore\Video\Adapter\Ffmpeg;
use ReflectionProperty;

/**
 * @internal
 */
class FfmpegTest extends TestCase
{
    /**
     * @return array<int, string>
     */
    private function filters(Ffmpeg $adapter): array
    {
        return (new ReflectionProperty(Ffmpeg::class, 'videoFilter'))->getValue($adapter);
    }

    public function testValidEffectsAreAdded(): void
    {
        foreach (['1', '-0.5', '.5', '.393:.769:.189:0:.349:.686:.168:0:.272:.534:.131'] as $effect) {
            $adapter = new Ffmpeg();
            $adapter->colorChannelMixer($effect);
            $this->assertSame(['colorchannelmixer=' . $effect], $this->filters($adapter));
        }
    }

    public function testEmptyEffectAddsNothing(): void
    {
        $adapter = new Ffmpeg();
        $adapter->colorChannelMixer(null);
        $adapter->colorChannelMixer('');
        $this->assertSame([], $this->filters($adapter));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalidEffects(): array
    {
        return [
            'extra filter' => ['.5:0,metadata=mode=print:file=/tmp/x'],
            'comma' => ['1,2'],
            'named option' => ['rr=0.5'],
            'bracket' => ['1[out]'],
            'semicolon' => ['1;2'],
            'whitespace' => ['1 2'],
            'newline' => ["1\n2"],
            'letters' => ['abc'],
            'trailing newline' => ["1:2\n"],
        ];
    }

    /**
     * @dataProvider invalidEffects
     */
    public function testInvalidEffectIsRejected(string $effect): void
    {
        $adapter = new Ffmpeg();

        try {
            $adapter->colorChannelMixer($effect);
            $this->fail('Expected InvalidArgumentException');
        } catch (InvalidArgumentException) {
            $this->assertSame([], $this->filters($adapter));
        }
    }
}

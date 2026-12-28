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

namespace Pimcore\Tests\Unit\Encryption;

use Defuse\Crypto\Crypto;
use Defuse\Crypto\Key;
use Pimcore\Encryption\EncryptionKeyProvider;
use Pimcore\Encryption\PayloadRewriter;
use Pimcore\Tests\Support\Test\TestCase;

class PayloadRewriterTest extends TestCase
{
    private Key $old;

    private Key $new;

    private EncryptionKeyProvider $provider;

    protected function setUp(): void
    {
        parent::setUp();
        $this->old = Key::createNewRandomKey();
        $this->new = Key::createNewRandomKey();
        $this->provider = new EncryptionKeyProvider(
            null,
            $this->new->saveToAsciiSafeString() . ',' . $this->old->saveToAsciiSafeString()
        );
    }

    private function payloadWith(string ...$plains): string
    {
        $slots = '';
        foreach ($plains as $plain) {
            $cipher = Crypto::encrypt($plain, $this->old, true);
            $slots .= sprintf('s:5:"label";s:12:"' . "\0*\0" . 'encrypted";s:%d:"%s";', strlen($cipher), $cipher);
        }

        return 'a:1:{i:0;' . PayloadRewriter::MARKER . ':2:{' . $slots . '}}';
    }

    public function testASlotIsRewrittenUnderTheCurrentKeyAtTheSameLength(): void
    {
        $payload = $this->payloadWith('first', 'second');
        $result = (new PayloadRewriter($this->provider))->rewriteSerialized($payload);

        $this->assertNull($result->failure);
        $this->assertSame(2, $result->rewritten);
        $this->assertSame(strlen($payload), strlen($result->value));
        $this->assertNotSame($payload, $result->value);

        preg_match_all('/s:12:"\x00\*\x00encrypted";s:(\d+):"/', $result->value, $m, PREG_OFFSET_CAPTURE);
        $start = $m[0][0][1] + strlen($m[0][0][0]);
        $cipher = substr($result->value, $start, (int) $m[1][0][0]);
        $this->assertSame('first', Crypto::decrypt($cipher, $this->new, true));
    }

    public function testAnotherRunFindsEverySlotCurrent(): void
    {
        $rewriter = new PayloadRewriter($this->provider);
        $once = $rewriter->rewriteSerialized($this->payloadWith('first'));
        $again = $rewriter->rewriteSerialized($once->value);

        $this->assertSame(0, $again->rewritten);
        $this->assertSame(1, $again->current);
        $this->assertSame($once->value, $again->value);
    }

    public function testAPatchThatDoesNotReadBackLeavesThePayloadByteIdentical(): void
    {
        $rewriter = new class($this->provider) extends PayloadRewriter {
            protected function encryptUnderCurrentKey(string $plain, bool $rawBinary, string $namespace): string
            {
                return parent::encryptUnderCurrentKey(str_repeat('x', strlen($plain)), $rawBinary, $namespace);
            }
        };
        $payload = $this->payloadWith('first', 'second');
        $result = $rewriter->rewriteSerialized($payload);

        $this->assertNotNull($result->failure);
        $this->assertSame($payload, $result->value);
        $this->assertSame(0, $result->rewritten);
    }

    public function testAHexContainerValueKeepsItsLength(): void
    {
        $hex = Crypto::encrypt('hex-value', $this->old);
        $stored = 'a:1:{s:3:"foo";s:' . strlen($hex) . ':"' . $hex . '";}';
        $result = (new PayloadRewriter($this->provider))->rewriteValue($stored, false);

        $this->assertNull($result->failure);
        $this->assertSame(1, $result->rewritten);
        $this->assertSame(strlen($stored), strlen($result->value));
        $this->assertStringNotContainsString($hex, $result->value);
    }

    public function testAValueNoKeyOfTheRingReadsIsLeftAloneAndReported(): void
    {
        $foreign = Crypto::encrypt('x', Key::createNewRandomKey(), true);
        $result = (new PayloadRewriter($this->provider))->rewriteValue($foreign, true);

        $this->assertNotNull($result->failure);
        $this->assertSame($foreign, $result->value);
        $this->assertSame(['unknown' => 1], $result->keysBefore);
    }
}

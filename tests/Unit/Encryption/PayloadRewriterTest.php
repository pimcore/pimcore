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
use Pimcore\Model\DataObject\Classificationstore\Engine\DocumentEngine;
use Pimcore\Tests\Support\Test\TestCase;
use ReflectionClass;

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

    /**
     * The marker says the payload holds an encrypted field; a slot says where its ciphertext is. A
     * marked field whose slot cannot be read must not come back as a payload that holds nothing: the
     * sweep counts that as already current, adds no dependency for it, and an operator retires the key
     * on a count that never looked at it.
     */
    public function testAMarkedFieldWithNoReadableSlotIsReportedRatherThanCountedAsCurrent(): void
    {
        $payload = 'a:1:{i:0;' . PayloadRewriter::MARKER . ':2:{s:5:"label";s:12:"'
            . "\0*\0" . 'encrypted";s:5:"xxxxx";}}';
        $result = (new PayloadRewriter($this->provider))->rewriteSerialized($payload);

        $this->assertNotNull($result->failure);
        $this->assertStringContainsString('no readable ciphertext slot', (string) $result->failure);
        $this->assertSame($payload, $result->value);
        $this->assertSame(0, $result->current);
    }

    /**
     * And the case that is NOT that one: a field that held nothing is serialized as an object with zero
     * properties ({@see \Pimcore\Model\DataObject\Data\EncryptedField::__sleep()} returns `[]`), which
     * is the ordinary content of most payloads and carries no ciphertext at all.
     */
    public function testAnEmptyEncryptedFieldIsNotAFailure(): void
    {
        $payload = 'a:1:{i:0;' . PayloadRewriter::MARKER . ':0:{}}';
        $result = (new PayloadRewriter($this->provider))->rewriteSerialized($payload);

        $this->assertNull($result->failure);
        $this->assertSame($payload, $result->value);
        $this->assertSame(0, $result->rewritten);
        $this->assertSame([], $result->keysBefore);
    }

    /**
     * A classification store document carries the plain values of the group's other keys beside the
     * encrypted ones, so a value that merely LOOKS like ciphertext - a user-controlled string beginning
     * with `def50200` - must not be read as any: it is not the sweep's to rewrite, and handing it to the
     * decryption fails a row that is perfectly valid.
     */
    public function testOnlyTheEncryptedEntriesOfADocumentAreRewritten(): void
    {
        $cipher = Crypto::encrypt('secret', $this->old);
        $mimic = 'def50200' . str_repeat('ab', 120);
        $document = (string) json_encode([
            'v' => 1,
            'k' => [
                7 => [['d' => ['value' => $cipher, 'value2' => null]]],
                9 => [['d' => $mimic]],
            ],
        ], JSON_THROW_ON_ERROR);

        $rewriter = new PayloadRewriter($this->provider);
        $result = $rewriter->rewriteDocument($document);

        $this->assertNull($result->failure);
        $this->assertSame(1, $result->rewritten);
        $this->assertStringContainsString($mimic, $result->value, 'a plain value is not the sweep to rewrite');
        $this->assertStringNotContainsString($cipher, $result->value);

        // and the second run over the rewritten document finds it current and hands the bytes back
        $again = $rewriter->rewriteDocument($result->value);
        $this->assertSame(0, $again->rewritten);
        $this->assertSame(1, $again->current);
        $this->assertSame($result->value, $again->value);
    }

    /**
     * The other half of the test above: an entry INSIDE the structure, carrying ciphertext in the two
     * members the classification store marshaller packs it into, in a variant the entry test does not
     * read - here one member too many. Passing it over counts a live value under no key at all, which
     * is the number the retired key is dropped on, so it is failed rather than skipped.
     *
     * The plain value of an ordinary key is not that case and must stay untouched whatever it looks
     * like, which is what {@see self::testOnlyTheEncryptedEntriesOfADocumentAreRewritten()} pins: the
     * two are told apart by where the ciphertext sits, not by the entry being unreadable.
     */
    public function testAnEntryHoldingCiphertextInAShapeThisVersionDoesNotReadIsAFailure(): void
    {
        $cipher = Crypto::encrypt('secret', $this->old);
        $document = (string) json_encode([
            'v' => 1,
            'k' => [7 => [['d' => ['value' => $cipher, 'value2' => null, 'value3' => null]]]],
        ], JSON_THROW_ON_ERROR);

        $result = (new PayloadRewriter($this->provider))->rewriteDocument($document);

        $this->assertNotNull($result->failure);
        $this->assertSame($document, $result->value, 'a document that could not be read is not rewritten');
        $this->assertSame(0, $result->rewritten);
        $this->assertSame(0, $result->current, 'and nothing in it is reported as already current');
    }

    public function testADocumentHoldingCiphertextOutsideItsStructureIsAFailure(): void
    {
        $document = (string) json_encode(['somethingElse' => Crypto::encrypt('secret', $this->old)], JSON_THROW_ON_ERROR);
        $result = (new PayloadRewriter($this->provider))->rewriteDocument($document);

        $this->assertNotNull($result->failure);
        $this->assertSame($document, $result->value);
    }

    public function testAnEmptyDocumentNeedsNoKey(): void
    {
        $result = (new PayloadRewriter($this->provider))->rewriteDocument('{}');

        $this->assertNull($result->failure);
        $this->assertSame('{}', $result->value);
        $this->assertSame([], $result->keysBefore);
    }

    /**
     * The members this class addresses a document by are the engine's own, which are private there. A
     * rename of one of them has to fail HERE: the sweep would otherwise walk a document and find no
     * encrypted entry in it, and report every value of it as needing no key.
     */
    public function testTheDocumentMembersMatchTheDocumentEngine(): void
    {
        $engine = new ReflectionClass(DocumentEngine::class);
        $rewriter = new ReflectionClass(PayloadRewriter::class);

        $this->assertSame($engine->getConstant('KEYS_MEMBER'), $rewriter->getConstant('DOCUMENT_KEYS_MEMBER'));
        $this->assertSame($engine->getConstant('VALUE_QUALIFIER'), $rewriter->getConstant('DOCUMENT_VALUE_QUALIFIER'));
        $this->assertSame($engine->getConstant('ENVELOPE_QUALIFIER'), $rewriter->getConstant('DOCUMENT_ENVELOPE_QUALIFIER'));
        $this->assertSame(
            [$engine->getConstant('COLUMN_MEMBER'), $engine->getConstant('SECOND_COLUMN_MEMBER')],
            $rewriter->getConstant('DOCUMENT_COLUMN_MEMBERS')
        );
    }
}

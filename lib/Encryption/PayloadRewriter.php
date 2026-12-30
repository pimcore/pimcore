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

namespace Pimcore\Encryption;

use Defuse\Crypto\Crypto;
use Exception;

/**
 * Re-encrypts ciphertext in place under the current key. Defuse ciphertext has the same length under
 * every key, so a rewritten value fits where the old one was and the `s:LEN:` prefix of a serialized
 * payload stays valid. Every patched value is decrypted again before it is accepted.
 *
 * @internal
 */
class PayloadRewriter
{
    public const MARKER = 'O:44:"Pimcore\Model\DataObject\Data\EncryptedField"';

    private const UNKNOWN_KEY = 'unknown';

    // the `encrypted` property of Data\EncryptedField, followed by its raw binary ciphertext
    private const SLOT_PATTERN = '/s:12:"\x00\*\x00encrypted";s:(\d+):"(?=\xDE\xF5\x02\x00)/';

    private const HEX_PATTERN = '/def50200[0-9a-f]+/';

    /**
     * The members of a classification store document this class addresses a value by. They mirror the
     * private constants of {@see \Pimcore\Model\DataObject\Classificationstore\Engine\DocumentEngine},
     * which are asserted against these in
     * {@see \Pimcore\Tests\Unit\Encryption\PayloadRewriterTest::testTheDocumentMembersMatchTheDocumentEngine()}
     * so that a rename there is a failing test here rather than a sweep that reads nothing.
     */
    private const DOCUMENT_KEYS_MEMBER = 'k';

    private const DOCUMENT_VALUE_QUALIFIER = 'd';

    private const DOCUMENT_ENVELOPE_QUALIFIER = 'j';

    /** @var list<string> the two members a classificationstore marshaller packs ciphertext into */
    private const DOCUMENT_COLUMN_MEMBERS = ['value', 'value2'];

    public function __construct(private readonly EncryptionKeyProvider $provider)
    {
    }

    public function hasMarker(string $payload): bool
    {
        return str_contains($payload, self::MARKER);
    }

    /**
     * Rewrites every encrypted slot of a version or recycle bin payload, or none of them.
     */
    public function rewriteSerialized(string $payload, string $namespace = EncryptionKeyProvider::CORE_NAMESPACE): RewriteResult
    {
        $state = new SlotCounts();
        $slots = preg_match_all(self::SLOT_PATTERN, $payload, $matches, PREG_OFFSET_CAPTURE);

        // a scan that did not run found no ciphertext, which is indistinguishable from a payload that
        // holds none - and this is the one code path whose answer is "is anything still under the old
        // key". It is reported as a failure, never as already current.
        if ($slots === false) {
            return $this->failed($payload, $state, 'the payload could not be scanned: ' . preg_last_error_msg());
        }

        $unaccounted = $this->markedFieldsWithoutASlot($payload, $slots);
        if ($unaccounted === null) {
            return $this->failed($payload, $state, 'the payload could not be scanned: ' . preg_last_error_msg());
        }

        // The marker says the payload holds an EncryptedField; a slot is what says WHERE its ciphertext
        // is. A marked field whose slot this scan cannot find is the one case that must not read as
        // "holds nothing under an older key": `sweepPayload()` counts a payload with no slots as
        // already current and adds no dependency, which is the number the retired key is dropped on.
        // A field that was serialized EMPTY is not that case and is not failed here - it carries no
        // ciphertext at all, and {@see \Pimcore\Model\DataObject\Data\EncryptedField::__sleep()} writes
        // it as an object with zero properties, which is why the two are told apart by the property
        // count rather than by the marker.
        if ($unaccounted > 0) {
            return $this->failed($payload, $state, sprintf(
                '%d encrypted field(s) of the payload carry no readable ciphertext slot',
                $unaccounted
            ));
        }

        $patched = '';
        $position = 0;

        for ($i = 0; $i < $slots; $i++) {
            $start = $matches[0][$i][1] + strlen($matches[0][$i][0]);
            $length = (int) $matches[1][$i][0];
            $ciphertext = substr($payload, $start, $length);

            if (strlen($ciphertext) !== $length || substr($payload, $start + $length, 2) !== '";') {
                return $this->failed($payload, $state, 'a ciphertext slot does not match its declared length');
            }

            try {
                $new = $this->rewriteCiphertext($ciphertext, true, $namespace, $state);
            } catch (Exception $e) {
                return $this->failed($payload, $state, $e->getMessage());
            }

            $patched .= substr($payload, $position, $start - $position) . $new;
            $position = $start + $length;
        }

        return new RewriteResult(
            $patched . substr($payload, $position),
            $state->rewritten,
            $state->current,
            $state->before,
            $state->after
        );
    }

    /**
     * Rewrites a stored column value: the ciphertext itself, or - for a hex encoded container - every
     * hex ciphertext inside it.
     *
     * A container whose structure says which of its members are encrypted is read through that
     * structure instead, {@see self::rewriteDocument()}. A block column is not one of those: an
     * encrypted field nested in a block's localized fields is stored as a bare value under its field
     * key ({@see \Pimcore\DataObject\BlockDataMarshaller\Localizedfields::marshal()}), with nothing in
     * the column that says which key that is, so the ciphertext itself is what finds it.
     */
    public function rewriteValue(
        string $stored,
        bool $rawBinary,
        string $namespace = EncryptionKeyProvider::CORE_NAMESPACE
    ): RewriteResult {
        $state = new SlotCounts();

        try {
            if ($rawBinary) {
                $value = $this->rewriteCiphertext($stored, true, $namespace, $state);
            } else {
                $value = preg_replace_callback(
                    self::HEX_PATTERN,
                    fn (array $m): string => $this->rewriteCiphertext($m[0], false, $namespace, $state),
                    $stored
                );

                // null is PCRE's failure, not "nothing matched": handing the input back would report a
                // row that was never read as one that holds no ciphertext at all
                if ($value === null) {
                    return $this->failed($stored, $state, 'the value could not be scanned: ' . preg_last_error_msg());
                }
            }
        } catch (Exception $e) {
            return $this->failed($stored, $state, $e->getMessage());
        }

        return new RewriteResult($value, $state->rewritten, $state->current, $state->before, $state->after);
    }

    /**
     * Rewrites the ciphertext a classification store DOCUMENT holds, and only that.
     *
     * The document carries every key of its group, and the keys that are not `encryptedField` store
     * their ordinary normalized value beside the encrypted ones
     * ({@see \Pimcore\Model\DataObject\Classificationstore\Engine\DocumentEngine}). A substring scan
     * over the whole document therefore reads a user-controlled plain string that begins with
     * `def50200` as ciphertext, which fails the row for a document that is perfectly valid. The
     * structure says which entry is encrypted, so it is parsed rather than scanned: an entry is
     * encrypted when it carries the envelope qualifier or when its value is the two-member pair a
     * classificationstore marshaller packs ciphertext into
     * ({@see \Pimcore\DataObject\ClassificationstoreDataMarshaller\EncryptedField::marshal()}), which
     * is the same test the engine reads the document back with. Anything else is left untouched -
     * unless it carries ciphertext in the two members that pair is packed into, which is the encrypted
     * shape in a variant this version cannot read rather than a plain value that looks like one,
     * {@see self::unreadableCiphertext()}.
     *
     * A shape this version does not read is a FAILURE rather than a row with nothing in it: reporting
     * it as current is what would let an operator retire a key a value still needs.
     */
    public function rewriteDocument(string $stored, string $namespace = EncryptionKeyProvider::CORE_NAMESPACE): RewriteResult
    {
        $state = new SlotCounts();
        $document = json_decode($stored, true);

        if (!is_array($document)) {
            return $this->failed($stored, $state, 'the document could not be decoded as JSON: ' . json_last_error_msg());
        }

        $keys = $document[self::DOCUMENT_KEYS_MEMBER] ?? null;
        if (!is_array($keys)) {
            // an empty document ({}) holds no entry at all and needs no key; one that carries
            // ciphertext without the member it is addressed through is a shape this cannot read
            return preg_match(self::HEX_PATTERN, $stored) === 1
                ? $this->failed($stored, $state, 'the document holds ciphertext outside the structure this version reads')
                : new RewriteResult($stored, 0, 0, [], []);
        }

        foreach ($keys as $keyId => $entries) {
            if (!is_array($entries)) {
                return $this->failed($stored, $state, sprintf('the entries of key %s are not a list', (string) $keyId));
            }

            foreach ($entries as $index => $entry) {
                if (!is_array($entry)) {
                    return $this->failed($stored, $state, sprintf('an entry of key %s is not an object', (string) $keyId));
                }

                if (!$this->entryIsEncrypted($entry)) {
                    $unreadable = $this->unreadableCiphertext($entry, (string) $keyId);
                    if ($unreadable !== null) {
                        return $this->failed($stored, $state, $unreadable);
                    }

                    continue;
                }

                $value = $entry[self::DOCUMENT_VALUE_QUALIFIER] ?? null;
                if (!is_array($value)) {
                    return $this->failed($stored, $state, sprintf(
                        'an encrypted entry of key %s does not hold the two members its ciphertext is stored in',
                        (string) $keyId
                    ));
                }

                foreach (self::DOCUMENT_COLUMN_MEMBERS as $member) {
                    if (!is_string($value[$member] ?? null) || $value[$member] === '') {
                        continue;
                    }

                    try {
                        $value[$member] = $this->rewriteCiphertext($value[$member], false, $namespace, $state);
                    } catch (Exception $e) {
                        return $this->failed($stored, $state, $e->getMessage());
                    }
                }

                $document[self::DOCUMENT_KEYS_MEMBER][$keyId][$index][self::DOCUMENT_VALUE_QUALIFIER] = $value;
            }
        }

        if ($state->rewritten === 0) {
            // nothing moved, so the stored bytes are handed back as they are rather than re-encoded
            return new RewriteResult($stored, 0, $state->current, $state->before, $state->after);
        }

        try {
            // the shape the engine writes, so a document this rewrites still serializes to the one
            // string that save compares against {@see DocumentEngine::encodeDocument()}
            $encoded = json_encode($document, JSON_THROW_ON_ERROR);
        } catch (Exception $e) {
            return $this->failed($stored, $state, 'the rewritten document could not be encoded: ' . $e->getMessage());
        }

        return new RewriteResult($encoded, $state->rewritten, $state->current, $state->before, $state->after);
    }

    /**
     * The one place a ciphertext is written under the key: tests replace it to corrupt a patch.
     *
     * @throws Exception
     */
    protected function encryptUnderCurrentKey(string $plain, bool $rawBinary, string $namespace): string
    {
        return Crypto::encrypt($plain, $this->provider->getCurrentKey($namespace)->getKey(), $rawBinary);
    }

    /**
     * @throws Exception
     */
    private function rewriteCiphertext(string $ciphertext, bool $rawBinary, string $namespace, SlotCounts $state): string
    {
        $decrypted = $this->provider->decryptWithKeyId($ciphertext, $rawBinary, $namespace);
        $current = $this->provider->getCurrentKey($namespace);
        $state->before[$decrypted['keyId']] = ($state->before[$decrypted['keyId']] ?? 0) + 1;

        if ($decrypted['keyId'] === $current->getId()) {
            $state->current++;
            $state->after[$current->getId()] = ($state->after[$current->getId()] ?? 0) + 1;

            return $ciphertext;
        }

        $new = $this->encryptUnderCurrentKey($decrypted['plain'], $rawBinary, $namespace);

        if (strlen($new) !== strlen($ciphertext)) {
            throw new Exception('the rewritten ciphertext changed length');
        }

        // the patch is read back under the current key alone before it is accepted
        if (Crypto::decrypt($new, $current->getKey(), $rawBinary) !== $decrypted['plain']) {
            throw new Exception('the rewritten ciphertext does not decrypt back to its plaintext');
        }

        $state->rewritten++;
        $state->after[$current->getId()] = ($state->after[$current->getId()] ?? 0) + 1;

        return $new;
    }

    /**
     * Whether this entry holds ciphertext, by the test the engine reads it back with
     * {@see \Pimcore\Model\DataObject\Classificationstore\Engine\DocumentEngine::wasEncrypted()}: the
     * envelope qualifier, which only an `encryptedField` value ever carries, or the two-member pair no
     * other field type in a document normalizes to.
     *
     * @param array<array-key, mixed> $entry
     */
    private function entryIsEncrypted(array $entry): bool
    {
        if (($entry[self::DOCUMENT_ENVELOPE_QUALIFIER] ?? false) === true) {
            return true;
        }

        $value = $entry[self::DOCUMENT_VALUE_QUALIFIER] ?? null;
        if (!is_array($value) || count($value) !== 2) {
            return false;
        }

        foreach (self::DOCUMENT_COLUMN_MEMBERS as $member) {
            if (!array_key_exists($member, $value) || !(is_string($value[$member]) || $value[$member] === null)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Why an entry that is NOT read as encrypted may not be passed over, when that is the case.
     *
     * Skipping such an entry is right for everything a document legitimately holds, and
     * {@see self::rewriteDocument()} must keep doing it: a plain value of an ordinary key that merely
     * begins with `def50200` is not ciphertext, and reading it as any fails a row that is perfectly
     * valid. The value of such a key is what its type normalizes to, though - never the pair the
     * classification store encryption marshaller packs into - so an entry carrying ciphertext IN
     * THOSE MEMBERS while failing {@see self::entryIsEncrypted()} is not an ordinary value that looks
     * like one: it is the encrypted shape, in a variant this version cannot read, and it is counted
     * under no key at all. That is the one answer the sweep must never give, because a value it
     * reports as needing no key is a value the operator retires a key on.
     *
     * So the test is the MEMBERS rather than the whole entry: a scalar value is left alone whatever
     * it looks like, and only a structure holding ciphertext where the marshaller puts it is refused.
     *
     * @param array<array-key, mixed> $entry
     *
     * @return ?string the reason, or null when there is nothing in this entry to read
     */
    private function unreadableCiphertext(array $entry, string $keyId): ?string
    {
        $value = $entry[self::DOCUMENT_VALUE_QUALIFIER] ?? null;
        if (!is_array($value)) {
            return null;
        }

        foreach (self::DOCUMENT_COLUMN_MEMBERS as $member) {
            $member = $value[$member] ?? null;
            if (is_string($member) && preg_match(self::HEX_PATTERN, $member) === 1) {
                return sprintf(
                    'an entry of key %s holds ciphertext in the members a pair is stored in,'
                    . ' in a shape this version does not read',
                    $keyId
                );
            }
        }

        return null;
    }

    /**
     * How many EncryptedField objects of this payload were serialized WITH properties and still have no
     * ciphertext slot the scan could read.
     *
     * An object serialized with zero properties is a field that held nothing
     * ({@see \Pimcore\Model\DataObject\Data\EncryptedField::__sleep()} returns `[]` for an empty value),
     * so it is not counted: it carries no ciphertext and needs no key. Only the other direction is
     * reported - a slot the scan found in an object this does not recognise was rewritten and verified
     * like any other and is not a payload anybody has to look at.
     *
     * @return ?int null when the payload could not be scanned
     */
    private function markedFieldsWithoutASlot(string $payload, int $slots): ?int
    {
        $found = preg_match_all('/' . preg_quote(self::MARKER, '/') . ':(\d+):\{/', $payload, $objects);
        if ($found === false) {
            return null;
        }

        $withProperties = 0;
        foreach ($objects[1] as $properties) {
            if ((int) $properties > 0) {
                $withProperties++;
            }
        }

        return max(0, $withProperties - $slots);
    }

    private function failed(string $value, SlotCounts $state, string $reason): RewriteResult
    {
        // what could not be read is counted under no key; what was read stays under the key that read it
        $before = $state->before !== [] ? $state->before : [self::UNKNOWN_KEY => 1];

        return new RewriteResult($value, 0, 0, $before, $before, $reason);
    }
}

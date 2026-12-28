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

    private function failed(string $value, SlotCounts $state, string $reason): RewriteResult
    {
        // what could not be read is counted under no key; what was read stays under the key that read it
        $before = $state->before !== [] ? $state->before : [self::UNKNOWN_KEY => 1];

        return new RewriteResult($value, 0, 0, $before, $before, $reason);
    }
}

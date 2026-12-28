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

/**
 * What rewriting one stored value or one serialized payload under the current key did. When `failure`
 * is set, `value` is the input, byte for byte.
 *
 * @internal
 */
final class RewriteResult
{
    /**
     * @param array<string, int> $keysBefore the ids of the keys the ciphertexts were under, with counts
     * @param array<string, int> $keysAfter the ids of the keys they are under now, with counts
     */
    public function __construct(
        public readonly string $value,
        public readonly int $rewritten,
        public readonly int $current,
        public readonly array $keysBefore,
        public readonly array $keysAfter,
        public readonly ?string $failure = null,
    ) {
    }
}

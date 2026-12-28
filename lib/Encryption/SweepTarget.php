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
 * One column of ciphertext to visit. A target with a `skipReason` is read to be counted and never written.
 *
 * @internal
 */
final class SweepTarget
{
    /**
     * @param list<int> $keyIds restricts a classification store table to the keys that hold encrypted values
     * @param ?string $checksumColumn a column derived from the stored encoding, rewritten with it
     */
    public function __construct(
        public readonly SweepContainer $container,
        public readonly string $table,
        public readonly string $column,
        public readonly bool $rawBinary,
        public readonly array $keyIds = [],
        public readonly ?string $skipReason = null,
        public readonly ?string $checksumColumn = null,
    ) {
    }
}

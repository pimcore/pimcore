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

namespace Pimcore\Asset\StorageQueue;

/**
 * @internal
 */
interface StorageOperationQueueRepositoryInterface
{
    /**
     * @param bool $repointCoveredMoves a Move row normally repoints the pending rows whose target
     *        lies at or under its source (a logical re-move). A carve-out names a PHYSICAL source,
     *        which unrelated rows may target logically, so it is inserted without that step.
     */
    public function add(StorageOperation $operation, bool $repointCoveredMoves = true): void;

    /**
     * Repoints pending move rows whose target equals or lies under the moved prefix, dropping
     * resulting self-mappings; invalidates the has-operations cache (rows may be dropped).
     *
     * @param array<string, mixed>|null $copyOptions the options the repointing move was resolved
     *        with. A repointed row is applied against the NEW target, so it has to copy the way
     *        that later move would have; performed immediately, the second move's configuration
     *        is what governs the bytes' final resting place. An empty array clears the column,
     *        null leaves it untouched.
     */
    public function repointMoves(
        string $storage,
        string $movedPrefix,
        string $newPrefix,
        ?array $copyOptions = null
    ): void;

    /**
     * Move operations whose target prefix covers the logical path, most specific target first.
     *
     * @return StorageOperation[]
     */
    public function findCovering(string $storage, string $logicalPath): array;

    /**
     * Active move operations whose target prefix equals the given prefix or lies under it
     * (pattern-free comparison). Used for ancestor listings: a pending move's target may be a
     * descendant of a listed path even though nothing physically exists there yet.
     *
     * @return StorageOperation[]
     */
    public function findWithTargetUnder(string $storage, string $prefix): array;

    /**
     * Active move and delete operations whose source prefix equals the given path or is one of
     * its ancestors, most specific source first. A point lookup, bounded by the path depth and
     * not by the size of the queue.
     *
     * @return StorageOperation[]
     */
    public function findOperationsCoveringSource(string $storage, string $path): array;

    /**
     * Active move and delete operations whose source prefix lies strictly under the given prefix
     * (pattern-free comparison), shallowest source first. Used to find the rows a pending move
     * has to leave alone because a subfolder was carved out of it (or deleted after that).
     *
     * @return StorageOperation[]
     */
    public function findWithSourceUnder(string $storage, string $prefix): array;

    /**
     * Active move operations whose source prefix covers the given path (equal, or the path
     * starts with source_prefix . '/'), most specific source first. A key under a pending
     * move's source prefix may hold the only physical copy of the moved logical file - used to
     * guard literal writes from destroying it (Copilot round-3 finding, PR #19383).
     *
     * @return StorageOperation[]
     */
    public function findSourceCovering(string $storage, string $path): array;

    public function hasOperations(string $storage): bool;

    /**
     * All pending operations, ordered by id ascending (FIFO — load-bearing for processing order).
     *
     * @return StorageOperation[]
     */
    public function all(): array;

    public function findById(int $id): ?StorageOperation;

    public function remove(int $id): void;

    /**
     * Compare-and-delete: removes the row only if it still matches every given column (id,
     * storage, operation type, source prefix, target prefix) at the moment of the delete.
     * Guards against removing a row that live traffic mutated (repoint on re-move, conversion
     * to a delete on a covering delete) after the processor read it into memory but before it
     * finished applying it - the caller must reconcile and retry when this returns false.
     */
    public function removeIfUnchanged(StorageOperation $operation): bool;
}

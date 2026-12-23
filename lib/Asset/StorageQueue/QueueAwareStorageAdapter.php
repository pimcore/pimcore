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

use DateTimeImmutable;
use DateTimeInterface;
use League\Flysystem\CalculateChecksumFromStream;
use League\Flysystem\ChecksumProvider;
use League\Flysystem\Config;
use League\Flysystem\DirectoryAttributes;
use League\Flysystem\FileAttributes;
use League\Flysystem\FilesystemAdapter;
use League\Flysystem\UnableToGeneratePublicUrl;
use League\Flysystem\UnableToGenerateTemporaryUrl;
use League\Flysystem\UnableToMoveFile;
use League\Flysystem\UrlGeneration\PublicUrlGenerator;
use League\Flysystem\UrlGeneration\TemporaryUrlGenerator;

/**
 * Wraps a storage adapter so that pending storage operations (folder moves/deletes recorded in
 * the asset storage operation queue) stay transparent: reads resolve to the current physical
 * location, writes always target the literal key, and prefix moves/deletes become queue rows
 * instead of physical per-object work.
 *
 * @internal
 */
final class QueueAwareStorageAdapter implements FilesystemAdapter, PublicUrlGenerator, TemporaryUrlGenerator, ChecksumProvider
{
    use CalculateChecksumFromStream;

    /**
     * The resolved flysystem options a deferred copy has to reproduce. Everything else in a
     * resolved config (public urls, the deprecated flags) has no bearing on a copy.
     *
     * Spelled out rather than referenced as Config:: constants: 'retain_visibility' only gained
     * its constant in league/flysystem 3.24, and the lowest version this package supports is
     * 3.12. The string values are the wire format either way, and a config that predates the
     * option simply never carries it.
     *
     * Known limitation. An adapter may read further keys off the config it is handed - the S3
     * adapter forwards ACL, StorageClass, Metadata and friends - and those are not journalled
     * here, because the whole config cannot be enumerated on flysystem 3.12 (Config::toArray()
     * arrived in 3.20) and naming them would tie this class to one adapter. In practice nothing
     * is lost: storage-level adapter options are applied by the adapter itself on every call, so
     * a deferred copy still gets them, and the flysystem bundle offers no storage-level node for
     * the rest. Only an option passed per call, as $storage->move($a, $b, ['StorageClass' => ...]),
     * would be dropped when the move is deferred. Pimcore itself never does that.
     */
    private const COPY_OPTION_KEYS = [
        'visibility',
        'directory_visibility',
        'retain_visibility',
    ];

    public function __construct(
        private readonly FilesystemAdapter $inner,
        private readonly StorageOperationQueueRepositoryInterface $repository,
        private readonly string $storageName,
        private readonly bool $regeneratesOnMove = false,
        private readonly bool $enabled = true,
    ) {
    }

    public function fileExists(string $path): bool
    {
        if (!$this->enabled) {
            return $this->inner->fileExists($path);
        }

        return $this->inner->fileExists($this->resolveFilePath($path));
    }

    public function directoryExists(string $path): bool
    {
        if (!$this->enabled) {
            return $this->inner->directoryExists($path);
        }

        return $this->inner->directoryExists($this->resolveDirectoryPath($path));
    }

    public function write(string $path, string $contents, Config $config): void
    {
        if (!$this->enabled) {
            $this->inner->write($path, $contents, $config);

            return;
        }

        $this->materializeShadowedSource($path);
        $this->inner->write($path, $contents, $config);
    }

    public function writeStream(string $path, $contents, Config $config): void
    {
        if (!$this->enabled) {
            $this->inner->writeStream($path, $contents, $config);

            return;
        }

        $this->materializeShadowedSource($path);
        $this->inner->writeStream($path, $contents, $config);
    }

    // M3: resolveFilePath() picks a candidate path (literal or mapped) that exists at the time
    // of the check, but the processor run can drain that exact candidate between this check and
    // the read/readStream call below - an accepted, transient TOCTOU. It is never destructive
    // (the processor only removes a source once its copy at the target is verified) and a
    // retried read succeeds via the literal target once the row is fully applied.
    public function read(string $path): string
    {
        if (!$this->enabled) {
            return $this->inner->read($path);
        }

        return $this->inner->read($this->resolveFilePath($path));
    }

    public function readStream(string $path)
    {
        if (!$this->enabled) {
            return $this->inner->readStream($path);
        }

        return $this->inner->readStream($this->resolveFilePath($path));
    }

    public function delete(string $path): void
    {
        if (!$this->enabled) {
            $this->inner->delete($path);

            return;
        }

        if (!$this->repository->hasOperations($this->storageName)) {
            $this->inner->delete($path);

            return;
        }

        if ($this->inner->fileExists($path)) {
            $this->inner->delete($path);
        }

        // A stale mapped candidate left in place would resurrect once the literal is gone.
        foreach ($this->repository->findCovering($this->storageName, $path) as $operation) {
            $candidate = $this->mapToSource($path, $operation);
            // a carved-out candidate belongs to the nested row's logical path, not to this one
            if ($this->inner->fileExists($candidate) && !$this->isCarvedOut($candidate, $operation)) {
                $this->inner->delete($candidate);
            }
        }
    }

    public function deleteDirectory(string $path): void
    {
        if (!$this->enabled) {
            $this->inner->deleteDirectory($path);

            return;
        }

        $hasContent = $this->inner->directoryExists($path)
            || ($this->repository->hasOperations($this->storageName)
                && $this->inner->directoryExists($this->resolveDirectoryPath($path)));

        if (!$hasContent) {
            $this->inner->deleteDirectory($path); // contract-preserving no-op

            return;
        }

        // Always deferred when the feature is enabled - there is no "native failed" signal
        // for deletes, and deferring a local delete until the processor run is harmless.
        $this->tombstone($path);
    }

    public function createDirectory(string $path, Config $config): void
    {
        $this->inner->createDirectory($path, $config);
    }

    public function setVisibility(string $path, string $visibility): void
    {
        $this->inner->setVisibility($path, $visibility);
    }

    public function visibility(string $path): FileAttributes
    {
        if (!$this->enabled) {
            return $this->inner->visibility($path);
        }

        return $this->inner->visibility($this->resolveFilePath($path));
    }

    public function mimeType(string $path): FileAttributes
    {
        if (!$this->enabled) {
            return $this->inner->mimeType($path);
        }

        return $this->inner->mimeType($this->resolveFilePath($path));
    }

    public function lastModified(string $path): FileAttributes
    {
        if (!$this->enabled) {
            return $this->inner->lastModified($path);
        }

        return $this->inner->lastModified($this->resolveFilePath($path));
    }

    public function fileSize(string $path): FileAttributes
    {
        if (!$this->enabled) {
            return $this->inner->fileSize($path);
        }

        return $this->inner->fileSize($this->resolveFilePath($path));
    }

    public function listContents(string $path, bool $deep): iterable
    {
        if (!$this->enabled) {
            yield from $this->inner->listContents($path, $deep);

            return;
        }

        if (!$this->repository->hasOperations($this->storageName)) {
            yield from $this->inner->listContents($path, $deep);

            return;
        }

        $seenLogicalPaths = [];
        foreach ($this->inner->listContents($path, $deep) as $item) {
            $seenLogicalPaths[$item->path()] = true;
            yield $item;
        }

        foreach ($this->repository->findCovering($this->storageName, $path) as $operation) {
            $physicalPrefix = $this->mapToSource($path, $operation);
            if (!$this->inner->directoryExists($physicalPrefix)) {
                continue;
            }
            $carvedOut = $this->carvedOutPrefixes($operation);
            foreach ($this->inner->listContents($physicalPrefix, $deep) as $item) {
                if ($this->isUnderAny($item->path(), $carvedOut)) {
                    continue; // lives at a nested row's logical path now
                }
                $logicalPath = (string) $operation->getTargetPrefix()
                    . mb_substr($item->path(), mb_strlen($operation->getSourcePrefix()));
                if (isset($seenLogicalPaths[$logicalPath])) {
                    continue; // literal wins
                }
                $seenLogicalPaths[$logicalPath] = true;
                yield $item->withPath($logicalPath);
            }
        }

        // Ancestor synthesis: a pending move's target may be a descendant of the listed path
        // even though nothing physically exists there yet (e.g. A -> Archive/A, listing
        // 'Archive'). Rows whose target equals $path exactly are already surfaced by the
        // covering-merge above and are skipped here.
        foreach ($this->repository->findWithTargetUnder($this->storageName, $path) as $operation) {
            $target = (string) $operation->getTargetPrefix();
            if ($target === $path) {
                continue;
            }

            $relative = $path === '' ? $target : mb_substr($target, mb_strlen($path) + 1);
            $segments = explode('/', $relative);

            if ($deep) {
                $sourcePrefix = $operation->getSourcePrefix();
                if ($this->inner->directoryExists($sourcePrefix)) {
                    $carvedOut = $this->carvedOutPrefixes($operation);
                    foreach ($this->inner->listContents($sourcePrefix, true) as $item) {
                        if ($this->isUnderAny($item->path(), $carvedOut)) {
                            continue; // lives at a nested row's logical path now
                        }
                        $logicalPath = $target . mb_substr($item->path(), mb_strlen($sourcePrefix));
                        if (isset($seenLogicalPaths[$logicalPath])) {
                            continue; // literal wins
                        }
                        $seenLogicalPaths[$logicalPath] = true;
                        yield $item->withPath($logicalPath);
                    }
                }

                $ancestor = $path;
                foreach ($segments as $segment) {
                    $ancestor = $ancestor === '' ? $segment : $ancestor . '/' . $segment;
                    if (isset($seenLogicalPaths[$ancestor])) {
                        continue; // literal wins
                    }
                    $seenLogicalPaths[$ancestor] = true;
                    yield new DirectoryAttributes($ancestor);
                }
            } else {
                $firstSegment = $path === '' ? $segments[0] : $path . '/' . $segments[0];
                if (!isset($seenLogicalPaths[$firstSegment])) {
                    $seenLogicalPaths[$firstSegment] = true;
                    yield new DirectoryAttributes($firstSegment);
                }
            }
        }
    }

    public function move(string $source, string $destination, Config $config): void
    {
        if (!$this->enabled) {
            // Plain inner move: a prefix move on a backend without native directory rename
            // throws UnableToMoveFile, which propagates as-is - restoring the legacy core
            // fallback behavior instead of falling back to queueing (there may be no queue table).
            $this->inner->move($source, $destination, $config);

            return;
        }

        $resolvedSource = $this->resolveFilePath($source);
        // A path that answers fileExists() can still be a directory: marker-materializing
        // backends expose an explicitly created directory as a zero-byte object at its bare
        // key, and moving only that object would silently strand the whole subtree - such a
        // path must take the directory branch below. The check uses the resolved directory
        // view (own directoryExists()), so a source that exists purely through a pending
        // move mapping repoints instead of moving its relocated marker as a single file.
        if ($this->inner->fileExists($resolvedSource) && !$this->directoryExists($source)) {
            // single file: normal move, source possibly at its legacy location
            $this->materializeShadowedSource($destination);
            $this->inner->move($resolvedSource, $destination, $config);
            $this->cleanupOtherCandidates($source, $resolvedSource);

            return;
        }

        // prefix (directory) move
        $hasOperations = $this->repository->hasOperations($this->storageName);
        $literalDirectoryExists = $this->inner->directoryExists($source);
        // Only resolve via the queue when the literal doesn't already exist; resolveDirectoryPath
        // returns the input unchanged when nothing covers it, so a change in value is itself
        // proof that a covering candidate physically exists - no second directoryExists() needed.
        $resolvedDirectorySource = $literalDirectoryExists || !$hasOperations
            ? $source
            : $this->resolveDirectoryPath($source);
        $directoryExists = $literalDirectoryExists || $resolvedDirectorySource !== $source;

        if (!$directoryExists) {
            throw UnableToMoveFile::fromLocationTo($source, $destination);
        }

        $movedNatively = false;
        if ($literalDirectoryExists) {
            try {
                $this->inner->move($source, $destination, $config);
                // Trust the native rename only if it actually emptied the source: a marker-
                // materializing backend "succeeds" after moving just the zero-byte object at
                // the bare key while the subtree stays behind - that must queue instead.
                $movedNatively = !$this->inner->directoryExists($source);
            } catch (UnableToMoveFile) {
                // backend cannot rename directories - fall through to queueing
            }
        }

        if ($movedNatively) {
            if ($hasOperations) {
                // Legacy rows still pointing at this prefix must follow along so lookups stay
                // flat; a genuinely empty destination would drop to a self-mapping and vanish.
                $this->repository->repointMoves(
                    $this->storageName,
                    $source,
                    $destination,
                    $this->copyOptions($config) ?? []
                );
                $this->carveOutOfAncestorMove($source, $destination, $config);
            }

            return; // native rename moved everything physically - never insert a row
        }

        if ($this->regeneratesOnMove) {
            // Derived, regenerable content (thumbnails, asset_cache): don't translate reads for
            // the pending window at all - tombstone the source prefix so the processor sweeps
            // the stale renditions, and let fresh ones regenerate on demand at their new,
            // literal paths through the standard deferred-thumbnail mechanism.
            $this->tombstone($source);

            return;
        }

        if (!$literalDirectoryExists) {
            // The source exists purely through pending mappings (a re-move of a not-yet-drained
            // subtree) - nothing literal sits under $source to move physically. repointMoves()
            // redirects the existing rows covering $source onto the new target directly; a Move
            // row for $source itself would be vacuous and would wrongly shadow whatever gets
            // (re-)created at $source afterwards.
            if ($hasOperations) {
                $this->repository->repointMoves(
                    $this->storageName,
                    $source,
                    $destination,
                    $this->copyOptions($config) ?? []
                );
                $this->carveOutOfAncestorMove($source, $destination, $config);
            }

            return;
        }

        // The subfolder may ALSO hold content that only exists through an ancestor's pending move
        // (literal writes into a pending target): carve that out first, so the literal row below
        // is the newer one of the pair and wins a same-name conflict at the destination.
        if ($hasOperations) {
            $this->carveOutOfAncestorMove($source, $destination, $config);
        }

        // Queue the operation: literal content exists under the source but the backend could not
        // (or did not attempt to) move it physically, so reads/writes must be translated until
        // the processor catches up.
        $this->repository->add(new StorageOperation(
            null,
            $this->storageName,
            StorageOperationType::Move,
            $source,
            $destination,
            new DateTimeImmutable(),
            $this->copyOptions($config),
        ));
    }

    /**
     * Source prefixes of the pending rows carved out of $operation by a rename or move of a
     * subfolder: their content lives at the nested row's logical path, so the ancestor row must
     * not resolve (or clean up) the old path through them. Only rows not newer than $operation
     * count, a later nested row is an ordinary operation on a reused source namespace.
     *
     * @return list<string>
     */
    private function carvedOutPrefixes(StorageOperation $operation): array
    {
        $prefixes = [];
        foreach ($this->repository->findWithSourceUnder($this->storageName, $operation->getSourcePrefix()) as $nested) {
            if ($nested->getCreatedAt() <= $operation->getCreatedAt()) {
                $prefixes[] = $nested->getSourcePrefix();
            }
        }

        return $prefixes;
    }

    /**
     * Point lookup (the rows covering this one path), so a foreground read or delete does not
     * hydrate every carve-out below the ancestor.
     */
    private function isCarvedOut(string $physicalPath, StorageOperation $operation): bool
    {
        foreach ($this->repository->findOperationsCoveringSource($this->storageName, $physicalPath) as $nested) {
            if ($nested->getId() !== $operation->getId()
                && str_starts_with($nested->getSourcePrefix(), $operation->getSourcePrefix() . '/')
                && $nested->getCreatedAt() <= $operation->getCreatedAt()
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<string> $prefixes
     */
    private function isUnderAny(string $path, array $prefixes): bool
    {
        foreach ($prefixes as $prefix) {
            if ($path === $prefix || str_starts_with($path, $prefix . '/')) {
                return true;
            }
        }

        return false;
    }

    /**
     * repointMoves() only follows rows whose TARGET is the moved prefix or lies under it. A subtree
     * that sits below a pending move's target (A -> B pending, B/sub renamed) is covered by an
     * ANCESTOR row instead, so it has to be carved out of that row with a row of its own - from
     * the physical location the content is still at, to the new logical one.
     */
    private function carveOutOfAncestorMove(string $source, string $destination, Config $config): void
    {
        // A subfolder can be covered by several rows at once (literal writes into a pending target
        // next to mapped content, or two moves onto the same target): carve out EVERY physical
        // source, least specific first so the most specific row ends up with the highest id and
        // keeps winning a same-name conflict at the destination.
        $carveOuts = [];
        foreach ($this->repository->findCovering($this->storageName, $source) as $operation) {
            $physicalSource = $this->mapToSource($source, $operation);
            if ($operation->getTargetPrefix() === $source
                || !$this->inner->directoryExists($physicalSource)
                || $this->isCarvedOut($physicalSource, $operation)
            ) {
                continue;
            }

            // repointMoves() may just have pointed an earlier carve-out of this very subtree at
            // the destination: the ancestor row would carve out a second, identical row
            foreach ($this->repository->findCovering($this->storageName, $destination) as $existing) {
                if ($existing->getSourcePrefix() === $physicalSource && $existing->getTargetPrefix() === $destination) {
                    continue 2;
                }
            }

            $carveOuts[$physicalSource] ??= new StorageOperation(
                null,
                $this->storageName,
                StorageOperationType::Move,
                $physicalSource,
                $destination,
                $operation->getCreatedAt(),
                $this->copyOptions($config) ?? $operation->getCopyOptions(),
            );
        }

        foreach (array_reverse($carveOuts) as $carveOut) {
            // physical source: rows that merely TARGET it logically (a reused namespace) stay put
            $this->repository->add($carveOut, false);
        }
    }

    /**
     * The visibility settings the processor needs to copy the way this move would have.
     *
     * Filesystem::move() resolves the storage's configuration before calling the adapter, so
     * $config already carries the effective values. The processor works on the inner adapter and
     * therefore never sees that configuration, and a bare Config() leaves the adapter on
     * retain_visibility=true - reading the source object's ACL before every copy, which costs a
     * request per file on object storage and fails outright on backends that do not serve it.
     *
     * Only the copy-relevant keys are kept; the rest of a resolved config (public urls, the
     * deprecated flags) has no bearing on a copy and does not belong in the queue.
     *
     * @return array<string, mixed>|null null when the storage configures none of them
     */
    private function copyOptions(Config $config): ?array
    {
        // Read key by key instead of Config::toArray(), which only exists from
        // league/flysystem 3.20 while this package still supports 3.12.
        $options = [];
        foreach (self::COPY_OPTION_KEYS as $key) {
            $value = $config->get($key);
            if ($value !== null) {
                $options[$key] = $value;
            }
        }

        return $options === [] ? null : $options;
    }

    /**
     * Enqueues a Delete tombstone for $prefix on this storage.
     */
    private function tombstone(string $prefix): void
    {
        $this->repository->add(new StorageOperation(
            null,
            $this->storageName,
            StorageOperationType::Delete,
            $prefix,
            null,
            new DateTimeImmutable(),
        ));
    }

    /**
     * After a single-file move has vacated $logicalPath, remove any other physical objects that
     * would still resolve to it (a shadowed literal, or another covering move's candidate) so the
     * vacated logical path doesn't resurrect stale content.
     */
    private function cleanupOtherCandidates(string $logicalPath, string $resolvedPath): void
    {
        if (!$this->repository->hasOperations($this->storageName)) {
            return;
        }

        if ($resolvedPath !== $logicalPath && $this->inner->fileExists($logicalPath)) {
            $this->inner->delete($logicalPath);
        }

        foreach ($this->repository->findCovering($this->storageName, $logicalPath) as $operation) {
            $candidate = $this->mapToSource($logicalPath, $operation);
            // a carved-out candidate belongs to the nested row's logical path, not to this one
            if ($candidate !== $resolvedPath && $this->inner->fileExists($candidate) && !$this->isCarvedOut($candidate, $operation)) {
                $this->inner->delete($candidate);
            }
        }
    }

    public function copy(string $source, string $destination, Config $config): void
    {
        if (!$this->enabled) {
            $this->inner->copy($source, $destination, $config);

            return;
        }

        $this->materializeShadowedSource($destination);
        $this->inner->copy($this->resolveFilePath($source), $destination, $config);
    }

    /**
     * A key under a pending Move row's SOURCE prefix may hold the only physical copy of the
     * moved logical file. Before a literal write lands on it, materialize those bytes at their
     * mapped target so the overwrite cannot destroy them (Copilot round-3 finding).
     */
    private function materializeShadowedSource(string $path): void
    {
        if (!$this->repository->hasOperations($this->storageName)) {
            return;
        }
        foreach ($this->repository->findSourceCovering($this->storageName, $path) as $operation) {
            if (!$this->inner->fileExists($path)) {
                return; // nothing to preserve
            }
            if ($this->isCarvedOut($path, $operation)) {
                // owned by a nested row that has since become a Delete (its target was deleted):
                // that content is gone logically and must not come back at this row's target
                return;
            }
            $target = $this->mapToTarget($path, $operation);
            if (!$this->inner->fileExists($target)) {
                // This copy carries out part of the pending move, so it has to use the options
                // that move was recorded with rather than the adapter's own defaults.
                $this->inner->copy($path, $target, new Config($operation->getCopyOptions() ?? []));
            }

            return; // most specific row wins; one materialization is sufficient
        }
    }

    public function publicUrl(string $path, Config $config): string
    {
        if (!$this->inner instanceof PublicUrlGenerator) {
            // mirror what League\Flysystem\Filesystem does when no generator is configured
            throw UnableToGeneratePublicUrl::noGeneratorConfigured($path);
        }

        if (!$this->enabled) {
            return $this->inner->publicUrl($path, $config);
        }

        return $this->inner->publicUrl($this->resolveFilePath($path), $config);
    }

    public function temporaryUrl(string $path, DateTimeInterface $expiresAt, Config $config): string
    {
        if (!$this->inner instanceof TemporaryUrlGenerator) {
            // mirror League\Flysystem\Filesystem::temporaryUrl's no-generator throw
            throw UnableToGenerateTemporaryUrl::noGeneratorConfigured($path);
        }

        if (!$this->enabled) {
            return $this->inner->temporaryUrl($path, $expiresAt, $config);
        }

        return $this->inner->temporaryUrl($this->resolveFilePath($path), $expiresAt, $config);
    }

    public function checksum(string $path, Config $config): string
    {
        if (!$this->inner instanceof ChecksumProvider) {
            // mirror League\Flysystem\Filesystem::checksum's fallback when the adapter doesn't
            // implement ChecksumProvider: hash the stream ourselves instead of throwing.
            return $this->calculateChecksumFromStream($this->enabled ? $this->resolveFilePath($path) : $path, $config);
        }

        if (!$this->enabled) {
            return $this->inner->checksum($path, $config);
        }

        return $this->inner->checksum($this->resolveFilePath($path), $config);
    }

    /**
     * Resolves a logical file path to its current physical location: the literal path wins if it
     * physically exists (a fresh write always shadows a stale legacy object), otherwise the
     * pending move operations covering this path are tried, most specific target first, mapping
     * back to the operation's source prefix.
     */
    private function resolveFilePath(string $path): string
    {
        if (!$this->repository->hasOperations($this->storageName)) {
            return $path;
        }
        if ($this->inner->fileExists($path)) {
            return $path;
        }
        foreach ($this->repository->findCovering($this->storageName, $path) as $operation) {
            $candidate = $this->mapToSource($path, $operation);
            if ($this->inner->fileExists($candidate) && !$this->isCarvedOut($candidate, $operation)) {
                return $candidate;
            }
        }

        return $path;
    }

    private function resolveDirectoryPath(string $path): string
    {
        if (!$this->repository->hasOperations($this->storageName)) {
            return $path;
        }
        if ($this->inner->directoryExists($path)) {
            return $path;
        }
        foreach ($this->repository->findCovering($this->storageName, $path) as $operation) {
            $candidate = $this->mapToSource($path, $operation);
            if ($this->inner->directoryExists($candidate) && !$this->isCarvedOut($candidate, $operation)) {
                return $candidate;
            }
        }

        return $path;
    }

    private function mapToSource(string $logicalPath, StorageOperation $operation): string
    {
        return $operation->getSourcePrefix() . mb_substr($logicalPath, mb_strlen((string) $operation->getTargetPrefix()));
    }

    /**
     * Inverse of mapToSource(): maps a path under $operation's source prefix to its counterpart
     * under the target prefix (the target is guaranteed non-null for a Move row, which is the
     * only type findSourceCovering() returns).
     */
    private function mapToTarget(string $path, StorageOperation $operation): string
    {
        return (string) $operation->getTargetPrefix() . mb_substr($path, mb_strlen($operation->getSourcePrefix()));
    }
}

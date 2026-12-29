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
 * @internal
 */
final class SweepReport
{
    /** @var array<string, int> encrypted-field definitions by container */
    public array $definitions = [];

    /** @var array<string, int> values (payloads for version and recyclebin) that hold ciphertext */
    public array $values = [];

    /** @var array<string, int> */
    public array $rewritten = [];

    /** @var array<string, int> values that were under the current key already */
    public array $current = [];

    /**
     * @var array<string, int> what carries a key other than the current one when the run ends: values
     *                         for the six data containers, payloads for version and recyclebin
     */
    public array $left = [];

    /** @var array<string, int> definitions that were skipped, by container */
    public array $skippedCount = [];

    /** @var list<array{container: string, name: string, reason: string}> */
    public array $skipped = [];

    /**
     * The definitions and tables the sweep expected to read and could not reach at all.
     *
     * @var list<array{container: string, name: string, reason: string}>
     */
    public array $unscanned = [];

    /**
     * Container tables whose class-id suffix matches no class this instance has.
     *
     * Advisory, and deliberately NOT a gap in discovery: the class is gone, so the application will
     * never read those rows again, and failing a run over them would fail every run of an instance that
     * has ever dropped a class. It is reported because `requires_key` reaching zero is what a retired
     * key is dropped on, and the ciphertext in these tables stays readable to whoever holds that key
     * and a copy of the database - so the operator is told what is there and decides.
     *
     * @var list<string>
     */
    public array $tablesWithoutClass = [];

    /** @var list<array{container: string, id: string, reason: string}> */
    public array $failed = [];

    /**
     * Why the journal entry of this run could not be written, when it could not. The journal is the
     * only record a later run - and a later auditor - has of what this one did, so a run that kept no
     * record is a failed run, not a quiet one.
     */
    public ?string $journalError = null;

    /** @var array<string, array<string, int>> values still requiring a key: key id => container => count */
    public array $requires = [];

    public string $currentKeyId = '';

    /** @var list<string> */
    public array $retiredKeyIds = [];

    public function __construct(public readonly bool $dryRun)
    {
    }

    public function add(string $field, SweepContainer $container, int $by = 1): void
    {
        $this->{$field}[$container->value] = ($this->{$field}[$container->value] ?? 0) + $by;
    }

    public function require(string $keyId, SweepContainer $container, int $by = 1): void
    {
        $this->requires[$keyId][$container->value] = ($this->requires[$keyId][$container->value] ?? 0) + $by;
    }

    public function skip(SweepContainer $container, string $name, string $reason): void
    {
        $this->skipped[] = ['container' => $container->value, 'name' => $name, 'reason' => $reason];
        $this->add('skippedCount', $container);
    }

    public function fail(SweepContainer $container, string $id, string $reason): void
    {
        $this->failed[] = ['container' => $container->value, 'id' => $id, 'reason' => $reason];
    }

    /**
     * A definition or a table the sweep expected to read and could not reach AT ALL.
     *
     * It is a skip - named, counted per container and in the journal - and it is the one kind of skip
     * that invalidates the answer the sweep exists to give: a container nobody looked at cannot be
     * told from one that holds nothing, so `requires_key` reads zero for it, which is the number the
     * retired key is dropped on. So it reports no count for that container at all {@see self::toArray()}
     * and it fails the run, exactly as an unverifiable payload does.
     */
    public function unscanned(SweepContainer $container, string $name, string $reason): void
    {
        $this->skip($container, $name, $reason);
        $this->unscanned[] = ['container' => $container->value, 'name' => $name, 'reason' => $reason];
    }

    /**
     * A container table of a class this instance no longer has {@see self::$tablesWithoutClass}.
     *
     * Not a skip and not unscanned: it is counted and named on its own, and it does not fail the run.
     */
    public function noClassForTable(string $table): void
    {
        $this->tablesWithoutClass[] = $table;
    }

    public function discoveryComplete(): bool
    {
        return $this->unscanned === [];
    }

    public function hasFailures(): bool
    {
        return $this->failed !== [] || $this->journalError !== null || !$this->discoveryComplete();
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        // a container named in `$unknown` answers null rather than 0: its rows were never read, so it
        // holds an unknown number of values under every key, and 0 is the one answer it must not give
        $perContainer = static function (array $map, array $unknown = []): array {
            $all = [];
            foreach (SweepContainer::cases() as $container) {
                $all[$container->value] = in_array($container->value, $unknown, true)
                    ? null
                    : ($map[$container->value] ?? 0);
            }

            return $all;
        };

        $unknown = array_column($this->unscanned, 'container');
        if (array_intersect($unknown, [SweepContainer::Object->value, SweepContainer::LocalizedField->value]) !== []) {
            // a block is a column of the object or localized table it is declared in and never a table
            // of its own, so one of those that went unread leaves the block container unknown with it
            $unknown[] = SweepContainer::Block->value;
        }

        // what the sweep DID is counted as it happened - a container it could not read did nothing in
        // it, and 0 is true of that. Only the dependency counts, the numbers the retirement decision
        // is taken on, refuse to answer for a container nobody looked at.
        $requires = [];
        foreach (array_merge([$this->currentKeyId], $this->retiredKeyIds) as $keyId) {
            $requires[$keyId] = $perContainer($this->requires[$keyId] ?? [], $unknown);
        }
        foreach ($this->requires as $keyId => $counts) {
            $requires[$keyId] ??= $perContainer($counts, $unknown);
        }

        return [
            'dry_run' => $this->dryRun,
            'current_key_id' => $this->currentKeyId,
            'retired_key_ids' => $this->retiredKeyIds,
            'definitions' => $perContainer($this->definitions),
            'values' => $perContainer($this->values),
            'rewritten' => $perContainer($this->rewritten),
            'already_current' => $perContainer($this->current),
            'left_with_older_key' => $perContainer($this->left),
            'skipped_count' => $perContainer($this->skippedCount),
            'skipped' => $this->skipped,
            'unscanned' => $this->unscanned,
            'tables_without_class' => $this->tablesWithoutClass,
            'discovery_complete' => $this->discoveryComplete(),
            'failed' => $this->failed,
            'journal_error' => $this->journalError,
            'requires_key' => $requires,
        ];
    }
}

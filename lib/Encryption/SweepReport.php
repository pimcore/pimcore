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

    /** @var array<string, int> payloads that carry an older key when the run ends */
    public array $left = [];

    /** @var array<string, int> definitions that were skipped, by container */
    public array $skippedCount = [];

    /** @var list<array{container: string, name: string, reason: string}> */
    public array $skipped = [];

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

    public function hasFailures(): bool
    {
        return $this->failed !== [] || $this->journalError !== null;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $perContainer = static function (array $map): array {
            $all = [];
            foreach (SweepContainer::cases() as $container) {
                $all[$container->value] = $map[$container->value] ?? 0;
            }

            return $all;
        };

        $requires = [];
        foreach (array_merge([$this->currentKeyId], $this->retiredKeyIds) as $keyId) {
            $requires[$keyId] = $perContainer($this->requires[$keyId] ?? []);
        }
        foreach ($this->requires as $keyId => $counts) {
            $requires[$keyId] ??= $perContainer($counts);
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
            'failed' => $this->failed,
            'journal_error' => $this->journalError,
            'requires_key' => $requires,
        ];
    }
}

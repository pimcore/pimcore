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

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Exception;
use InvalidArgumentException;
use Pimcore\Cache;
use Pimcore\Cache\RuntimeCache;
use Pimcore\Model\DataObject\ClassDefinition;
use Pimcore\Model\DataObject\ClassDefinition\Data\Block;
use Pimcore\Model\DataObject\ClassDefinition\Data\Classificationstore as ClassificationstoreField;
use Pimcore\Model\DataObject\ClassDefinition\Data\EncryptedField;
use Pimcore\Model\DataObject\ClassDefinition\Data\Fieldcollections;
use Pimcore\Model\DataObject\ClassDefinition\Data\Localizedfields;
use Pimcore\Model\DataObject\ClassDefinition\Data\Objectbricks;
use Pimcore\Model\DataObject\Classificationstore\Service as ClassificationstoreService;
use Pimcore\Model\DataObject\Fieldcollection\Definition as FieldcollectionDefinition;
use Pimcore\Model\DataObject\Objectbrick\Definition as ObjectbrickDefinition;
use Pimcore\Model\Element\Recyclebin\Item as RecyclebinItem;
use Pimcore\Model\Element\Service;
use Pimcore\Model\Version;
use Pimcore\Model\Version\Adapter\VersionStorageAdapterInterface;
use Pimcore\Tool\Storage;
use Throwable;

/**
 * Re-encrypts everything stored under a retired key of the ring under the current one, in place and without
 * saving any element: no modification date moves, no version is added. It converges: a value already under
 * the current key is left alone, so a run that stopped anywhere is finished by running it again.
 *
 * @internal
 */
class KeyRotationSweeper
{
    private const CS_KEY_TYPE = 'encryptedField';

    /**
     * The key types that can hold encrypted values: the one that encrypts, and the wrapper that
     * declares an inner type and forwards everything about the value to it, which is how a key comes
     * to store ciphertext while being DECLARED something else
     * {@see self::encryptedKeyState()}.
     *
     * @var list<string>
     */
    private const CS_ENCRYPTABLE_KEY_TYPES = [self::CS_KEY_TYPE, 'multiValue'];

    /**
     * Tables that read as a container table by name and hold no ciphertext: the query layer of a
     * container. An encrypted field has no query column at all ({@see EncryptedField} is
     * `ResourcePersistenceAwareInterface` and not its query counterpart), so the sweep is right never
     * to read one, and neither cross-check names one.
     *
     * @var list<string>
     */
    private const QUERY_TABLE_PREFIXES = ['object_brick_localized_query_'];

    /** @var array<string, list<string>> */
    private array $primaryKeys = [];

    /** @var array<string, list<string>> the lower cased column names of a table */
    private array $columns = [];

    /** @var ?list<string> the table names of this schema, as the instance holds them */
    private ?array $tables = null;

    /**
     * @var list<string> the definitions counted by the walk that is running, by their identity: one
     *                   definition reached twice is one definition
     */
    private array $countedDefinitions = [];

    /**
     * @var array<string, array<string, list<string>>> the container keys the walk that is running
     *                                                 reached, class id => container type => keys. What
     *                                                 is NOT in here is what says a container table was
     *                                                 never looked at
     *                                                 {@see self::reportContainerTablesNobodyLookedAt()}
     */
    private array $declaredContainers = [];

    public function __construct(
        private readonly Connection $db,
        private readonly EncryptionKeyProvider $provider,
        private readonly PayloadRewriter $rewriter,
        private readonly VersionStorageAdapterInterface $versionStorage,
    ) {
    }

    public static function getDefaultJournalPath(): string
    {
        return PIMCORE_LOG_DIRECTORY . '/encryption-key-rotation.journal';
    }

    /**
     * `--retired-since` is the one value of this run that is written into the journal as the operator
     * gave it, and the exposure window - the question the journal is kept to answer - is what reads it
     * back. Nothing downstream parses it, so a typo would sit in the record unparseable for ever:
     * it is a date of the form `Y-m-d`, the one format the option and the documentation name, and
     * anything else aborts the run before it writes.
     *
     * @throws InvalidArgumentException
     */
    public static function assertRetiredSince(?string $retiredSince): void
    {
        if ($retiredSince === null) {
            return;
        }

        // `!` resets the time fields, and the round trip is what rejects an overflowing date
        // (`2026-13-45`), which createFromFormat() accepts and rolls over
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $retiredSince);
        if ($date === false || $date->format('Y-m-d') !== $retiredSince) {
            throw new InvalidArgumentException(
                sprintf('retired-since must be a date of the form Y-m-d, got "%s"', $retiredSince)
            );
        }
    }

    /**
     * @throws Exception
     */
    public function sweep(
        bool $dryRun = false,
        bool $skipPayloads = false,
        int $batchSize = 500,
        ?string $journalPath = null,
        ?string $retiredSince = null,
    ): SweepReport {
        // before anything is read or written: a value that cannot be journalled is not swept
        self::assertRetiredSince($retiredSince);

        // the schema this run reads is read once and re-read by the next one: a class saved between
        // two sweeps of one process - a worker, a test - creates tables and columns, and every answer
        // below is given as a fact about the instance as it stands now
        $this->tables = null;
        $this->columns = [];
        $this->primaryKeys = [];

        $ring = $this->provider->getRing();
        $report = new SweepReport($dryRun);
        $report->currentKeyId = $ring[0]->getId();
        $report->retiredKeyIds = array_map(static fn (EncryptionKey $key): string => $key->getId(), array_slice($ring, 1));

        foreach ($this->discoverTargets($report) as $target) {
            $this->sweepTarget($target, $report, !$dryRun, $batchSize);
        }

        $writePayloads = !$dryRun && !$skipPayloads;
        $this->sweepVersions($report, $writePayloads, $batchSize);
        $this->sweepRecycleBin($report, $writePayloads, $batchSize);

        if (!$dryRun) {
            $this->appendJournal($report, $journalPath ?? self::getDefaultJournalPath(), $retiredSince);
        }

        return $report;
    }

    /**
     * Called after every batch, in every container; the place a run can be stopped at.
     */
    protected function afterBatch(SweepContainer $container): void
    {
    }

    /**
     * @return list<SweepTarget>
     */
    private function discoverTargets(SweepReport $report): array
    {
        $targets = [];
        $classificationStoreClassIds = [];
        // reset per walk, so a second sweep over the same instance counts its definitions again
        $this->countedDefinitions = [];
        $this->declaredContainers = [];

        // read once, so the two cross-checks below partition one set of class ids: a class saved
        // between two reads of `classes` would otherwise land in both buckets or in neither
        $classRows = $this->classRows();
        $classes = (new ClassDefinition\Listing())->load();
        $this->reportClassesTheListingDropped($classes, $classRows, $report);

        foreach ($classes as $class) {
            $classId = $class->getId();
            foreach ($class->getFieldDefinitions() as $field) {
                $this->collectField($field, $classId, $this->rootLocation($classId), $report, $targets, $classificationStoreClassIds);
            }
        }

        // after the walk: what the walk declared is what says whether a container table was reached
        $this->reportContainerTablesNobodyLookedAt($classes, $classRows, $report);

        return $this->deduplicate(
            array_merge($targets, $this->classificationStoreTargets($classificationStoreClassIds, $report))
        );
    }

    /**
     * Every class the instance HAS, against the classes discovery could actually read.
     *
     * `(new ClassDefinition\Listing())->load()` returns the classes that BUILD and silently drops the
     * others: {@see \Pimcore\Model\DataObject\ClassDefinition\Listing\Dao::load()} keeps only the
     * truthy models, and {@see ClassDefinition::getById()} logs at info and answers null for a row of
     * `classes` whose `var/classes` file is missing or unbuildable. So that class is never walked,
     * never skipped and never counted: every encrypted column of it reads zero in `requires_key` -
     * which is the number the retired key is dropped on - while its ciphertext sits untouched. The
     * triggering states are ordinary: a console container without the `var/classes` volume, or a
     * deploy that regenerates `var/classes` and misses a file.
     *
     * This is the reasoning of {@see self::sweepTarget()} one level up. What the sweep expected to
     * find and could not read is reported; and because a container nobody looked at cannot be told
     * from one that holds nothing, it fails the run instead of standing as a clean zero
     * {@see SweepReport::unscanned()}.
     *
     * WHICH tables are behind it is asked of `information_schema` rather than derived: which of a
     * class's six container tables exist is a fact about this instance - a class with no localized
     * fields has no localized table - and a class whose tables are gone with its definition holds no
     * values at all, so that one is named and counted without failing the run.
     *
     * @param array<ClassDefinition> $classes what the Listing returned
     * @param array<string, string> $classRows class id => name, as `classes` holds them
     *
     * @throws Exception
     */
    private function reportClassesTheListingDropped(array $classes, array $classRows, SweepReport $report): void
    {
        $built = array_map(static fn (ClassDefinition $class): string => (string) $class->getId(), $classes);

        foreach ($classRows as $classId => $className) {
            $classId = (string) $classId;
            if (in_array($classId, $built, true)) {
                continue;
            }

            $name = sprintf('class %s (%s)', $classId, $className);
            $reason = 'the class definition could not be built, so this table was never read';
            $tables = $this->containerTables($classId);

            if ($tables === []) {
                $report->skip(
                    SweepContainer::Object,
                    $name,
                    'the class definition could not be built, and no data table of it exists'
                );

                continue;
            }

            foreach ($tables as $table => $container) {
                $report->unscanned($container, $name . ' ' . $table, $reason);
            }
        }
    }

    /**
     * Every class this instance HAS, by id, whether its definition builds or not.
     *
     * @return array<string, string> class id => name
     *
     * @throws Exception
     */
    private function classRows(): array
    {
        $rows = [];
        foreach ($this->db->fetchAllAssociative('SELECT id, name FROM classes') as $row) {
            $rows[(string) $row['id']] = (string) $row['name'];
        }

        return $rows;
    }

    /**
     * A brick or field collection table of a class the walk DID read, holding a container that class
     * declares nowhere.
     *
     * This is the state {@see self::reportContainerDefinitionThatCouldNotBeBuilt()} was written for and
     * cannot see. A class is hydrated through its setters, and both container fields FILTER what they
     * are given: {@see Objectbricks::setAllowedTypes()} and {@see Fieldcollections::setAllowedTypes()}
     * drop every declared type whose `Definition::getByKey()` is falsy, with a `Logger::warn` and
     * nothing else, and store the rest. So for the one state that matters - a deploy that regenerates
     * `var/classes` and misses a brick - the key is gone from `getAllowedTypes()` before the walk reads
     * it, `getByKey()` is never called, and the brick's rows are never read while its container reports
     * a clean zero. Measured on the demo instance: `object_brick_store_Dimensions_CAR` holds 288 rows,
     * the definition file is moved aside, and the run reported `objectbrick: 0` and exit 0 - and the
     * class's own `allowedTypes` silently changed under it. There are three filter sites, not one -
     * {@see Fieldcollections::classSaved()} strips the type as well - and asking the schema answers for
     * every one of them, which asking any definition cannot.
     *
     * So the question is put to the schema instead of to the definitions, exactly as
     * {@see self::reportClassesTheListingDropped()} puts it: a container table that EXISTS, whose
     * class-id suffix names a class the walk read, and whose key that walk never declared, is a
     * container nobody looked at. It is named with its table, reports no count for its container and
     * fails the run.
     *
     * A table whose class-id suffix matches no row of `classes` at all is the OTHER answer, and the
     * accepted one: that class is gone, so the application will never read those rows again. It is
     * named and counted as an advisory that does not touch the exit code
     * {@see SweepReport::noClassForTable()} - the ciphertext in it is still readable by whoever holds
     * the retired key and a copy of the database, and this report is where an operator decides that key
     * can be dropped, so the decision is left with them rather than taken here. That half is asked of
     * the whole container family and not of the two kinds parsed here
     * {@see self::reportTablesOfNoClass()}, so an `object_store_<id>` is named like a brick table is.
     *
     * @param array<ClassDefinition> $classes what the Listing returned
     * @param array<string, string> $classRows class id => name, as `classes` holds them
     *
     * @throws Exception
     */
    private function reportContainerTablesNobodyLookedAt(array $classes, array $classRows, SweepReport $report): void
    {
        $built = [];
        foreach ($classes as $class) {
            $built[(string) $class->getId()] = (string) $class->getName();
        }

        $classIds = array_map(static fn (int|string $id): string => (string) $id, array_keys($classRows));

        $this->reportTablesOfNoClass($classIds, $report);

        foreach ($this->tables() as $table) {
            $parsed = $this->parseContainerTable($table, $classIds);
            if ($parsed === null || $parsed['classId'] === null) {
                // a table behind no class of this instance is answered by the pass above, for every
                // container family and not for these two alone
                continue;
            }

            // a class the Listing dropped has every table of it named already, by class
            if (!array_key_exists($parsed['classId'], $built)) {
                continue;
            }

            // compared case-insensitively: the server lower cases a table name under
            // `lower_case_table_names`, while a key keeps the case its definition gave it, and two keys
            // of one type that differ only in case cannot both exist
            $declared = array_map(strtolower(...), $this->declaredContainers[$parsed['classId']][$parsed['type']] ?? []);
            $readKeys = array_map(static fn (array $reading): string => strtolower($reading['key']), $parsed['readings']);

            if (array_intersect($readKeys, $declared) !== []) {
                continue;
            }

            $reading = $parsed['readings'][0];
            $report->unscanned(
                $reading['container'],
                // The container word is printed from the SweepContainer beside this name, by every
                // caller of unscanned() {@see RotateEncryptionKeyCommand}, so the name must not repeat
                // it: a leading `$parsed['type']` here read `not scanned objectbrick objectbrick
                // Dimensions of class CAR`. The three other names built for unscanned() start at
                // `class ...` or at a table, which is why the format string is the command's and the
                // duplicate is fixed here. The type is still said in full in the reason below.
                sprintf(
                    '%s of class %s (%s) %s',
                    $reading['key'],
                    $parsed['classId'],
                    $built[$parsed['classId']],
                    $table
                ),
                sprintf(
                    'class %s allows no %s named %s - its definition is missing, or the class no longer'
                    . ' declares it - so this table was never read',
                    $parsed['classId'],
                    $parsed['type'],
                    $reading['key']
                )
            );
        }
    }

    /**
     * One table name read back as the container behind it: its type, the key of that container and the
     * class whose rows it holds.
     *
     * A container key may hold underscores ({@see FieldcollectionDefinition::save()} validates it
     * against `/^[a-zA-Z]\w*$/`) and so may a class id, so `<key>_<classId>` cannot be split on the
     * name alone: the class ids this instance HAS are what splits it, the longest match first. That is
     * also what tells a table of a class that is gone from a table of one that is here.
     *
     * `object_collection_x_localized_CAR` has two readings - the localized table of collection `x`, and
     * the data table of a collection named `x_localized`, which the key pattern allows. Both are
     * returned, the likelier first, and EITHER one being declared answers for the table: the two cannot
     * be told apart from the name, and a declared reading means the walk reached it.
     *
     * Query tables are not container tables here {@see self::QUERY_TABLE_PREFIXES}.
     *
     * @param list<string> $classIds every class id of this instance, built or not
     *
     * @return ?array{type: string, classId: ?string, readings: list<array{key: string, container: SweepContainer}>}
     *         null when the table is not a brick or field collection table at all; `classId` null when
     *         no class of this instance is behind it
     */
    private function parseContainerTable(string $table, array $classIds): ?array
    {
        if ($this->isQueryTable($table)) {
            return null;
        }

        $prefixes = [
            'object_brick_store_' => ['objectbrick', SweepContainer::ObjectBrick],
            'object_brick_localized_' => ['objectbrick', SweepContainer::LocalizedField],
            'object_collection_' => ['fieldcollection', SweepContainer::FieldCollection],
        ];

        foreach ($prefixes as $prefix => $what) {
            if (stripos($table, $prefix) !== 0) {
                continue;
            }

            [$type, $container] = $what;
            $rest = substr($table, strlen($prefix));

            $classId = null;
            foreach ($classIds as $candidate) {
                $suffix = '_' . $candidate;
                if (strlen($rest) > strlen($suffix)
                    && strcasecmp(substr($rest, -strlen($suffix)), $suffix) === 0
                    && ($classId === null || strlen($candidate) > strlen($classId))
                ) {
                    $classId = $candidate;
                }
            }

            if ($classId === null) {
                return ['type' => $type, 'classId' => null, 'readings' => []];
            }

            $key = substr($rest, 0, -strlen('_' . $classId));
            $readings = [['key' => $key, 'container' => $container]];

            if ($container === SweepContainer::FieldCollection && strcasecmp(substr($key, -10), '_localized') === 0) {
                $localizedOf = substr($key, 0, -10);
                if ($localizedOf !== '') {
                    array_unshift($readings, ['key' => $localizedOf, 'container' => SweepContainer::LocalizedField]);
                }
            }

            return ['type' => $type, 'classId' => $classId, 'readings' => $readings];
        }

        return null;
    }

    /**
     * The tables of one class that can hold ciphertext, as this instance actually has them.
     *
     * `block` is not among them: a block is a column of the object or localized table it is declared
     * in and never a table of its own, which is why an unread table of those two leaves the block
     * container unanswered with it {@see SweepReport::toArray()}.
     *
     * @return array<string, SweepContainer> table name => the container its rows are counted under
     *
     * @throws Exception
     */
    private function containerTables(string $classId): array
    {
        $patterns = $this->containerTablePatterns(preg_quote($classId, '/'));

        $tables = [];
        foreach ($this->tables() as $table) {
            foreach ($patterns as $pattern => $container) {
                if (preg_match($pattern, $table) === 1) {
                    $tables[$table] = $container;

                    break;
                }
            }
        }

        return $tables;
    }

    /**
     * The seven table patterns a class's ciphertext can sit in, as one list, with the class-id part of
     * each left open.
     *
     * One list, because two cross-checks ask about the same family from opposite ends: with a class id
     * spliced in, it answers "which tables does THIS class have" {@see self::containerTables()}; with
     * every class id of the instance spliced in, the tables it does NOT match are the tables behind no
     * class at all {@see self::reportTablesOfNoClass()}. A second list of prefixes for the second
     * question is a list that drifts from this one, and did: the orphan advisory covered the brick and
     * field collection families only, so a class deleted from `classes` outright left its
     * `object_store_`, `object_localized_data_` and `object_classificationstore_` tables unmentioned.
     *
     * @param string $id a regex fragment matching the class id, NOT a class id - `preg_quote()` it, or
     *                   build the alternation, in the caller
     *
     * @return array<string, SweepContainer> pattern => the container its rows are counted under;
     *                                       ordered, because a container's localized table matches that
     *                                       container's own pattern as well
     */
    private function containerTablePatterns(string $id): array
    {
        return [
            '/^object_store_' . $id . '$/i' => SweepContainer::Object,
            '/^object_localized_data_' . $id . '$/i' => SweepContainer::LocalizedField,
            '/^object_brick_localized_.+_' . $id . '$/i' => SweepContainer::LocalizedField,
            '/^object_collection_.+_localized_' . $id . '$/i' => SweepContainer::LocalizedField,
            '/^object_brick_store_.+_' . $id . '$/i' => SweepContainer::ObjectBrick,
            '/^object_collection_.+_' . $id . '$/i' => SweepContainer::FieldCollection,
            '/^object_classificationstore_(data|doc)_' . $id . '$/i' => SweepContainer::ClassificationStore,
        ];
    }

    /**
     * Every container table whose class-id part matches no row of `classes`, named as an advisory.
     *
     * The accepted answer, and the reason it is only an advisory, is in
     * {@see self::reportContainerTablesNobodyLookedAt()}: that class is gone, so the application will
     * never read those rows again, but the retired key still reads the ciphertext in them and this
     * report is where an operator decides that key can be dropped. So the table is named and counted,
     * `discovery_complete` is left true and the exit code is left alone {@see SweepReport::noClassForTable()}.
     *
     * It covers the whole family rather than the two container kinds whose names can be parsed back
     * into a key. `object_store_<id>` and `object_localized_data_<id>` of a deleted class reach it by
     * exactly the same route as a brick table does and by no other:
     * {@see \Pimcore\Model\DataObject\ClassDefinition\Dao::delete()} drops the object tables, the brick
     * tables and the collection tables together, so none of these orphans survives a clean delete -
     * each needs a partial delete, a hand-edited `classes` row, or a restore from an incomplete dump.
     *
     * @param list<string> $classIds every class id of this instance, built or not
     *
     * @throws Exception
     */
    private function reportTablesOfNoClass(array $classIds, SweepReport $report): void
    {
        $ofAnyClass = $this->containerTablePatterns('.+');
        // `.+` would match a table of a class that IS here as readily, so what tells the two apart is
        // the same family asked about every id `classes` holds. An instance with no class at all has
        // no second set, and then every container table that exists is behind no class.
        $ofThisInstance = $classIds === []
            ? []
            : $this->containerTablePatterns(
                '(?:' . implode('|', array_map(static fn (string $id): string => preg_quote($id, '/'), $classIds)) . ')'
            );

        foreach ($this->tables() as $table) {
            if ($this->isQueryTable($table)
                || !$this->matchesAny($table, $ofAnyClass)
                || $this->matchesAny($table, $ofThisInstance)
            ) {
                continue;
            }

            $report->noClassForTable($table);
        }
    }

    /**
     * @param array<string, SweepContainer> $patterns
     */
    private function matchesAny(string $table, array $patterns): bool
    {
        foreach (array_keys($patterns) as $pattern) {
            if (preg_match($pattern, $table) === 1) {
                return true;
            }
        }

        return false;
    }

    private function isQueryTable(string $table): bool
    {
        foreach (self::QUERY_TABLE_PREFIXES as $prefix) {
            if (stripos($table, $prefix) === 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array{table: string, container: SweepContainer, blockColumn: ?string, containerType: ?string, containerKey: ?string, seen: list<string>}
     */
    private function rootLocation(string $classId): array
    {
        return [
            'table' => 'object_store_' . $classId,
            'container' => SweepContainer::Object,
            'blockColumn' => null,
            'containerType' => null,
            'containerKey' => null,
            'seen' => [],
        ];
    }

    /**
     * Walks one field definition down to the ciphertext it can hold, at ANY depth: an encrypted field
     * two or more containers deep is stored in exactly the same places as one at the top, and a walk
     * that stopped at the first level reported those values as not existing rather than as unswept.
     *
     * What a value is nested in decides its TABLE and its ENCODING, so both travel with the walk
     * instead of being read off the field: localized fields of a brick are in that brick's own
     * localized table ({@see \Pimcore\Model\DataObject\Localizedfield\Dao::getTableName()}), while
     * everything under a block - its localized fields included - is hex inside the block's one column
     * ({@see \Pimcore\DataObject\BlockDataMarshaller\Localizedfields}).
     *
     * @param array{table: string, container: SweepContainer, blockColumn: ?string, containerType: ?string, containerKey: ?string, seen: list<string>} $at
     * @param list<SweepTarget> $targets
     * @param list<string> $classificationStoreClassIds
     */
    private function collectField(
        object $field,
        string $classId,
        array $at,
        SweepReport $report,
        array &$targets,
        array &$classificationStoreClassIds
    ): void {
        if ($field instanceof EncryptedField) {
            $targets[] = $at['blockColumn'] === null
                ? $this->fieldTarget($field, $at['container'], $at['table'], $report, $classId)
                : $this->fieldTarget($field, SweepContainer::Block, $at['table'], $report, $classId, $at['blockColumn'], false);

            return;
        }

        if ($field instanceof Localizedfields) {
            if ($at['blockColumn'] === null) {
                $at['table'] = $this->localizedTable($classId, $at['containerType'], $at['containerKey']);
                $at['container'] = SweepContainer::LocalizedField;
            }
            $this->collectChildren($field->getFieldDefinitions(), $classId, $at, $report, $targets, $classificationStoreClassIds);

            return;
        }

        if ($field instanceof Block) {
            // the whole block is one column, so its elements are found by their ciphertext; a block
            // inside a block would still be that outer column
            $at['blockColumn'] ??= $field->getName();
            $at['container'] = SweepContainer::Block;
            $this->collectChildren($field->getFieldDefinitions(), $classId, $at, $report, $targets, $classificationStoreClassIds);

            return;
        }

        if ($field instanceof Fieldcollections) {
            foreach ($field->getAllowedTypes() as $key) {
                $this->collectContainer(
                    FieldcollectionDefinition::getByKey($key),
                    'fieldcollection',
                    $key,
                    sprintf('object_collection_%s_%s', $key, $classId),
                    SweepContainer::FieldCollection,
                    $classId,
                    $at,
                    $report,
                    $targets,
                    $classificationStoreClassIds
                );
            }

            return;
        }

        if ($field instanceof Objectbricks) {
            foreach ($field->getAllowedTypes() as $key) {
                $this->collectContainer(
                    ObjectbrickDefinition::getByKey($key),
                    'objectbrick',
                    $key,
                    sprintf('object_brick_store_%s_%s', $key, $classId),
                    SweepContainer::ObjectBrick,
                    $classId,
                    $at,
                    $report,
                    $targets,
                    $classificationStoreClassIds
                );
            }

            return;
        }

        if ($field instanceof ClassificationstoreField) {
            // the store's values are in the class's own store tables wherever the field is declared,
            // nested in localized fields included
            $classificationStoreClassIds[] = $classId;
        }
    }

    /**
     * @param array<string, object> $children
     * @param array{table: string, container: SweepContainer, blockColumn: ?string, containerType: ?string, containerKey: ?string, seen: list<string>} $at
     * @param list<SweepTarget> $targets
     * @param list<string> $classificationStoreClassIds
     */
    private function collectChildren(
        array $children,
        string $classId,
        array $at,
        SweepReport $report,
        array &$targets,
        array &$classificationStoreClassIds
    ): void {
        foreach ($children as $child) {
            $this->collectField($child, $classId, $at, $report, $targets, $classificationStoreClassIds);
        }
    }

    /**
     * A field collection or an object brick: its values are in its own table whatever it was reached
     * through, so the walk enters it with a fresh location rather than the one it came from.
     *
     * `seen` is what keeps the walk finite. No core container can nest itself today, and this is the
     * guard that makes that a fact of this method rather than an assumption about every definition an
     * instance might hold.
     *
     * @param array{table: string, container: SweepContainer, blockColumn: ?string, containerType: ?string, containerKey: ?string, seen: list<string>} $at
     * @param list<SweepTarget> $targets
     * @param list<string> $classificationStoreClassIds
     */
    private function collectContainer(
        FieldcollectionDefinition|ObjectbrickDefinition|null $definition,
        string $containerType,
        string $key,
        string $table,
        SweepContainer $container,
        string $classId,
        array $at,
        SweepReport $report,
        array &$targets,
        array &$classificationStoreClassIds
    ): void {
        // recorded for every type the class allows, before anything about its definition is asked: this
        // is the set a container TABLE is cross-checked against, and a type that is here was reached
        // whether its definition built or not {@see self::reportContainerTablesNobodyLookedAt()}
        if (!in_array($key, $this->declaredContainers[$classId][$containerType] ?? [], true)) {
            $this->declaredContainers[$classId][$containerType][] = $key;
        }

        $marker = $containerType . ':' . $key;
        if (in_array($marker, $at['seen'], true)) {
            return;
        }

        if ($definition === null) {
            $this->reportContainerDefinitionThatCouldNotBeBuilt($containerType, $key, $classId, $table, $container, $report);

            return;
        }

        $this->collectChildren(
            $definition->getFieldDefinitions(),
            $classId,
            [
                'table' => $table,
                'container' => $container,
                'blockColumn' => null,
                'containerType' => $containerType,
                'containerKey' => $key,
                'seen' => [...$at['seen'], $marker],
            ],
            $report,
            $targets,
            $classificationStoreClassIds
        );
    }

    /**
     * A field collection or object brick the class ALLOWS whose definition could not be built.
     *
     * {@see FieldcollectionDefinition::getByKey()} and {@see ObjectbrickDefinition::getByKey()} answer
     * null when the definition file is not there, which is the same swallowed discovery failure as a
     * class the Listing dropped {@see self::reportClassesTheListingDropped()}: the walk cannot reach
     * the container's encrypted fields, so its rows are never read and its container reads zero. A
     * deploy that regenerates `var/classes` and misses one brick is the ordinary way into it.
     *
     * Its tables say whether there is anything behind it: a type a class allows and nothing ever
     * created has none, holds no values, and is named and counted without failing the run.
     *
     * @throws Exception
     */
    private function reportContainerDefinitionThatCouldNotBeBuilt(
        string $containerType,
        string $key,
        string $classId,
        string $table,
        SweepContainer $container,
        SweepReport $report
    ): void {
        $name = sprintf('%s %s of class %s', $containerType, $key, $classId);
        $reason = sprintf('the %s definition could not be built, so this table was never read', $containerType);
        $tables = [
            $table => $container,
            $this->localizedTable($classId, $containerType, $key) => SweepContainer::LocalizedField,
        ];

        $found = false;
        foreach ($tables as $tableName => $tableContainer) {
            if ($this->tableExists($tableName)) {
                $found = true;
                $report->unscanned($tableContainer, $name . ' ' . $tableName, $reason);
            }
        }

        if (!$found) {
            $report->skip(
                $container,
                $name,
                sprintf('the %s definition could not be built, and no table of it exists', $containerType)
            );
        }
    }

    /**
     * {@see \Pimcore\Model\DataObject\Localizedfield\Dao::getTableName()}
     */
    private function localizedTable(string $classId, ?string $containerType, ?string $containerKey): string
    {
        return match ($containerType) {
            'fieldcollection' => sprintf('object_collection_%s_localized_%s', $containerKey, $classId),
            'objectbrick' => sprintf('object_brick_localized_%s_%s', $containerKey, $classId),
            default => 'object_localized_data_' . $classId,
        };
    }

    /**
     * One column is visited once. A block holding two encrypted fields is two DEFINITIONS in one
     * column: both are counted as definitions, above, and the column is swept once - otherwise the
     * first visit rewrites every ciphertext in it and the second counts the same values again as
     * already current, multiplying the container's numbers by the number of encrypted children.
     *
     * The key ids stay part of the identity: a classification store table is visited once per group
     * of keys, and the group a malformed key defines is read and never written.
     *
     * @param list<SweepTarget> $targets
     *
     * @return list<SweepTarget>
     */
    private function deduplicate(array $targets): array
    {
        $unique = [];
        foreach ($targets as $target) {
            $id = implode("\0", [
                $target->container->value,
                $target->table,
                $target->column,
                $target->rawBinary ? '1' : '0',
                implode(',', $target->keyIds),
            ]);

            // rewriting ciphertext under the current key needs no delegate, so one healthy definition
            // in a shared column is enough to write it
            if (!isset($unique[$id]) || ($unique[$id]->skipReason !== null && $target->skipReason === null)) {
                $unique[$id] = $target;
            }
        }

        return array_values($unique);
    }

    private function fieldTarget(
        EncryptedField $field,
        SweepContainer $container,
        string $table,
        SweepReport $report,
        string $classId,
        ?string $column = null,
        bool $rawBinary = true,
    ): SweepTarget {
        // One DEFINITION is counted once, however many paths reach it. Two encrypted fields in one
        // block are two definitions in one column and stay two, which is why the identity is the
        // field and not the target {@see self::deduplicate()}; but one brick allowed by two
        // `objectbricks` fields of the same class is one definition in one table, reached twice, and
        // counting it twice over-reports AC16's definitions-per-container and names its one malformed
        // definition twice in `skipped`.
        $identity = implode("\0", [$container->value, $classId, $table, $field->getName()]);
        $skipReason = $field->getDelegate() instanceof ClassDefinition\Data ? null : 'the field definition has no delegate';

        if (!in_array($identity, $this->countedDefinitions, true)) {
            $this->countedDefinitions[] = $identity;
            $report->add('definitions', $container);

            if ($skipReason !== null) {
                $report->skip($container, $classId . '.' . $field->getName(), $skipReason);
            }
        }

        return new SweepTarget($container, $table, $column ?? $field->getName(), $rawBinary, [], $skipReason);
    }

    /**
     * Every table a classification store keeps encrypted values in, for every class that declares one.
     *
     * Two engines, two shapes. The EAV engine stores one row per value, in `value` and - for a delegate
     * whose marshaller packs a value into two columns - in `value2` as well
     * ({@see \Pimcore\DataObject\ClassificationstoreDataMarshaller\EncryptedField::marshal()}), both
     * filtered to the keys that are encrypted. The document engine stores one JSON document per object,
     * field and group, with the ciphertext of every key inside it and no `keyId` column to filter on,
     * so the document is visited whole and its derived `checksum` moves with it
     * ({@see \Pimcore\Model\DataObject\Classificationstore\Engine\DocumentEngine}). A table that this
     * instance does not have is skipped by {@see self::sweepTarget()}, so naming both costs nothing on
     * a class that only ever used one.
     *
     * WHICH KEYS ARE ENCRYPTED is asked of the definition that answers for the key's VALUE, never of
     * the type the key is declared with: {@see self::encryptedKeyState()}. Both id lists - and with
     * them the document target, which exists only while this instance holds an encrypted key at all -
     * follow from that one question, so a wrapped encrypted key puts the document table in the sweep
     * exactly as an unwrapped one does.
     *
     * @param list<string> $classIds
     *
     * @return list<SweepTarget>
     */
    private function classificationStoreTargets(array $classIds, SweepReport $report): array
    {
        $healthy = [];
        $broken = [];
        $rows = $this->db->fetchAllAssociative(
            sprintf(
                'SELECT id, name, type, definition FROM classificationstore_keys WHERE type IN (%s)',
                implode(', ', array_fill(0, count(self::CS_ENCRYPTABLE_KEY_TYPES), '?'))
            ),
            self::CS_ENCRYPTABLE_KEY_TYPES
        );

        foreach ($rows as $row) {
            [$encrypted, $skipReason] = $this->encryptedKeyState($row);
            if (!$encrypted) {
                continue;
            }

            $report->add('definitions', SweepContainer::ClassificationStore);

            if ($skipReason === null) {
                $healthy[] = (int) $row['id'];

                continue;
            }

            $broken[] = (int) $row['id'];
            $report->skip(SweepContainer::ClassificationStore, 'key ' . $row['id'] . ' ' . $row['name'], $skipReason);
        }

        $targets = [];
        foreach (array_unique($classIds) as $classId) {
            $eavTable = 'object_classificationstore_data_' . $classId;
            foreach (['value', 'value2'] as $column) {
                if ($healthy !== []) {
                    $targets[] = new SweepTarget(SweepContainer::ClassificationStore, $eavTable, $column, false, $healthy);
                }
                if ($broken !== []) {
                    $targets[] = new SweepTarget(SweepContainer::ClassificationStore, $eavTable, $column, false, $broken, 'the key definition has no delegate');
                }
            }

            if ($healthy === [] && $broken === []) {
                continue;
            }

            $targets[] = new SweepTarget(
                SweepContainer::ClassificationStore,
                'object_classificationstore_doc_' . $classId,
                'values',
                false,
                [],
                // the document carries every key of its group, so it is written as long as one of them
                // is healthy; a document of malformed keys alone is read to be counted, like its EAV row
                $healthy !== [] ? null : 'the key definition has no delegate',
                'checksum',
                true
            );
        }

        return $targets;
    }

    /**
     * Whether a key config holds encrypted values, and - when it does - what is wrong with its
     * definition.
     *
     * Asked of the definition that answers for the key's VALUE rather than of the type the key is
     * DECLARED with. A `multiValue` key declares the variants its values may carry and nothing about
     * the values themselves: everything about the value is the inner type's, and both engines resolve
     * that at one boundary ({@see ClassificationstoreService::getValueDefinition()}), which unwraps a
     * chain of any length and stops ON an `encryptedField`. So a key defined as
     * `multiValue<encryptedField<input>>` is stored with `type = 'multiValue'` and encrypts, and a
     * discovery reading the `type` column alone found none of them: both id lists stayed empty, the
     * document table went unvisited with them, and the run reported no dependency at all on the
     * retired key while live values still needed it - the one number the key is retired on.
     *
     * The health question is the same one {@see self::fieldTarget()} asks of a class field: a wrapper
     * naming no inner type, or an `encryptedField` without a delegate, is a definition whose values
     * can be read and counted but not rewritten.
     *
     * @param array<string, mixed> $row
     *
     * @return array{bool, ?string} whether the key holds ciphertext, and the reason its values may be
     *                              read but not written
     */
    private function encryptedKeyState(array $row): array
    {
        $declared = (string) $row['type'];
        $blob = json_decode((string) $row['definition'], true);

        try {
            $field = is_array($blob) && $blob !== []
                ? ClassificationstoreService::getFieldDefinitionFromJson($blob, $declared)
                : null;
            $value = ClassificationstoreService::getValueDefinition($field);
        } catch (Throwable $e) {
            // A definition blob is configuration and can be anything an import left behind, so a blob
            // that cannot be rebuilt at all is reported rather than thrown: it says nothing about
            // whether the key encrypts, and one malformed config must not take a whole container out
            // of the sweep. A key DECLARED encrypted is still counted and its rows still read.
            return [$declared === self::CS_KEY_TYPE, 'the key definition could not be read: ' . $e->getMessage()];
        }

        if (!$value instanceof EncryptedField) {
            // includes the `encryptedField` whose blob is empty, which rebuilds as no definition at
            // all and is still a key whose stored values are ciphertext
            return [$declared === self::CS_KEY_TYPE, 'the key definition has no delegate'];
        }

        return [
            true,
            $value->getDelegate() instanceof ClassDefinition\Data ? null : 'the key definition has no delegate',
        ];
    }

    private function sweepTarget(SweepTarget $target, SweepReport $report, bool $write, int $batchSize): void
    {
        // a table this instance does not have holds no values of it, and both classification store
        // engines' tables are named for every class that declares a store while only one of them is
        // ever created {@see self::classificationStoreTargets()}: silent on purpose
        if (!$this->tableExists($target->table)) {
            return;
        }

        // A column that is missing from a table that EXISTS is a different answer from a table this
        // instance does not have: the names here are derived from the class definitions, so the rows
        // the sweep cannot read are rows it expected to find. Reported AND failed, because
        // `requires_key` would otherwise read zero for a container nobody looked at - which is the
        // number the retired key is dropped on. A document table written before `checksum` existed is
        // exactly that case.
        foreach ([$target->column, $target->checksumColumn] as $column) {
            if ($column !== null && !$this->hasColumn($target->table, $column)) {
                $report->unscanned(
                    $target->container,
                    $target->table . '.' . $column,
                    'the table has no such column, so its values could not be read'
                );

                return;
            }
        }

        $primaryKey = $this->getPrimaryKey($target->table);
        if ($primaryKey === []) {
            $report->fail($target->container, $target->table, 'the table has no primary key');

            return;
        }

        $canWrite = $write && $target->skipReason === null;
        $quote = fn (string $name): string => $this->db->quoteIdentifier($name);
        $select = implode(', ', array_map($quote, [...$primaryKey, $target->column]));
        $order = implode(', ', array_map($quote, $primaryKey));
        $cursor = null;

        do {
            $where = $quote($target->column) . ' IS NOT NULL AND ' . $quote($target->column) . " <> ''";
            $params = [];
            if ($target->keyIds !== []) {
                $where .= ' AND ' . $quote('keyId') . ' IN (' . implode(', ', array_fill(0, count($target->keyIds), '?')) . ')';
                $params = $target->keyIds;
            }
            if ($cursor !== null) {
                $where .= ' AND (' . $order . ') > (' . implode(', ', array_fill(0, count($primaryKey), '?')) . ')';
                $params = [...$params, ...$cursor];
            }

            $rows = $this->db->fetchAllAssociative(
                sprintf('SELECT %s FROM %s WHERE %s ORDER BY %s LIMIT %d', $select, $quote($target->table), $where, $order, $batchSize),
                $params
            );

            $visited = [];
            foreach ($rows as $row) {
                $keyValues = array_map(static fn (string $name): mixed => $row[$name], $primaryKey);
                // the first column of the primary key is the object id in every table swept here
                $visited[(string) $keyValues[0]] = true;
                $this->sweepRow($target, $report, $canWrite, $primaryKey, $keyValues, (string) $row[$target->column]);
                $cursor = $keyValues;
            }

            // as the batch completes, and for every id it VISITED rather than the ids it wrote: a run
            // that is interrupted clears nothing at its end, and the run that finishes it finds those
            // rows current and writes nothing - so a cached copy holding only the retired key's
            // ciphertext would outlive a pair of runs that together report a converged sweep
            if ($write) {
                $this->clearCaches(array_keys($visited));
            }

            $this->afterBatch($target->container);
        } while (count($rows) === $batchSize);
    }

    /**
     * @param list<string> $primaryKey
     * @param list<mixed> $keyValues
     */
    private function sweepRow(
        SweepTarget $target,
        SweepReport $report,
        bool $canWrite,
        array $primaryKey,
        array $keyValues,
        string $stored
    ): void {
        $result = $this->rewriteStored($target, $stored);
        $id = $target->table . ' ' . json_encode(array_combine($primaryKey, $keyValues));
        $written = false;
        $failure = $result->failure;

        if ($failure === null && $canWrite && $result->rewritten > 0) {
            $written = $this->compareAndSwap($target, $primaryKey, $keyValues, $stored, $result->value);

            if (!$written) {
                // The bytes moved between the SELECT and the UPDATE, which on a live instance is an
                // ordinary save: encryption is randomized, so any save of this row changes them. What
                // the sweep answers is whether the row needs a retired key NOW, so it is read again and
                // judged on what it holds - a value the application has just written is under the
                // current key and is current, not a payload that could not be verified.
                $fresh = $this->rereadRow($target, $primaryKey, $keyValues);
                $failure = $fresh !== null && ($fresh->failure !== null || $fresh->rewritten > 0)
                    ? 'the value changed while the sweep ran'
                    : null;
                // the row is counted as it stands now; a value that is gone is counted under no key
                $result = $fresh ?? new RewriteResult('', 0, 0, [], []);
            }
        }

        if ($failure !== null) {
            $report->fail($target->container, $id, $failure);
        }

        $report->add('values', $target->container, array_sum($result->keysBefore));
        $report->add('current', $target->container, $result->current);
        $report->add('rewritten', $target->container, $written ? $result->rewritten : 0);

        // `left_with_older_key` counted for a column container as well, in the unit its other counts
        // are in: VALUES here, payloads for the two payload containers {@see self::sweepPayload()}.
        // Read off the same per-key state `requires_key` is, so the two columns agree - a dry run that
        // names a value as still requiring the retired key says it is left with it too, where it used
        // to report a non-zero `left` for versions and 0 for all six column containers in the one
        // situation. A row whose value could not be read at all counts as left whatever its key ids
        // say, which is how a payload counts a failure {@see PayloadRewriter::failed()}.
        $older = 0;
        foreach ($written ? $result->keysAfter : $result->keysBefore as $keyId => $count) {
            $report->require((string) $keyId, $target->container, $count);

            if ((string) $keyId !== $report->currentKeyId) {
                $older += $count;
            }
        }

        $report->add('left', $target->container, $failure !== null ? max($older, 1) : $older);
    }

    /**
     * @param list<string> $primaryKey
     * @param list<mixed> $keyValues
     */
    private function compareAndSwap(SweepTarget $target, array $primaryKey, array $keyValues, string $old, string $new): bool
    {
        $quote = fn (string $name): string => $this->db->quoteIdentifier($name);
        $type = $target->rawBinary ? ParameterType::BINARY : ParameterType::STRING;

        $set = $quote($target->column) . ' = ?';
        $values = [$new];
        $types = [$type];

        if ($target->checksumColumn !== null) {
            // a column derived from the stored encoding has to move with it, or the owner of the table
            // reads the row as one that was written behind its back
            // {@see \Pimcore\Model\DataObject\Classificationstore\Engine\DocumentEngine::rewriteDocument()}
            $set .= ', ' . $quote($target->checksumColumn) . ' = ?';
            $values[] = sha1($new);
            $types[] = ParameterType::STRING;
        }

        $sql = sprintf(
            'UPDATE %s SET %s WHERE %s AND %s',
            $quote($target->table),
            $set,
            implode(' AND ', array_map(static fn (string $name): string => $quote($name) . ' = ?', $primaryKey)),
            $this->comparesStoredBytes($target, $quote)
        );
        $types = [...$types, ...array_fill(0, count($keyValues), ParameterType::STRING), $type];

        return $this->db->executeStatement($sql, [...$values, ...$keyValues, $old], $types) === 1;
    }

    /**
     * The COMPARE half of the compare-and-swap: the row still holds the bytes the sweep read.
     *
     * A text container is compared as binary explicitly, because its own collation does not compare
     * bytes. `values` of a classification store document is LONGTEXT under `utf8mb4_unicode_520_ci`
     * ({@see \Pimcore\Model\DataObject\Classificationstore\Engine\DocumentEngine::createUpdateTables()}),
     * and a block column is text as well: under that collation `= ?` equates two values that differ in
     * the CASE of their letters and - it being a PAD SPACE collation - in the spaces they end on.
     *
     * That is reachable, not theoretical. The ciphertext of a value whose plaintext did not change is
     * kept exactly as it was stored ({@see DocumentEngine::encodeValue()}), so a concurrent save that
     * changes nothing but the capitalisation of an ordinary sibling of the encrypted key in the same
     * group writes a document whose encrypted bytes are identical and whose text differs only in case.
     * The comparison accepted it, the UPDATE wrote the copy this sweep had read, and a save that had
     * already committed was silently rolled back.
     *
     * A raw binary column needs no cast: a `LONGBLOB` ({@see EncryptedField::getColumnType()}) bound as
     * {@see ParameterType::BINARY} is compared byte for byte already.
     *
     * Comparing bytes at all assumes that the bytes this process read are the bytes the column holds,
     * which is true because every Pimcore table is `utf8mb4` - the charset the connection reads in, so
     * nothing is converted on the way out and nothing has to be converted back.
     *
     * @param callable(string): string $quote
     */
    private function comparesStoredBytes(SweepTarget $target, callable $quote): string
    {
        return $target->rawBinary
            ? $quote($target->column) . ' = ?'
            : $quote($target->column) . ' = CAST(? AS BINARY)';
    }

    /**
     * The stored value as it is now, rewrite-checked but not written: what a row that lost the
     * compare-and-swap actually holds.
     *
     * @param list<string> $primaryKey
     * @param list<mixed> $keyValues
     *
     * @return ?RewriteResult null when the row, or its value, is gone
     */
    private function rereadRow(SweepTarget $target, array $primaryKey, array $keyValues): ?RewriteResult
    {
        $quote = fn (string $name): string => $this->db->quoteIdentifier($name);
        $stored = $this->db->fetchOne(
            sprintf(
                'SELECT %s FROM %s WHERE %s',
                $quote($target->column),
                $quote($target->table),
                implode(' AND ', array_map(static fn (string $name): string => $quote($name) . ' = ?', $primaryKey))
            ),
            $keyValues
        );

        if ($stored === false || $stored === null || $stored === '') {
            return null;
        }

        return $this->rewriteStored($target, (string) $stored);
    }

    /**
     * What a stored value is: a classification store document is read through its structure, everything
     * else is the ciphertext or the container that holds it
     * {@see PayloadRewriter::rewriteDocument()}.
     */
    private function rewriteStored(SweepTarget $target, string $stored): RewriteResult
    {
        return $target->jsonDocument
            ? $this->rewriter->rewriteDocument($stored)
            : $this->rewriter->rewriteValue($stored, $target->rawBinary);
    }

    /**
     * Whether a table has a column, asked of the column NAMES rather than of the keys the schema
     * manager returns them under.
     *
     * A name that is a reserved word of the platform is keyed by its QUOTED form: the classification
     * store document's own column comes back as `` `values` `` ({@see
     * \Pimcore\Model\DataObject\Classificationstore\Engine\DocumentEngine::createUpdateTables()}),
     * and a lookup of the plain name among those keys answered "the table has no such column" for a
     * column that is right there - which skipped every document target of the instance before a row
     * was read, so `requires_key` reported zero for the one container the sweep exists to count.
     *
     * The shape is not the document's alone: a column of a data table is named for its FIELD
     * ({@see self::fieldTarget()}), so an encrypted field called `values`, `rank` or `system` was
     * skipped the same way.
     *
     * Read from `information_schema`, like {@see self::getPrimaryKey()} beside it: it answers with the
     * name the table holds and nothing else, so there is no quoting to undo and no schema manager
     * convention to track.
     */
    private function hasColumn(string $table, string $column): bool
    {
        $this->columns[$table] ??= array_map(
            static fn (mixed $name): string => strtolower((string) $name),
            $this->db->fetchFirstColumn(
                'SELECT COLUMN_NAME FROM information_schema.COLUMNS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?',
                [$table]
            )
        );

        return in_array(strtolower($column), $this->columns[$table], true);
    }

    /**
     * The tables this schema holds, read once per run.
     *
     * Asked of `information_schema` like {@see self::hasColumn()} and {@see self::getPrimaryKey()}
     * beside it, and read for the whole schema at once because discovery asks it about tables that
     * are NOT there - which of a class's container tables exist is the fact that says whether a
     * definition nobody could build has data behind it.
     *
     * @return list<string>
     *
     * @throws Exception
     */
    private function tables(): array
    {
        if ($this->tables !== null) {
            return $this->tables;
        }

        $tables = $this->db->fetchFirstColumn(
            'SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()'
        );

        // An instance with no table at all is not a thing: this is a connection that cannot see its
        // schema, and every target would then read as a table this instance does not have - a whole
        // sweep reporting zeros for containers it never looked at. Thrown rather than reported,
        // because nothing was read and nothing was written.
        if ($tables === []) {
            throw new Exception('the schema of this connection holds no table, so nothing could be swept');
        }

        return $this->tables = array_map(static fn (mixed $name): string => (string) $name, $tables);
    }

    /**
     * @throws Exception
     */
    private function tableExists(string $table): bool
    {
        foreach ($this->tables() as $name) {
            if (strcasecmp($name, $table) === 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<string>
     */
    private function getPrimaryKey(string $table): array
    {
        return $this->primaryKeys[$table] ??= $this->db->fetchFirstColumn(
            "SELECT COLUMN_NAME FROM information_schema.KEY_COLUMN_USAGE
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND CONSTRAINT_NAME = 'PRIMARY'
             ORDER BY ORDINAL_POSITION",
            [$table]
        );
    }

    private function sweepVersions(SweepReport $report, bool $write, int $batchSize): void
    {
        $last = 0;
        do {
            $rows = $this->db->fetchAllAssociative(
                sprintf('SELECT id FROM versions WHERE ctype = ? AND id > ? ORDER BY id LIMIT %d', $batchSize),
                ['object', $last]
            );

            foreach ($rows as $row) {
                $last = (int) $row['id'];
                $version = Version::getById($last);
                $payload = $version === null ? null : $this->versionStorage->loadMetaData($version);
                if ($version === null || $payload === null || !$this->rewriter->hasMarker($payload)) {
                    continue;
                }

                $this->sweepPayload(
                    $report,
                    SweepContainer::Version,
                    'version ' . $last,
                    $payload,
                    $write,
                    fn (): string => (string) $this->versionStorage->loadMetaData($version),
                    fn (string $new) => $this->versionStorage->save($version, $new, null)
                );
            }

            $this->afterBatch(SweepContainer::Version);
        } while (count($rows) === $batchSize);
    }

    private function sweepRecycleBin(SweepReport $report, bool $write, int $batchSize): void
    {
        $storage = Storage::get('recycle_bin');
        $last = 0;
        do {
            $rows = $this->db->fetchAllAssociative(
                sprintf('SELECT id FROM recyclebin WHERE id > ? ORDER BY id LIMIT %d', $batchSize),
                [$last]
            );

            foreach ($rows as $row) {
                $last = (int) $row['id'];
                $item = RecyclebinItem::getById($last);
                $file = $item?->getStorageFile();
                if ($file === null || !$storage->fileExists($file)) {
                    continue;
                }

                $payload = $storage->read($file);
                if (!$this->rewriter->hasMarker($payload)) {
                    continue;
                }

                $this->sweepPayload(
                    $report,
                    SweepContainer::RecycleBin,
                    'recyclebin ' . $file,
                    $payload,
                    $write,
                    static fn (): string => $storage->read($file),
                    static fn (string $new) => $storage->write($file, $new)
                );
            }

            $this->afterBatch(SweepContainer::RecycleBin);
        } while (count($rows) === $batchSize);
    }

    private function sweepPayload(
        SweepReport $report,
        SweepContainer $container,
        string $name,
        string $payload,
        bool $write,
        callable $reread,
        callable $store
    ): void {
        $result = $this->rewriter->rewriteSerialized($payload);
        $failure = $result->failure;
        $written = false;

        if ($failure === null && $write && $result->rewritten > 0) {
            // the payload is stored only if nobody wrote it since it was read
            if ($reread() === $payload) {
                $store($result->value);
                $written = true;
            } else {
                $failure = 'the payload changed while the sweep ran';
            }
        }

        if ($failure !== null) {
            $report->fail($container, $name, $failure);
        }
        if ($failure !== null || (!$written && $result->rewritten > 0)) {
            $report->add('left', $container);
        }

        $report->add('values', $container);
        $report->add('rewritten', $container, $written ? 1 : 0);
        $report->add('current', $container, $result->rewritten === 0 && $failure === null ? 1 : 0);
        foreach (array_keys($written ? $result->keysAfter : $result->keysBefore) as $keyId) {
            $report->require((string) $keyId, $container);
        }
    }

    /**
     * @param list<int|string> $objectIds
     */
    private function clearCaches(array $objectIds): void
    {
        if ($objectIds === []) {
            return;
        }

        RuntimeCache::clear();
        foreach (array_chunk($objectIds, 500) as $chunk) {
            Cache::clearTags(array_map(static fn (int|string $id): string => Service::getElementCacheTag('object', $id), $chunk));
        }
    }

    private function appendJournal(SweepReport $report, string $path, ?string $retiredSince): void
    {
        $from = $this->retiredKeyInUseSince($report, $path, $retiredSince);
        $summary = $report->toArray();

        $entry = [
            'date' => date(DATE_ATOM),
            'current_key_ids' => [$report->currentKeyId],
            'retired_key_ids' => $report->retiredKeyIds,
            'rewritten' => $summary['rewritten'],
            'skipped' => $summary['skipped_count'],
            // the auditor reading this entry back is asking what the run covered, and a run whose
            // discovery was incomplete counted an unknown part of the instance {@see SweepReport::unscanned()}
            'discovery_complete' => $summary['discovery_complete'],
            'unscanned' => $report->unscanned,
            // beside it because it is read back for the same decision: these tables are ciphertext the
            // application can no longer reach and the retired key still can
            // {@see SweepReport::$tablesWithoutClass}
            'tables_without_class' => $report->tablesWithoutClass,
            'failed' => $report->failed,
            'exposure_window' => ['from' => $from, 'to' => date('Y-m-d')],
        ];

        $line = json_encode($entry, JSON_THROW_ON_ERROR) . "\n";
        // suppressed and judged by its return value: under the debug error handler a warning here is
        // an ErrorException, which would throw away the report the operator needs precisely because
        // the record of this run was not kept. The reason is reported below, with the path.
        $written = @file_put_contents($path, $line, FILE_APPEND | LOCK_EX);

        // The journal is the artefact the exposure window, the per-container counts and the next run's
        // `retired_key_in_use_since` are all read back from, so a run whose entry did not reach the disk
        // - an unwritable log directory under the console user, a full disk - has to say so and exit
        // non-zero. Reported rather than thrown: what the sweep already rewrote is in the report, and
        // the operator needs to read it precisely because the record of it was not kept.
        if ($written !== strlen($line)) {
            $report->journalError = sprintf(
                'the journal entry could not be written to %s (%s)',
                $path,
                $written === false ? 'the write failed' : sprintf('%d of %d bytes written', $written, strlen($line))
            );
        }
    }

    /**
     * The date the retired key became the current one, which is where what it could read begins.
     *
     * `--retired-since` is the operator's answer and wins. Otherwise the only dated fact this instance
     * holds about that key is the journal entry of the rotation that made it current, so the journal is
     * read back for it; when there is none the window has no start and says so. The age of the oldest
     * object is not a fact about the key: for every rotation after the first - where the retired key is
     * the previous first key rather than the original secret - it claims an exposure longer than
     * anything that was measured, which is the unsafe direction for the one question this journal is
     * kept to answer.
     *
     * The window is ONE window over every retired key of the ring, so its start is the EARLIEST such
     * rotation and not the latest: a ring of `[C, B, A]` reporting B's start omits the whole period A
     * was in use, and even a single retired key that was swept more than once has an entry per run -
     * the last of those is when the sweep ran, not when the key became current.
     *
     * Which is why every retired key has to be dated for the window to have a start AT ALL. Rotating
     * `[B, A]` to `[C, B, A]` is the ordinary case and the journal holds exactly one of the two: the
     * rotation that made B current, and nothing that dates the original instance key A, which no
     * rotation ever made current. Taking the earliest of what IS recorded answers B's date for a window
     * that also covers A - an exposure shorter than the one that happened, which is the unsafe
     * direction. So an undated retired key leaves the whole window without a start, and the operator
     * who knows when that key was deployed says so with `--retired-since`.
     */
    private function retiredKeyInUseSince(SweepReport $report, string $path, ?string $retiredSince): ?string
    {
        if ($retiredSince !== null) {
            // validated as Y-m-d by sweep(), so it is written as given {@see self::assertRetiredSince()}
            return $retiredSince;
        }

        if ($report->retiredKeyIds === [] || !is_readable($path)) {
            return null;
        }

        /** @var array<array-key, int> $since the earliest rotation that made a retired key current, by key id */
        $since = [];
        foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            $entry = json_decode($line, true);
            if (!is_array($entry) || !is_array($entry['current_key_ids'] ?? null)) {
                continue;
            }

            $date = strtotime((string) ($entry['date'] ?? ''));
            if ($date === false) {
                continue;
            }

            // per key, and the earliest entry of each: a key that was current for several runs has an
            // entry per run, and the comparison is made rather than the first line taken so that a
            // journal whose entries are not in date order - a clock that moved, two machines appending
            // - still reports the earliest of them
            foreach (array_intersect($entry['current_key_ids'], $report->retiredKeyIds) as $keyId) {
                if (!isset($since[$keyId]) || $date < $since[$keyId]) {
                    $since[$keyId] = $date;
                }
            }
        }

        foreach ($report->retiredKeyIds as $keyId) {
            if (!isset($since[$keyId])) {
                return null;
            }
        }

        // non-empty: the ring holds at least one retired key {@see $report->retiredKeyIds above} and the
        // loop above returned for any of them this journal does not date, so every one has an entry here
        return date('Y-m-d', min($since));
    }
}

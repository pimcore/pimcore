<?php

/**
 * This source file is available under the terms of the
 * Pimcore Open Core License (POCL)
 * Full copyright and license information is available in
 * LICENSE.md which is distributed with this source code.
 *
 *  @copyright  Copyright (c) Pimcore GmbH (https://www.pimcore.com)
 *  @license    Pimcore Open Core License (POCL)
 */

namespace Pimcore\Model\DataObject\Classificationstore\KeyConfig;

use Exception;
use Pimcore\Model;
use Pimcore\Model\DataObject\Classificationstore\LabelEntityType;
use Pimcore\Model\DataObject\Classificationstore\OptionLabel;
use Pimcore\Model\DataObject\Classificationstore\OptionLabelResolver;
use Pimcore\Model\DataObject\Classificationstore\Traits\CustomMetadataDaoTrait;
use Pimcore\Model\DataObject\Classificationstore\Traits\IdentifierDaoTrait;
use Pimcore\Model\DataObject\Classificationstore\Traits\LabelCleanupDaoTrait;
use Throwable;

/**
 * @internal
 *
 * @property \Pimcore\Model\DataObject\Classificationstore\KeyConfig $model
 */
class Dao extends Model\Dao\AbstractDao
{
    use CustomMetadataDaoTrait;
    use IdentifierDaoTrait;
    use LabelCleanupDaoTrait;

    const TABLE_NAME_KEYS = 'classificationstore_keys';

    private const COLUMN_LOCALIZED = 'localized';

    /**
     * Get the data for the object from database for the given id, or from the ID which is set in the object
     *
     *
     * @throws Model\Exception\NotFoundException
     */
    public function getById(?int $id = null): void
    {
        if ($id != null) {
            $this->model->setId($id);
        }

        $data = $this->db->fetchAssociative('SELECT * FROM ' . self::TABLE_NAME_KEYS . ' WHERE id = ?', [$this->model->getId()]);

        if ($data) {
            $this->assignVariablesToModel($this->castRow(static::hydrateCustomMetadata($this->model, $data)));
        } else {
            throw new Model\Exception\NotFoundException('KeyConfig with id: ' . $this->model->getId() . ' does not exist');
        }
    }

    /**
     *
     * @throws Exception
     */
    public function getByName(?string $name = null): void
    {
        if ($name != null) {
            $this->model->setName($name);
        }

        $name = $this->model->getName();
        $storeId = $this->model->getStoreId();

        $stmt = 'SELECT * FROM ' . self::TABLE_NAME_KEYS . ' WHERE name = ' . $this->db->quote($name) . ' and storeId = ' . $storeId;

        $data = $this->db->fetchAssociative($stmt);

        if ($data) {
            $this->assignVariablesToModel($this->castRow(static::hydrateCustomMetadata($this->model, $data)));
        } else {
            throw new Model\Exception\NotFoundException(sprintf('Classification store key config with name "%s" does not exist.', $name));
        }
    }

    /**
     *
     * @throws Model\Exception\NotFoundException
     */
    public function getByIdentifier(string $identifier): void
    {
        $data = $this->db->fetchAssociative(
            'SELECT * FROM ' . self::TABLE_NAME_KEYS . ' WHERE identifier = ? AND storeId = ?',
            [$identifier, $this->model->getStoreId()]
        );

        if ($data) {
            $this->assignVariablesToModel($this->castRow(static::hydrateCustomMetadata($this->model, $data)));
        } else {
            throw new Model\Exception\NotFoundException(sprintf('Classification store key config with identifier "%s" does not exist.', $identifier));
        }
    }

    /**
     * @throws Model\Exception\InvalidConfigException
     */
    public function assertIdentifierIsUnique(): void
    {
        $identifier = $this->model->getIdentifier();
        if ($identifier === null) {
            return;
        }

        $used = $this->db->fetchOne(
            'SELECT id FROM ' . self::TABLE_NAME_KEYS . ' WHERE identifier = ? AND storeId = ? AND id != ?',
            [$identifier, $this->model->getStoreId(), $this->model->getId() ?? 0]
        );

        if ($used !== false) {
            throw new Model\Exception\InvalidConfigException(sprintf('The identifier "%s" is already in use.', $identifier));
        }
    }

    /**
     * The field type the stored row carries and the wrapper delegate its stored definition names,
     * for a key that has a row. Both null for a key that has none, and for a row that names neither.
     *
     * Read from the table rather than from the model because the model carries what is about to be
     * written: telling a key that already IS of a withdrawn type from one being turned into it
     * needs the value that is there now ({@see Model\DataObject\Classificationstore\KeyConfig::save()}).
     *
     * @return array{0: ?string, 1: ?string}
     */
    public function fetchStoredTypes(): array
    {
        $id = $this->model->getId();
        if ($id === null) {
            return [null, null];
        }

        $row = $this->db->fetchAssociative(
            'SELECT `type`, JSON_UNQUOTE(JSON_EXTRACT(`definition`, \'$.delegateDatatype\')) AS delegateType'
            . ' FROM ' . self::TABLE_NAME_KEYS . ' WHERE id = ?',
            [$id]
        );

        if ($row === false) {
            return [null, null];
        }

        return [
            is_string($row['type']) && $row['type'] !== '' ? $row['type'] : null,
            is_string($row['delegateType']) && $row['delegateType'] !== '' ? $row['delegateType'] : null,
        ];
    }

    /**
     * The field type and the decoded definition blob of the stored row, for the refusal that has to
     * tell a configuration introducing an engine capability requirement from one whose row already
     * carries it ({@see Model\DataObject\Classificationstore\KeyConfig::save()}).
     *
     * `[null, null]` for a key with no row yet and for a row that is gone; the definition alone is
     * null for a blob that does not decode to an array, and the empty array for the `[]` a key
     * carries until a definition is set on it - neither names a declaration.
     *
     * The whole blob rather than one member of it, unlike {@see self::fetchStoredTypes()}: which
     * members a declaration is read from is the type's business
     * ({@see Model\DataObject\Classificationstore\KeyTypeSupport::requiredEngineFeatures()}), and
     * naming them in SQL here would put that knowledge in a second place.
     *
     * @return array{0: ?string, 1: ?array<string, mixed>}
     */
    public function fetchStoredDeclaration(): array
    {
        $id = $this->model->getId();
        if ($id === null) {
            return [null, null];
        }

        $row = $this->db->fetchAssociative(
            'SELECT `type`, `definition` FROM ' . self::TABLE_NAME_KEYS . ' WHERE id = ?',
            [$id]
        );

        if ($row === false) {
            return [null, null];
        }

        $definition = is_string($row['definition']) ? json_decode($row['definition'], true) : null;

        return [
            is_string($row['type']) && $row['type'] !== '' ? $row['type'] : null,
            is_array($definition) ? $definition : null,
        ];
    }

    /**
     * @throws Exception
     */
    public function save(): void
    {
        if (!$this->model->getId()) {
            $this->createAndUpdate();

            return;
        }

        $this->update();
    }

    /**
     * Deletes object from database, together with this key's own labels and the labels of its
     * options.
     *
     * The option label rows would also go by themselves - `classificationstore_option_labels`.`keyId`
     * is a real foreign key with ON DELETE CASCADE - but a cascade is invisible to the request-scoped
     * memo of {@see OptionLabelResolver}, which would keep answering with the labels of a key that no
     * longer exists for the rest of the request. Deleting them through the model instead is what
     * invalidates that memo, the way every other label write does.
     *
     * @throws Throwable
     */
    public function delete(): void
    {
        $this->writeAtomically(function (): void {
            $id = $this->model->getId();

            if ($id !== null) {
                (new OptionLabel())->getDao()->deleteByKey($id);
            }

            $this->deleteWithLabels(self::TABLE_NAME_KEYS, LabelEntityType::Key);
        });
    }

    /**
     * @throws Exception
     */
    public function update(): void
    {
        // the group relations deleted on the transition to disabled, the row itself and the identifier change as one unit
        $this->writeAtomically(function (): void {
            $id = $this->model->getId();
            $identifier = $this->model->getIdentifier();
            $identifierPending = $this->isIdentifierPending(self::TABLE_NAME_KEYS, $id, $identifier);

            $ts = time();
            $this->model->setModificationDate($ts);

            $data = [];
            $type = $this->model->getObjectVars();

            foreach ($type as $key => $value) {
                // a key built with `new` carries no title of its own, and must not clear a stored one
                if ($key === 'title' && !$this->model->isTitleInitialized() && !$this->model->isTitleSeeded()) {
                    continue;
                }

                // a key built with `new` carries no localization of its own either, and a stored
                // flag must survive a save that never decided about it
                if ($key === self::COLUMN_LOCALIZED && !$this->model->isLocalizedInitialized()) {
                    continue;
                }

                // a key built with `new` has not decided about the flag either: it must neither disable
                // a stored key nor, by that, delete its group assignments
                if ($key === 'enabled' && !$this->model->isEnabledInitialized()) {
                    continue;
                }

                // written by writeIdentifier(), which is the only place allowed to touch the column
                if ($key === 'identifier') {
                    continue;
                }

                if (in_array($key, $this->getValidTableColumns(self::TABLE_NAME_KEYS))) {
                    if ($key === self::COLUMN_CUSTOM_METADATA) {
                        // JSON text, not a serialized payload; written only once loaded or explicitly set
                        if ($this->model->isCustomMetadataInitialized()) {
                            $data[$key] = static::encodeCustomMetadata($value);
                        }

                        continue;
                    }

                    if (is_bool($value)) {
                        $value = (int) $value;

                        if (!$value && $key === 'enabled' && $this->isStoredEnabledForUpdate((int) $this->model->getId())) {
                            $this->db->delete(
                                Model\DataObject\Classificationstore\KeyGroupRelation\Dao::TABLE_NAME_RELATIONS,
                                ['keyId' => $this->model->getId()]);
                        }
                    }
                    if (is_array($value) || is_object($value)) {
                        if ($this->model->getType() == 'select') {
                            $value = json_encode($value);
                        } else {
                            $value = \Pimcore\Tool\Serialize::serialize($value);
                        }
                    }

                    $data[$key] = $value;
                }
            }

            $this->updateRow(self::TABLE_NAME_KEYS, $data, (int) $this->model->getId());

            if ($identifierPending) {
                $this->writeIdentifier(self::TABLE_NAME_KEYS, (int) $id, (string) $identifier);
            }
        });
    }

    /**
     * A current read, so a transition another request has just committed is not missed; NULL counts as disabled.
     *
     * Lock order: the key's relation rows first, then the key row - the order a writer of a single
     * assignment (KeyGroupRelation\Dao::update()) takes them in, since it holds its relation row
     * and only then a shared foreign-key lock on the key row. Both sides acquire in the same order, so
     * a concurrent disable and assignment wait for each other instead of deadlocking. Not exercised
     * against a running server.
     */
    private function isStoredEnabledForUpdate(int $id): bool
    {
        $this->db->fetchAllAssociative(
            'SELECT `keyId` FROM `' . Model\DataObject\Classificationstore\KeyGroupRelation\Dao::TABLE_NAME_RELATIONS
            . '` WHERE `keyId` = ? FOR UPDATE',
            [$id]
        );

        return (bool) $this->db->fetchOne(
            'SELECT `enabled` FROM `' . self::TABLE_NAME_KEYS . '` WHERE `id` = ? FOR UPDATE',
            [$id]
        );
    }

    public function create(): void
    {
        $ts = time();
        $this->model->setCreationDate($ts);
        $this->model->setModificationDate($ts);

        $this->db->insert(self::TABLE_NAME_KEYS, []);

        $this->model->setId((int) $this->db->lastInsertId());
    }

    /**
     * The row as the model takes it. The tri-state `localized` column is left as NULL, which
     * {@see Model\AbstractModel::setValues()} skips, so the property keeps its default and the key
     * stays on the flag of the class definition field. A row that carries no such column at all -
     * the table of an installation whose migrations have not run yet - reads the same way.
     *
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    private function castRow(array $data): array
    {
        $data['enabled'] = (bool)$data['enabled'];
        $data[self::COLUMN_LOCALIZED] = isset($data[self::COLUMN_LOCALIZED])
            ? (bool)$data[self::COLUMN_LOCALIZED]
            : null;

        return $data;
    }
}

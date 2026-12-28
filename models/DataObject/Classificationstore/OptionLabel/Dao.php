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

namespace Pimcore\Model\DataObject\Classificationstore\OptionLabel;

use Pimcore;
use Pimcore\Db\Helper;
use Pimcore\Model;
use Pimcore\Model\DataObject\Classificationstore;
use Pimcore\Model\DataObject\Classificationstore\OptionLabelResolver;
use Pimcore\Model\Exception\NotFoundException;

/**
 * @internal
 *
 * @property Classificationstore\OptionLabel $model
 */
class Dao extends Model\Dao\AbstractDao
{
    public const TABLE_NAME_OPTION_LABELS = 'classificationstore_option_labels';

    /**
     * @throws NotFoundException
     */
    public function getByOption(int $keyId, string $optionValue, string $language): void
    {
        $data = $this->db->fetchAssociative(
            'SELECT * FROM `' . self::TABLE_NAME_OPTION_LABELS . '`'
            . ' WHERE `keyId` = ? AND `optionValue` = ? AND `language` = ?',
            [$keyId, $optionValue, $language]
        );

        if ($data === false) {
            throw new NotFoundException(sprintf(
                'Classification store option label of key %d, option "%s" in language "%s" does not exist.',
                $keyId,
                $optionValue,
                $language
            ));
        }

        $this->assignRowToModel($data);
    }

    /**
     * Hydrates the model from a row, for this DAO and for the listing alike. `label` is set
     * directly rather than left to assignVariablesToModel(), which skips a NULL.
     *
     * @param array<string, mixed> $row
     */
    public function assignRowToModel(array $row): void
    {
        $this->assignVariablesToModel([
            'keyId' => (int) $row['keyId'],
            'optionValue' => (string) $row['optionValue'],
            'language' => (string) $row['language'],
        ]);

        $this->model->setLabel(($row['label'] ?? null) === null ? null : (string) $row['label']);
    }

    public function save(): void
    {
        $this->update();
    }

    public function update(): void
    {
        Helper::upsert(
            $this->db,
            self::TABLE_NAME_OPTION_LABELS,
            [
                'keyId' => $this->model->getKeyId(),
                'optionValue' => $this->model->getOptionValue(),
                'language' => $this->model->getLanguage(),
                'label' => $this->model->getLabel(),
            ],
            $this->getPrimaryKey(self::TABLE_NAME_OPTION_LABELS)
        );

        $this->invalidateResolvedOptionLabels();
    }

    /**
     * Deletes the label of one option in one language.
     */
    public function delete(): void
    {
        $this->db->delete(self::TABLE_NAME_OPTION_LABELS, [
            'keyId' => $this->model->getKeyId(),
            'optionValue' => $this->model->getOptionValue(),
            'language' => $this->model->getLanguage(),
        ]);

        $this->invalidateResolvedOptionLabels();
    }

    /**
     * Deletes every option label of one key, and drops what the resolver holds for it.
     *
     * Called by {@see Classificationstore\KeyConfig\Dao::delete()} for the deletion of the key
     * itself. Those rows would cascade away without it - `keyId` is a real foreign key - but the
     * memo would not, which is why the deletion goes through here rather than being left to the
     * database.
     */
    public function deleteByKey(int $keyId): void
    {
        $this->db->delete(self::TABLE_NAME_OPTION_LABELS, ['keyId' => $keyId]);

        Pimcore::getContainer()->get(OptionLabelResolver::class)->invalidate($keyId);
    }

    /**
     * An option label dispatches no event, so the request-scoped resolver is invalidated here.
     */
    private function invalidateResolvedOptionLabels(): void
    {
        Pimcore::getContainer()
            ->get(OptionLabelResolver::class)
            ->invalidate($this->model->getKeyId());
    }
}

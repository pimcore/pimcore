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

namespace Pimcore\Model\DataObject\Classificationstore;

use Pimcore\Model;
use Pimcore\Model\Exception\InvalidConfigException;
use Pimcore\Model\Exception\NotFoundException;

/**
 * The translated label of one option of a select or multiselect classification store key,
 * addressed by (keyId, optionValue, language).
 *
 * The option is addressed by the `value` it writes onto the object, never by the authored label or
 * by its position: the label is the thing being replaced and the order is editorial.
 *
 * @method \Pimcore\Model\DataObject\Classificationstore\OptionLabel\Dao getDao()
 * @method void save()
 * @method void delete()
 */
final class OptionLabel extends Model\AbstractModel
{
    private const LANGUAGE_MAX_LENGTH = 16;

    private const OPTION_VALUE_MAX_LENGTH = 255;

    protected int $keyId;

    protected string $optionValue;

    protected string $language;

    /**
     * The translated label, null when the row stands for "no translation stored".
     */
    protected ?string $label = null;

    public static function create(): self
    {
        return new self();
    }

    public static function getByOption(int $keyId, string $optionValue, string $language): ?self
    {
        try {
            $optionLabel = new self();
            $optionLabel->getDao()->getByOption($keyId, $optionValue, $language);

            return $optionLabel;
        } catch (NotFoundException) {
            return null;
        }
    }

    public function getKeyId(): int
    {
        return $this->keyId;
    }

    public function setKeyId(int $keyId): void
    {
        $this->keyId = $keyId;
    }

    public function getOptionValue(): string
    {
        return $this->optionValue;
    }

    /**
     * @throws InvalidConfigException
     */
    public function setOptionValue(string $optionValue): void
    {
        // strict SQL mode is off by default, so a value too long for the column would be truncated.
        // the column is utf8mb4, and its width is in characters - which is what has to be counted
        if (mb_strlen($optionValue, 'UTF-8') > self::OPTION_VALUE_MAX_LENGTH) {
            throw new InvalidConfigException(
                sprintf('"%s" is longer than a classification store option value may be labelled by.', $optionValue)
            );
        }

        $this->optionValue = $optionValue;
    }

    public function getLanguage(): string
    {
        return $this->language;
    }

    /**
     * @throws InvalidConfigException
     */
    public function setLanguage(string $language): void
    {
        // the same counted the same way, although every real locale tag is ASCII either way
        if (mb_strlen($language, 'UTF-8') > self::LANGUAGE_MAX_LENGTH) {
            throw new InvalidConfigException(
                sprintf('"%s" is longer than a classification store label language may be.', $language)
            );
        }

        $this->language = $language;
    }

    public function getLabel(): ?string
    {
        return $this->label;
    }

    public function setLabel(?string $label): void
    {
        $this->label = $label;
    }
}

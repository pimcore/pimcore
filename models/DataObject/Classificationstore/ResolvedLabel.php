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

/**
 * What a title or description lookup produced, together with where it came from.
 *
 * A caller that renders the value needs {@see self::getValue()} alone. A caller that has to decide
 * whether the string still wants translating needs to know more than "something answered": the last
 * stored rung of the title chain is the key's own `title` column, which the create path fills with
 * the technical name, so a value from there is not a label anybody wrote. Only
 * {@see self::isFromLabelRow()} is the honest signal for "this is already the text for the
 * requested language, leave it alone".
 *
 * The two travel together in one object rather than as a value plus a separate `has...()` question,
 * because a second question is a second walk a caller can pair with the wrong answer - and because
 * three of the four combinations are reachable and the fourth, a label row with no value, is not:
 * the named constructors are the only way in, and the chain skips a row whose field is NULL or
 * empty, so `isFromLabelRow()` implies a non-null value.
 *
 * Part of {@see ResolvedLabelProviderInterface} rather than @internal: the packages bound to that
 * contract read this.
 */
final readonly class ResolvedLabel
{
    private function __construct(
        private ?string $value,
        private bool $fromLabelRow,
    ) {
    }

    /**
     * A row of `classificationstore_labels` answered, in the requested language or one it falls
     * back to. This is the only state a caller may read as "already translated".
     */
    public static function fromLabelRow(string $value): self
    {
        return new self($value, true);
    }

    /**
     * The entity's own column answered: the key's `title`, or any entity's `description`. Stored,
     * but in no particular language and possibly only the technical name.
     */
    public static function fromOwnColumn(string $value): self
    {
        return new self($value, false);
    }

    /**
     * Nothing is stored for the entity. The title chain has one more rung after this one, the
     * technical name, which is a render-time fallback rather than a stored value.
     */
    public static function none(): self
    {
        return new self(null, false);
    }

    public function getValue(): ?string
    {
        return $this->value;
    }

    public function isFromLabelRow(): bool
    {
        return $this->fromLabelRow;
    }
}

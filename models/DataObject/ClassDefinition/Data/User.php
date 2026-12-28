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

namespace Pimcore\Model\DataObject\ClassDefinition\Data;

use Exception;
use Pimcore\Model;
use Pimcore\Model\DataObject;
use Pimcore\Model\DataObject\ClassDefinition\DynamicOptionsProvider\UserOptionsProvider;
use Pimcore\Model\DataObject\ClassDefinition\Service;
use Pimcore\Model\DataObject\Concrete;
use Pimcore\Model\Element\StructuredValidationException;
use Pimcore\Model\Element\ValidationMessageKey;
use Pimcore\Tool;

class User extends Model\DataObject\ClassDefinition\Data\Select
{
    /**
     * @internal
     */
    public bool $unique = false;

    /**
     * @see ResourcePersistenceAwareInterface::getDataFromResource
     *
     * @param null|Model\DataObject\Concrete $object
     *
     */
    public function getDataFromResource(mixed $data, ?Concrete $object = null, array $params = []): ?string
    {
        if (!empty($data)) {
            try {
                $this->checkValidity($data, true, $params);
            } catch (Exception $e) {
                $data = null;
            }
        }

        return $data ? (string) $data : null;
    }

    /**
     * @see ResourcePersistenceAwareInterface::getDataForResource
     *
     * @param Model\DataObject\Concrete|null $object
     *
     */
    public function getDataForResource(mixed $data, ?DataObject\Concrete $object = null, array $params = []): ?string
    {
        if (!empty($data)) {
            try {
                $this->checkValidity($data, true, $params);
            } catch (Exception $e) {
                $data = null;
            }
        }

        return $data;
    }

    /**
     * @internal
     */
    public function configureOptions(): void
    {
        $list = new Model\User\Listing();
        $list->setOrder('asc');
        $list->setOrderKey('name');

        $options = [];
        foreach ($list->getDao()->loadOptionRows() as $row) {
            $value = $row['name'];
            $first = $row['firstname'];
            $last = $row['lastname'];
            if (!empty($first) || !empty($last)) {
                $value .= ' (' . $first . ' ' . $last . ')';
            }
            $options[] = [
                'value' => (int) $row['id'],
                'key' => $value,
            ];
        }
        $this->setOptions($options);
    }

    /**
     * @internal
     *
     * The options for the users the object holds in this field, instead of one per backend user.
     *
     * Returns null when the held value cannot be read from the given context - an object that is
     * not a Concrete, a container this context does not address, a value that is not a user id. The
     * caller then keeps the list it already had, because an empty list leaves the stored value with
     * no label to render; {@see narrowsLayoutOptions()} reports which of the two a context gets.
     * Where it does answer, the list is one on-demand request away from the full one, and never
     * carries a user the object does not hold.
     *
     * @return array<int, array{value: int, key: string}>|null
     */
    public function getOptionsForHeldValues(array $context): ?array
    {
        $object = $context['object'] ?? null;
        if (!$object instanceof Concrete) {
            return null;
        }

        $ids = $this->getHeldUserIds($object, $context);
        if ($ids === null) {
            return null;
        }

        $options = [];
        foreach ($ids as $id) {
            $user = Model\User::getById($id);
            if ($user instanceof Model\User) {
                $options[(int) $user->getId()] = [
                    'value' => $user->getId(),
                    'key' => $this->getOptionKey($user),
                ];
            }
        }

        return array_values($options);
    }

    /**
     * @internal
     *
     * Whether a layout enriched with this context gets the users the object holds in this field,
     * rather than the full list: only then do the options vary with the object.
     *
     * Addressing the holder takes a context that names its container - a field collection item, a
     * block item and a classification store key are enriched without one - and, where it names no
     * container at all, a definition that is the object class' own field of that name.
     */
    public function narrowsLayoutOptions(array $context): bool
    {
        if (!($context['object'] ?? null) instanceof Concrete) {
            return false;
        }

        $containerType = $context['containerType'] ?? null;
        if ($containerType !== null && $containerType !== 'objectbrick') {
            // a field collection item, a block item or a classification store key: the context
            // carries no index or key this can address the holder by
            return false;
        }

        $localized = $this->isLocalizedIn($context);
        $subContainerType = $context['subContainerType'] ?? null;
        if (!$localized && $subContainerType !== null) {
            // a block of the class' own layout is addressed by its name; anything nested deeper is not
            return $containerType === null
                && $subContainerType === 'block'
                && is_string($context['subContainerKey'] ?? null)
                && $this->isTheClassOwnBlockFieldOf($context['object'], $context['subContainerKey']);
        }

        if ($containerType === 'objectbrick') {
            return true;
        }

        // a container the context does not name at all: the field collection layout is enriched
        // exactly as the object's own is, so only the definition itself tells the two apart
        return $this->isTheClassOwnFieldOf($context['object'], $localized);
    }

    private function isLocalizedIn(array $context): bool
    {
        return ($context['ownerType'] ?? null) === 'localizedfield'
            || ($context['subContainerType'] ?? null) === 'localizedfield';
    }

    /**
     * The distinct ids this object holds in this field, across every language the field is
     * localized in, or null when they cannot be read from this context.
     *
     * @return int[]|null
     */
    private function getHeldUserIds(Concrete $object, array $context): ?array
    {
        if (!$this->narrowsLayoutOptions($context)) {
            return null;
        }

        $containerType = $context['containerType'] ?? null;
        $localized = $this->isLocalizedIn($context);

        try {
            $holder = $containerType === 'objectbrick'
                ? $this->getBrickHolder($object, $context)
                : $object;

            if ($holder === null) {
                // the brick is not set on this object, so it holds nothing
                return [];
            }

            $values = ($context['subContainerType'] ?? null) === 'block'
                ? $this->getHeldBlockValues($object, (string) $context['subContainerKey'])
                : $this->getHeldValues($holder, $localized);
        } catch (Exception $e) {
            // the holder cannot be addressed on this object: the context names a brick without the
            // fields to find it, or the holder has no getter for this field. An Error is NOT caught
            // here - a TypeError from an incompatible generated getter is a broken holder, and
            // answering it with the full list would hide the breakage behind the old payload.
            return null;
        }

        $ids = [];
        foreach ($values as $value) {
            if ($value instanceof DataObject\Data\EncryptedField) {
                // an encrypted field delegates its enrichment to this definition; the generated
                // getters unwrap the value themselves, a holder that does not must not be cast
                $value = $value->getPlain();
            }

            if ($value === null || $value === '') {
                continue;
            }

            $id = $this->toUserId($value);
            if ($id === null) {
                // not an id: casting it would name some unrelated user as the held one
                return null;
            }

            $ids[$id] = $id;
        }

        return array_values($ids);
    }

    /**
     * The user id a held value is, or null when it is not one.
     *
     * Integral values only: is_numeric() also answers true for '1.5' and '1e2', and casting either
     * names a user the object does not hold - (int) '1.5' is user 1 - leaving the editor with an
     * option whose value no longer matches the value of the field it is rendered for.
     */
    private function toUserId(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value;
        }

        if (is_string($value) && preg_match('/^\d+$/', $value) === 1) {
            return (int) $value;
        }

        return null;
    }

    /**
     * Whether this definition IS the object class' own field of that name - the one the object's
     * generated getter answers for - rather than a same-named field declared inside a container.
     *
     * Compared by identity, not by type: a field collection that declares the same name declares a
     * field of this same type with this same name, so a type match answers for the object's root
     * field and hands the layout a user the field collection does not hold. A layout that is not
     * the class' own (a custom layout, the super layout) carries its own copies, and a class with
     * more than one localizedfields container aggregates all but the first by reference; neither is
     * narrowed here, and {@see getOptionsForHeldValues()} leaves them the list they already had.
     */
    private function isTheClassOwnFieldOf(Concrete $object, bool $localized): bool
    {
        try {
            // NotFoundException when the object's class is gone; an Error is left to surface
            $class = $object->getClass();
        } catch (Exception $e) {
            return false;
        }

        // suppressed: enriching the class' own cached definition here would resolve this provider
        // again - one user listing per lookup - and leave the resolved list on it
        $context = ['suppressEnrichment' => true];

        if (!$localized) {
            return $class->getFieldDefinition($this->getName(), $context) === $this;
        }

        $localizedfields = $class->getFieldDefinition('localizedfields', $context);

        return $localizedfields instanceof Localizedfields
            && $localizedfields->getFieldDefinition($this->getName(), $context) === $this;
    }

    /**
     * Whether this definition IS the field of that name inside the class' own block of that name.
     */
    private function isTheClassOwnBlockFieldOf(Concrete $object, string $blockName): bool
    {
        try {
            $block = $object->getClass()->getFieldDefinition($blockName, ['suppressEnrichment' => true]);
        } catch (Exception $e) {
            return false;
        }

        return $block instanceof Block
            && $block->getFieldDefinition($this->getName(), ['suppressEnrichment' => true]) === $this;
    }

    /**
     * The values this field holds in every item of the block.
     *
     * @throws Exception when the block cannot be read from the object
     */
    private function getHeldBlockValues(Concrete $object, string $blockName): array
    {
        $getter = 'get' . ucfirst($blockName);
        if (!method_exists($object, $getter)) {
            throw new Exception('no getter ' . $getter . ' on ' . $object::class);
        }

        $values = [];
        foreach ((array) $object->$getter() as $item) {
            $element = is_array($item) ? ($item[$this->getName()] ?? null) : null;
            $values[] = $element instanceof DataObject\Data\BlockElement ? $element->getData() : null;
        }

        return $values;
    }

    /**
     * The brick data the context names, or null when this object does not have that brick set.
     *
     * @throws Exception when the context does not address a brick on this object
     */
    private function getBrickHolder(Concrete $object, array $context): ?DataObject\Objectbrick\Data\AbstractData
    {
        $outerFieldname = $context['outerFieldname'] ?? null;
        $containerKey = $context['containerKey'] ?? null;
        if (!is_string($outerFieldname) || !is_string($containerKey)) {
            throw new Exception('brick context without outerFieldname or containerKey');
        }

        $containerGetter = 'get' . ucfirst($outerFieldname);
        if (!method_exists($object, $containerGetter)) {
            throw new Exception('no getter ' . $containerGetter . ' on ' . $object::class);
        }

        $bricks = $object->$containerGetter();
        if (!$bricks instanceof DataObject\Objectbrick) {
            return null;
        }

        $brickGetter = 'get' . ucfirst($containerKey);
        if (!method_exists($bricks, $brickGetter)) {
            throw new Exception('no getter ' . $brickGetter . ' on ' . $bricks::class);
        }

        $brick = $bricks->$brickGetter();

        return $brick instanceof DataObject\Objectbrick\Data\AbstractData ? $brick : null;
    }

    /**
     * @throws Exception when this field cannot be read from the holder
     */
    private function getHeldValues(
        Concrete|DataObject\Objectbrick\Data\AbstractData $holder,
        bool $localized
    ): array {
        $getter = 'get' . ucfirst($this->getName());
        if (!method_exists($holder, $getter)) {
            throw new Exception('no getter ' . $getter . ' on ' . $holder::class);
        }

        if (!$localized) {
            return [$holder->$getter()];
        }

        // one options array serves every language tab of the editor
        $values = [];
        foreach (Tool::getValidLanguages() as $language) {
            $values[] = $holder->$getter($language);
        }

        return $values;
    }

    private function getOptionKey(Model\User $user): string
    {
        $value = $user->getName();
        $first = $user->getFirstname();
        $last = $user->getLastname();
        if (!empty($first) || !empty($last)) {
            $value .= ' (' . $first . ' ' . $last . ')';
        }

        return $value;
    }

    public function getOptionsProviderClass(): string
    {
        return '@' . UserOptionsProvider::class;
    }

    /**
     * The id, as the grid carried it before this field had an options provider.
     *
     * {@see Select::getDataForGrid()} answers a field with a provider with the value AND the whole
     * resolved list, once per cell: a grid of user fields would resolve one user listing per row,
     * and a consumer reading the cell would find an array where an id used to be. The labels the
     * grid needs come from the column definition, not from the cell.
     */
    public function getDataForGrid(mixed $data, ?Concrete $object = null, array $params = []): array|string|int|null
    {
        return $data;
    }

    public function checkValidity(mixed $data, bool $omitMandatoryCheck = false, array $params = []): void
    {
        if (!$omitMandatoryCheck && $this->getMandatory() && empty($data)) {
            throw (new StructuredValidationException('Empty mandatory field [ '.$this->getName().' ]'))
                ->setTranslation(ValidationMessageKey::MANDATORY);
        }

        if (!empty($data)) {
            $user = Model\User::getById((int)$data);
            if (!$user instanceof Model\User) {
                throw (new StructuredValidationException('Invalid user reference'))
                    ->setTranslation(ValidationMessageKey::INVALID_RELATION);
            }
        }
    }

    public function getDataForSearchIndex(DataObject\Localizedfield|DataObject\Fieldcollection\Data\AbstractData|DataObject\Objectbrick\Data\AbstractData|DataObject\Concrete $object, array $params = []): string
    {
        return '';
    }

    public static function __set_state(array $data): static
    {
        return parent::__set_state($data);
    }

    public function __sleep(): array
    {
        $vars = get_object_vars($this);
        unset($vars['options']);

        return array_keys($vars);
    }

    public function enrichFieldDefinition(array $context = []): static
    {
        parent::enrichFieldDefinition($context);
        $this->configureOptionsIfUnresolved();

        return $this;
    }

    public function enrichLayoutDefinition(?Concrete $object, array $context = []): static
    {
        parent::enrichLayoutDefinition($object, $context);
        $this->configureOptionsIfUnresolved();

        return $this;
    }

    /**
     * Enrichment is not a load hook: FieldDefinitionEnrichmentModelTrait::getFieldDefinitions() and
     * getFieldDefinition() enrich definitions that the runtime cache already holds, and Concrete\Dao::getData()
     * calls getFieldDefinitions() for every object it loads, so in the admin context a definition is enriched
     * once per read rather than once per load. The list this definition has already resolved is therefore
     * reused for the rest of the request, which is as long as it can be trusted anyway: a definition loaded
     * from the class cache starts with null options, because __sleep() and resolveBlockedVars() keep them out
     * of the serialized definition. Both enrichment methods share the result - they are reached in either
     * order and resolve the same list, which has no object and no layout in it.
     */
    private function configureOptionsIfUnresolved(): void
    {
        if ($this->getOptions() === null) {
            $this->configureOptions();
        }
    }

    public function jsonSerialize(): mixed
    {
        if (Service::doRemoveDynamicOptions()) {
            $this->options = null;
        }

        return parent::jsonSerialize();
    }

    public function resolveBlockedVars(): array
    {
        $blockedVars = parent::resolveBlockedVars();
        $blockedVars[] = 'options';

        return $blockedVars;
    }

    public function getUnique(): bool
    {
        return $this->unique;
    }

    public function setUnique(bool $unique): void
    {
        $this->unique = $unique;
    }

    public function getFieldType(): string
    {
        return 'user';
    }
}

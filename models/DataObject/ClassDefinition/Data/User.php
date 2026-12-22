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
use Pimcore;
use Pimcore\Model;
use Pimcore\Model\DataObject;
use Pimcore\Model\DataObject\ClassDefinition\DynamicOptionsProvider\UserOptionsProvider;
use Pimcore\Model\DataObject\ClassDefinition\Service;
use Pimcore\Model\DataObject\Concrete;
use Pimcore\Model\Element\StructuredValidationException;
use Pimcore\Model\Element\ValidationMessageKey;
use Pimcore\Tool;
use Throwable;

class User extends Model\DataObject\ClassDefinition\Data\Select
{
    /**
     * @internal
     */
    public bool $unique = false;

    /**
     * @internal
     *
     * @return $this
     */
    protected function init(): static
    {
        //loads select list options
        $options = $this->getOptions();
        if (Pimcore::inAdmin() || empty($options)) {
            $this->configureOptions();
        }

        return $this;
    }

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
        $this->init();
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
        $users = $list->load();

        $options = [];
        foreach ($users as $user) {
            $value = $user->getName();
            $first = $user->getFirstname();
            $last = $user->getLastname();
            if (!empty($first) || !empty($last)) {
                $value .= ' (' . $first . ' ' . $last . ')';
            }
            $options[] = [
                'value' => $user->getId(),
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
     * not a Concrete, a container this context does not address, a value that is not a user id.
     * The caller has to fall back to the full list there: an empty list is the answer for "holds
     * nothing", and reporting it for "could not tell" leaves the editor labelling a held user with
     * its raw id.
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
     * The distinct ids this object holds in this field, across every language the field is
     * localized in, or null when they cannot be read from this context.
     *
     * @return int[]|null
     */
    private function getHeldUserIds(Concrete $object, array $context): ?array
    {
        $containerType = $context['containerType'] ?? null;
        if ($containerType !== null && $containerType !== 'objectbrick') {
            // a field collection item, a block item or a classification store key: the context
            // carries no index or key this can address the holder by
            return null;
        }

        $localized = ($context['ownerType'] ?? null) === 'localizedfield'
            || ($context['subContainerType'] ?? null) === 'localizedfield';
        if (!$localized && isset($context['subContainerType'])) {
            // nested one level deeper than the container named above (a block, for instance)
            return null;
        }

        if ($containerType === null && !$this->isDeclaredByTheClassOf($object, $localized)) {
            // a container the context does not name at all (the field collection layout is enriched
            // without one): reading the object's own field of this name would answer for a field
            // that is not this one
            return null;
        }

        try {
            $holder = $containerType === 'objectbrick'
                ? $this->getBrickHolder($object, $context)
                : $object;

            if ($holder === null) {
                // the brick is not set on this object, so it holds nothing
                return [];
            }

            $values = $this->getHeldValues($holder, $localized);
        } catch (Throwable $e) {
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

            if (!is_scalar($value) || !is_numeric($value)) {
                // not an id: casting it would name some unrelated user as the held one
                return null;
            }

            $ids[(int) $value] = (int) $value;
        }

        return array_values($ids);
    }

    /**
     * Whether this field is the object class' own field of that name, rather than a same-named one
     * defined inside a container.
     */
    private function isDeclaredByTheClassOf(Concrete $object, bool $localized): bool
    {
        try {
            $class = $object->getClass();
        } catch (Throwable $e) {
            return false;
        }

        // suppressed: enriching the class' own cached definition here would resolve this provider
        // again - one user listing per lookup - and leave the resolved list on it
        $context = ['suppressEnrichment' => true];

        if (!$localized) {
            return $class->getFieldDefinition($this->getName(), $context) instanceof self;
        }

        $localizedfields = $class->getFieldDefinition('localizedfields', $context);

        return $localizedfields instanceof Localizedfields
            && $localizedfields->getFieldDefinition($this->getName(), $context) instanceof self;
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

    /**
     * The grid reads its labels and its filter list from the column definition, which still carries
     * every user. Resolving the options provider here - which Select does now that this field has
     * one - would both embed a full user list in every grid value and change the shape the value is
     * returned in, so the stored id is returned unchanged, as before.
     *
     * @param DataObject\Concrete|null $object
     */
    public function getDataForGrid(mixed $data, ?Concrete $object = null, array $params = []): array|string|int|null
    {
        return $data;
    }

    public function getOptionsProviderClass(): string
    {
        return '@' . UserOptionsProvider::class;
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
        $obj = parent::__set_state($data);

        if (Pimcore::inAdmin()) {
            $obj->configureOptions();
        }

        return $obj;
    }

    public function __sleep(): array
    {
        $vars = get_object_vars($this);
        unset($vars['options']);

        return array_keys($vars);
    }

    public function __wakeup(): void
    {
        //loads select list options
        $this->init();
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

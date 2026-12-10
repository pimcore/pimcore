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
use Pimcore\Logger;
use Pimcore\Model;
use Pimcore\Model\DataObject;
use Pimcore\Model\DataObject\ClassDefinition\Data;
use Pimcore\Model\DataObject\ClassDefinition\Data\Relations\AbstractRelations;
use Pimcore\Model\DataObject\ClassDefinition\Helper\UnloadedRelation;
use Pimcore\Model\DataObject\ClassDefinition\Layout;
use Pimcore\Model\DataObject\Concrete;
use Pimcore\Model\DataObject\Fieldcollection\Data\AbstractData;
use Pimcore\Model\DataObject\Localizedfield;
use Pimcore\Model\Element\StructuredValidationException;
use Pimcore\Model\Element\ValidationPathSegment;
use Pimcore\Normalizer\NormalizerInterface;
use Pimcore\Tool;
use stdClass;

class Localizedfields extends Data implements CustomResourcePersistingInterface, TypeDeclarationSupportInterface, NormalizerInterface, DataContainerAwareInterface, IdRewriterInterface, PreGetDataInterface, VarExporterInterface, FieldDefinitionEnrichmentModelInterface
{
    use Layout\Traits\LabelTrait;
    use DataObject\Traits\ClassSavedTrait;
    use DataObject\Traits\DataWidthTrait;
    use DataObject\Traits\DataHeightTrait;
    use DataObject\Traits\FieldDefinitionEnrichmentDataTrait;

    /**
     * @internal
     */
    public protected(set) array $children = [];

    /**
     * @internal
     */
    public ?string $name = null;

    /**
     * @internal
     */
    public protected(set) string|null $region = null;

    /**
     * @internal
     */
    public protected(set) string|null $layout = null;

    /**
     * @internal
     */
    public ?string $title = null;

    /**
     * @internal
     */
    public protected(set) int|null $maxTabs = null;

    /**
     * @internal
     */
    public protected(set) bool $border = false;

    /**
     * @internal
     */
    public protected(set) bool $provideSplitView = false;

    /**
     * @internal
     */
    public protected(set) ?string $tabPosition = 'top';

    /**
     * @internal
     */
    public protected(set) ?int $hideLabelsWhenTabsReached = null;

    /**
     * contains further localized field definitions if there are more than one localized fields in on class
     *
     * @internal
     */
    protected array $referencedFields = [];

    /**
     * @internal
     */
    public protected(set) ?array $permissionView = null;

    /**
     * @internal
     */
    public protected(set) ?array $permissionEdit = null;

    public function getDataForEditmode(mixed $localizedField, ?DataObject\Concrete $object = null, array $params = []): array
    {
        $fieldData = [];
        $metaData = [];

        if (!$localizedField instanceof Localizedfield) {
            return [];
        }

        $result = $this->doGetDataForEditMode($localizedField, $object, $fieldData, $metaData, 1, $params);

        // replace the real data with the data for the editmode
        foreach ($result['data'] as $language => &$data) {
            foreach ($data as $key => &$value) {
                $fieldDefinition = $this->getFieldDefinition($key);
                if ($fieldDefinition instanceof CalculatedValue) {
                    $childData = new DataObject\Data\CalculatedValue($fieldDefinition->getName());
                    $ownerType = $params['context']['containerType'] ?? 'localizedfield';
                    $ownerName = $params['fieldname'] ?? $this->getName();
                    $index = $params['context']['containerKey'] ?? null;
                    $childData->setContextualData($ownerType, $ownerName, $index, $language, null, null, $fieldDefinition);
                    $value = $fieldDefinition->getDataForEditmode($childData, $object, $params);
                } else {
                    $value = $fieldDefinition->getDataForEditmode($value, $object, array_merge($params, $localizedField->getDao()->getFieldDefinitionParams($fieldDefinition->getName(), $language)));
                }
            }
        }

        return $result;
    }

    private function doGetDataForEditMode(Localizedfield $data, DataObject\Concrete $object, array &$fieldData, array &$metaData, int $level = 1, array $params = []): array
    {
        $class = $object->getClass();
        $inheritanceAllowed = $class->getAllowInherit();
        $inherited = false;

        $loadLazy = !($params['objectFromVersion'] ?? false);
        $dataItems = $data->getInternalData($loadLazy);
        foreach ($dataItems as $language => $values) {
            foreach ($this->getFieldDefinitions() as $fd) {
                if (
                    $fd instanceof LazyLoadingSupportInterface &&
                    $fd->getLazyLoading() &&
                    $loadLazy
                ) {
                    $lazyKey = $data->buildLazyKey($fd->getName(), $language);
                    if (!$data->isLazyKeyLoaded($lazyKey) && $fd instanceof CustomResourcePersistingInterface) {
                        $params['language'] = $language;
                        $params['object'] = $object;
                        if (!isset($params['context'])) {
                            $params['context'] = [];
                        }
                        $params['context']['object'] = $object;

                        $value = $fd->load($data, $params);
                        if ($value === 0 || !empty($value)) {
                            $data->setLocalizedValue($fd->getName(), $value, $language, false);
                            $values[$fd->getName()] = $value;
                        }

                        $data->markLazyKeyAsLoaded($lazyKey);
                    }
                }

                $key = $fd->getName();
                $fdata = isset($values[$fd->getName()]) ? $values[$fd->getName()] : null;

                if (!isset($fieldData[$language][$key]) || $fd->isEmpty($fieldData[$language][$key])) {
                    // never override existing data
                    $fieldData[$language][$key] = $fdata;
                    if (!$fd->isEmpty($fdata)) {
                        $inherited = $level > 1;
                        if (isset($params['context']['containerType']) && $params['context']['containerType'] === 'block') {
                            $inherited = false;
                        }

                        $metaData[$language][$key] = ['inherited' => $inherited, 'objectid' => $object->getId()];
                    }
                }
            }
        }

        if (isset($params['context']['containerType']) && $params['context']['containerType'] === 'block') {
            $inheritanceAllowed = false;
        }

        if ($inheritanceAllowed) {
            // check if there is a parent with the same type
            $parent = DataObject\Service::hasInheritableParentObject($object);
            if ($parent) {
                // same type, iterate over all language and all fields and check if there is something missing
                $validLanguages = Tool::getValidLanguages();
                $foundEmptyValue = false;

                foreach ($validLanguages as $language) {
                    $fieldDefinitions = $this->getFieldDefinitions();
                    foreach ($fieldDefinitions as $fd) {
                        $key = $fd->getName();

                        if ($fd->isEmpty($fieldData[$language][$key] ?? null)) {
                            $foundEmptyValue = true;
                            $inherited = true;
                            $metaData[$language][$key] = ['inherited' => true, 'objectid' => $parent->getId()];
                        }
                    }
                }

                if ($foundEmptyValue) {
                    $parentData = null;
                    // still some values are passing, ask the parent
                    if (isset($params['context']['containerType']) && $params['context']['containerType'] === 'objectbrick') {
                        $brickContainerGetter = 'get' . ucfirst($params['fieldname']);
                        $brickContainer = $parent->$brickContainerGetter();
                        $brickGetter = 'get' . ucfirst($params['context']['containerKey']);
                        $brickData = $brickContainer->$brickGetter();
                        if ($brickData) {
                            $parentData = $brickData->getLocalizedFields();
                        }
                    } else {
                        if (method_exists($parent, 'getLocalizedFields')) {
                            $parentData = $parent->getLocalizedFields();
                        }
                    }
                    if ($parentData) {
                        $parentResult = $this->doGetDataForEditMode(
                            $parentData,
                            $parent,
                            $fieldData,
                            $metaData,
                            $level + 1,
                            $params
                        );
                    }
                }
            }
        }

        $result = [
            'data' => $fieldData,
            'metaData' => $metaData,
            'inherited' => $inherited,
        ];

        return $result;
    }

    public function getDataFromEditmode(mixed $data, ?DataObject\Concrete $object = null, array $params = []): Localizedfield
    {
        $localizedFields = $this->getDataFromObjectParam($object, $params);

        if (!$localizedFields instanceof Localizedfield) {
            $localizedFields = new Localizedfield();
            $context = isset($params['context']) ? $params['context'] : null;
            $localizedFields->setContext($context);
        }

        if ($object) {
            $localizedFields->setObject($object);
        }

        if (is_array($data)) {
            foreach ($data as $language => $fields) {
                foreach ($fields as $name => $fdata) {
                    $fd = $this->getFieldDefinition($name);
                    $params['language'] = $language;
                    $localizedFields->setLocalizedValue(
                        $name,
                        $fd->getDataFromEditmode($fdata, $object, $params),
                        $language
                    );
                }
            }
        }

        return $localizedFields;
    }

    public function getDataForGrid(?Localizedfield $data, ?Concrete $object = null, array $params = []): stdClass
    {
        $result = new stdClass();
        foreach ($this->getFieldDefinitions() as $fd) {
            $key = $fd->getName();
            $context = $params['context'] ?? null;
            if (isset($context['containerType']) && $context['containerType'] === 'objectbrick') {
                $result->$key = 'NOT SUPPORTED';
            } else {
                $result->$key = $object->{'get' . ucfirst($fd->getName())}();
            }
            if (method_exists($fd, 'getDataForGrid')) {
                $result->$key = $fd->getDataForGrid($result->$key, $object, $params);
            }
        }

        return $result;
    }

    public function getVersionPreview(mixed $data, ?DataObject\Concrete $object = null, array $params = []): string
    {
        // this is handled directly in the template
        // https://github.com/pimcore/admin-ui-classic-bundle/blob/1.x/templates/admin/data_object/data_object/preview_version.html.twig
        return 'LOCALIZED FIELDS';
    }

    public function getForCsvExport(Localizedfield|DataObject\Fieldcollection\Data\AbstractData|DataObject\Objectbrick\Data\AbstractData|DataObject\Concrete $object, array $params = []): string
    {
        return 'NOT SUPPORTED';
    }

    public function getDataForSearchIndex(Localizedfield|DataObject\Fieldcollection\Data\AbstractData|DataObject\Objectbrick\Data\AbstractData|DataObject\Concrete $object, array $params = []): string
    {
        $dataString = '';
        $lfData = $this->getDataFromObjectParam($object);

        if ($lfData instanceof Localizedfield) {
            foreach ($lfData->getInternalData(true) as $values) {
                foreach ($values as $fieldname => $lData) {
                    $fd = $this->getFieldDefinition($fieldname);
                    if ($fd) {
                        $forSearchIndex = $fd->getDataForSearchIndex($lfData, [
                            'injectedData' => $lData,
                        ]);
                        if ($forSearchIndex) {
                            $dataString .= $forSearchIndex . ' ';
                        }
                    }
                }
            }
        }

        return $dataString;
    }

    public function getChildren(): array
    {
        return $this->children;
    }

    /**
     * @return $this
     */
    public function setChildren(array $children): static
    {
        $this->children = $children;
        $this->setFieldDefinitions(null);

        return $this;
    }

    public function hasChildren(): bool
    {
        return count($this->children) > 0;
    }

    /**
     * typehint "mixed" is required for asset-metadata-definitions bundle
     * since it doesn't extend Core Data Types
     *
     * @param Data|Layout $child
     */
    public function addChild(mixed $child): void
    {
        $this->children[] = $child;
        $this->setFieldDefinitions(null);
    }

    /**
     * @param Data[] $referencedFields
     */
    public function setReferencedFields(array $referencedFields): void
    {
        $this->referencedFields = $referencedFields;
        $this->setFieldDefinitions(null);
    }

    /**
     * @return Data[]
     */
    public function getReferencedFields(): array
    {
        return $this->referencedFields;
    }

    public function addReferencedField(Data $field): void
    {
        $this->referencedFields[] = $field;
        $this->setFieldDefinitions(null);
    }

    public function save(Localizedfield|AbstractData|DataObject\Objectbrick\Data\AbstractData|Concrete $object, array $params = []): void
    {
        $localizedFields = $this->getDataFromObjectParam($object, $params);
        if ($localizedFields instanceof Localizedfield) {
            if ((!isset($params['newParent']) || !$params['newParent']) && isset($params['isUpdate']) && $params['isUpdate'] && !$localizedFields->hasDirtyLanguages()) {
                return;
            }

            if ($object instanceof DataObject\Fieldcollection\Data\AbstractData || $object instanceof DataObject\Objectbrick\Data\AbstractData) {
                $object = $object->getObject();
            }

            $localizedFields->setObjectOmitDirty($object);

            $context = isset($params['context']) ? $params['context'] : null;
            $localizedFields->setContext($context);
            $localizedFields->loadLazyData();
            $localizedFields->save($params);
        }
    }

    public function load(Localizedfield|AbstractData|DataObject\Objectbrick\Data\AbstractData|Concrete $object, array $params = []): Localizedfield
    {
        if ($object instanceof DataObject\Fieldcollection\Data\AbstractData || $object instanceof DataObject\Objectbrick\Data\AbstractData) {
            $object = $object->getObject();
        }

        $localizedFields = new Localizedfield();
        $localizedFields->setObject($object);
        $context = isset($params['context']) ? $params['context'] : null;
        $localizedFields->setContext($context);
        $localizedFields->load($object, $params);

        $localizedFields->resetDirtyMap();
        $localizedFields->resetLanguageDirtyMap();

        return $localizedFields;
    }

    public function delete(Localizedfield|AbstractData|DataObject\Objectbrick\Data\AbstractData|Concrete $object, array $params = []): void
    {
        $localizedFields = $this->getDataFromObjectParam($object, $params);

        if ($localizedFields instanceof Localizedfield) {
            $localizedFields->setObject($object);
            $context = $params['context'] ?? [];
            $localizedFields->setContext($context);
            $localizedFields->delete(true, false);
        }
    }

    /**
     * This method is called in DataObject\ClassDefinition::save() and is used to create the database table for the localized data
     *
     */
    public function classSaved(DataObject\ClassDefinition $class, array $params = []): void
    {
        // create a dummy instance just for updating the tables
        $localizedFields = new Localizedfield();
        $localizedFields->setClass($class);
        $context = $params['context'] ?? [];
        $localizedFields->setContext($context);
        $localizedFields->createUpdateTable($params);

        foreach ($this->getFieldDefinitions() as $fd) {
            if ($fd instanceof ClassSavedInterface) {
                $fd->classSaved($class, $params);
            }
        }
    }

    public function preGetData(mixed $container, array $params = []): mixed
    {
        if (
            !$container instanceof DataObject\Concrete &&
            !$container instanceof DataObject\Fieldcollection\Data\AbstractData &&
            !$container instanceof DataObject\Objectbrick\Data\AbstractData
        ) {
            throw new Exception('Localized Fields are only valid in Objects, Fieldcollections and Objectbricks');
        }

        $lf = $container->getObjectVar('localizedfields');
        if (!$lf instanceof Localizedfield) {
            $lf = new Localizedfield();

            $object = $container;
            if ($container instanceof DataObject\Objectbrick\Data\AbstractData) {
                $object = $container->getObject();

                $context = [
                    'containerType' => 'objectbrick',
                    'containerKey' => $container->getType(),
                    'fieldname' => $container->getFieldname(),
                ];
                $lf->setContext($context);
            } elseif ($container instanceof DataObject\Fieldcollection\Data\AbstractData) {
                $object = $container->getObject();

                $context = [
                    'containerType' => 'fieldcollection',
                    'containerKey' => $container->getType(),
                    'fieldname' => $container->getFieldname(),
                ];
                $lf->setContext($context);
            } elseif ($container instanceof DataObject\Concrete) {
                $context = ['object' => $container];
                $lf->setContext($context);
            }
            $lf->setObject($object);

            $container->setObjectVar('localizedfields', $lf);
        }

        return $container->getObjectVar('localizedfields');
    }

    public function getGetterCode(DataObject\Objectbrick\Definition|DataObject\ClassDefinition|DataObject\Fieldcollection\Definition $class): string
    {
        $code = '';
        if (!$class instanceof DataObject\Fieldcollection\Definition) {
            $code .= parent::getGetterCode($class);
        }

        foreach ($this->getFieldDefinitions() as $fd) {
            $code .= $fd->getGetterCodeLocalizedfields($class);
        }

        return $code;
    }

    public function getSetterCode(DataObject\Objectbrick\Definition|DataObject\ClassDefinition|DataObject\Fieldcollection\Definition $class): string
    {
        $code = '';
        if (!$class instanceof DataObject\Fieldcollection\Definition) {
            $code .= parent::getSetterCode($class);
        }

        foreach ($this->getFieldDefinitions() as $fd) {
            $code .= $fd->getSetterCodeLocalizedfields($class);
        }

        return $code;
    }

    /**
     * @internal
     */
    public function doEnrichFieldDefinition(Data $fieldDefinition, array $context = []): Data
    {
        if ($fieldDefinition instanceof FieldDefinitionEnrichmentInterface) {
            $context['class'] = $this;
            $fieldDefinition = $fieldDefinition->enrichFieldDefinition($context);
        }

        return $fieldDefinition;
    }

    public function getCacheTags(mixed $data, array $tags = []): array
    {
        if (!$data instanceof Localizedfield) {
            return $tags;
        }

        foreach ($data->getInternalData(true) as $language => $values) {
            foreach ($this->getFieldDefinitions() as $fd) {
                if (isset($values[$fd->getName()])) {
                    $tags = $fd->getCacheTags($values[$fd->getName()], $tags);
                }
            }
        }

        return $tags;
    }

    public function resolveDependencies(mixed $data): array
    {
        $dependencies = [];

        if (!$data instanceof Localizedfield) {
            return [];
        }

        $unloadedRelationDependencies = $this->resolveDependenciesOfUnloadedRelations($data);

        foreach ($data->getInternalData($unloadedRelationDependencies === null) as $language => $values) {
            foreach ($this->getFieldDefinitions() as $fd) {
                if (isset($values[$fd->getName()])) {
                    $dependencies = array_merge($dependencies, $fd->resolveDependencies($values[$fd->getName()]));
                }
            }
        }

        return array_merge($dependencies, $unloadedRelationDependencies ?? []);
    }

    /**
     * The dependencies of the lazy loaded relations that were not loaded, read from their stored relation rows like
     * Concrete::resolveDependencies() does. A relation the rows cannot tell about is loaded, so that its value is
     * part of the internal data. Returns null if the lazy loaded fields have to be loaded as usual.
     *
     * @return array<string, array{id: int, type: string}>|null
     */
    private function resolveDependenciesOfUnloadedRelations(Localizedfield $data): ?array
    {
        $unloadedRelations = $this->getUnloadedRelations($data, Tool::getValidLanguages());
        if ($unloadedRelations === null) {
            return null;
        }

        $dependencies = [];
        foreach ($unloadedRelations as $language => $fieldDefinitions) {
            foreach ($fieldDefinitions as $fd) {
                // the internal data is the stored value, without inheritance and with unpublished elements
                $relationDependencies = UnloadedRelation::resolveDependencies(
                    $fd,
                    $data,
                    $this->getRelationLoadParams($data, $fd, $language),
                    false,
                    true
                );

                if ($relationDependencies === null) {
                    $this->loadUnloadedRelation($data, $fd, $language);
                } else {
                    $dependencies[] = $relationDependencies;
                }
            }
        }

        return array_merge(...$dependencies);
    }

    /**
     * @return $this
     */
    public function setLayout(mixed $layout): static
    {
        $this->layout = $layout;

        return $this;
    }

    public function getLayout(): string
    {
        return $this->layout;
    }

    public function getBorder(): bool
    {
        return $this->border;
    }

    public function setBorder(bool $border): void
    {
        $this->border = $border;
    }

    /**
     *
     * @return $this
     *
     * @throws Exception
     */
    public function setName(string $name): static
    {
        if ($name !== 'localizedfields') {
            throw new Exception('Localizedfields can only be named `localizedfields`, no other names are allowed');
        }

        $this->name = $name;

        return $this;
    }

    /**
     * @return $this
     */
    public function setRegion(?string $region): static
    {
        $this->region = $region;

        return $this;
    }

    public function getRegion(): string
    {
        return $this->region;
    }

    public function checkValidity(mixed $data, bool $omitMandatoryCheck = false, array $params = []): void
    {
        $languages = Tool::getRequiredLanguages();

        $validationExceptions = [];
        $violations = [];
        if (!$omitMandatoryCheck) {
            // the values are read for the mandatory checks only, without them there is nothing to load
            $validUnloadedRelations = $this->getValidUnloadedRelations($data, $languages);
            $dataForValidityCheck = $this->getDataForValidity($data, $languages, $validUnloadedRelations !== null);

            foreach ($languages as $language) {
                foreach ($this->getFieldDefinitions() as $fd) {
                    if (isset($validUnloadedRelations[$language][$fd->getName()])) {
                        // a lazy loaded relation that was not read in this request cannot have been changed by it (a
                        // setter marks it as loaded) and is not written either, see Concrete::updateObject()
                        continue;
                    }

                    try {
                        try {
                            if (!isset($dataForValidityCheck[$language][$fd->getName()])) {
                                $dataForValidityCheck[$language][$fd->getName()] = null;
                            }
                            $fd->checkValidity($dataForValidityCheck[$language][$fd->getName()], false, $params);
                        } catch (Exception $e) {
                            if ($data->getObject()->getClass()->getAllowInherit() && $fd->supportsInheritance() && $fd->isEmpty($dataForValidityCheck[$language][$fd->getName()])) {
                                //try again with parent data when inheritance is activated
                                try {
                                    DataObject\Service::useInheritedValues(
                                        true,
                                        fn () => $fd->checkValidity(
                                            $this->getValueForInheritanceCheck($data, $fd, $language),
                                            $omitMandatoryCheck,
                                            $params
                                        )
                                    );
                                } catch (Exception $e) {
                                    if (!$e instanceof Model\Element\ValidationException) {
                                        throw $e;
                                    }

                                    throw StructuredValidationException::copyWithMessage(
                                        $e,
                                        $e->getMessage() . ' fieldname=' . $fd->getName()
                                    );
                                }
                            } else {
                                if ($e instanceof Model\Element\ValidationException) {
                                    throw $e;
                                }
                                $exceptionClass = get_class($e);

                                throw new $exceptionClass($e->getMessage() . ' fieldname=' . $fd->getName(), $e->getCode(), $e);
                            }
                        }
                    } catch (Model\Element\ValidationException $ve) {
                        $ve->addContext($this->getName() . '-' . $language);
                        $validationExceptions[] = $ve;
                        $violations[] = StructuredValidationException::from($ve)
                            ->setField($fd->getName(), $fd->getTitle())
                            ->addPathSegment(new ValidationPathSegment(field: $this->getName(), language: $language));
                    }
                }
            }
        }

        if (count($validationExceptions) > 0) {
            $errors = [];
            // the original exceptions, so a custom getAggregatedMessage() keeps its text
            /** @var Model\Element\ValidationException $e */
            foreach ($validationExceptions as $e) {
                $errors[] = $e->getAggregatedMessage();
            }
            $message = implode(' / ', $errors);

            throw (new StructuredValidationException($message))->addViolations(...$violations);
        }
    }

    private function getValueForInheritanceCheck(Localizedfield $data, Data $fd, string $language): mixed
    {
        $value = null;
        $context = $data->getContext();
        $containerType = $context['containerType'] ?? null;
        if ($containerType === 'objectbrick') {
            $brickContainer = $data->getObject()->{'get' . ucfirst($context['fieldname'])}();
            $brick = $brickContainer->{'get' . ucfirst($context['containerKey'])}();
            if ($brick) {
                $value = $brick->{'get' . ucfirst($fd->getName())}($language);
            }
        } elseif ($containerType === null || $containerType === 'object') {
            $getter = 'get' . ucfirst($fd->getName());
            $value = $data->getObject()->$getter($language);
        }

        return $value;
    }

    /**
     * Judges the lazy loaded relations that were not loaded in the given languages by their stored relation rows,
     * the way checkValidity() checks the stored value: without inheritance and with unpublished elements. A
     * relation the rows cannot tell about is loaded, so that its stored value can be checked as usual.
     *
     * Returns the names of the relations that pass the checks that do not need the related elements, by language,
     * or null if the lazy loaded fields have to be loaded as usual.
     *
     * @param string[] $languages
     *
     * @return array<string, array<string, true>>|null
     */
    private function getValidUnloadedRelations(Localizedfield $data, array $languages): ?array
    {
        if ($data->getObject()?->getType() === DataObject::OBJECT_TYPE_VARIANT) {
            // the values of a variant are checked with inheritance and fallback languages, see getDataForValidity()
            return null;
        }

        if (($data->getContext()['containerType'] ?? null) === 'fieldcollection') {
            // saving a field collection deletes the relation rows of its localized fields and writes them again
            // from the loaded values, see Fieldcollection\Dao::delete(), so they have to be loaded before
            return null;
        }

        $unloadedRelations = $this->getUnloadedRelations($data, $languages);
        if ($unloadedRelations === null) {
            return null;
        }

        $validRelations = [];
        foreach ($unloadedRelations as $language => $fieldDefinitions) {
            foreach ($fieldDefinitions as $name => $fd) {
                $params = $this->getRelationLoadParams($data, $fd, $language);
                if (UnloadedRelation::isValid($fd, $data, $params, $fd->getMandatory(), false, true)) {
                    $validRelations[$language][$name] = true;
                } else {
                    $this->loadUnloadedRelation($data, $fd, $language);
                }
            }
        }

        return $validRelations;
    }

    /**
     * The lazy loaded relations that were not loaded in the given languages, by language and name, the way
     * Localizedfield::getInternalData() would load them. Returns null if they cannot be told apart from other
     * lazy loaded fields, then those have to be loaded as usual.
     *
     * @param string[] $languages
     *
     * @return array<string, array<string, AbstractRelations>>|null
     */
    private function getUnloadedRelations(Localizedfield $data, array $languages): ?array
    {
        if (!$data->getObject() instanceof Concrete || ($data->getContext()['containerType'] ?? null) === 'block') {
            // without the object there are no relation rows, in a block the localized fields do not lazy load
            return null;
        }

        // a language that is not valid is not loaded either
        $languages = array_intersect($languages, Tool::getValidLanguages());

        $unloadedRelations = [];
        foreach ($this->getFieldDefinitions() as $fd) {
            if (!$fd instanceof LazyLoadingSupportInterface || !$fd->getLazyLoading()) {
                continue;
            }

            foreach ($languages as $language) {
                if ($data->isLazyKeyLoaded($data->buildLazyKey($fd->getName(), $language))) {
                    continue;
                }

                if (!$fd instanceof AbstractRelations) {
                    // another lazy loaded field type, e.g. a block, is loaded as usual
                    return null;
                }

                $unloadedRelations[$language][$fd->getName()] = $fd;
            }
        }

        return $unloadedRelations;
    }

    /**
     * Loads a lazy loaded relation into the localized fields like Localizedfield::loadLazyField() does.
     */
    private function loadUnloadedRelation(Localizedfield $data, AbstractRelations $fd, string $language): void
    {
        $isDirtyDetectionDisabled = DataObject::isDirtyDetectionDisabled();
        DataObject::disableDirtyDetection();

        try {
            $value = $fd->load($data, $this->getRelationLoadParams($data, $fd, $language));
            if ($value !== null && $value !== []) {
                $data->setLocalizedValue($fd->getName(), $value, $language, false);
            }
        } finally {
            DataObject::setDisableDirtyDetection($isDirtyDetectionDisabled);
        }

        $data->markLazyKeyAsLoaded($data->buildLazyKey($fd->getName(), $language));
    }

    /**
     * The params Localizedfield::loadLazyField() loads a relation with.
     */
    private function getRelationLoadParams(Localizedfield $data, AbstractRelations $fd, string $language): array
    {
        return [
            'language' => $language,
            'object' => $data->getObject(),
            'context' => $data->getContext(),
            'owner' => $data,
            'fieldname' => $fd->getName(),
        ];
    }

    /**
     * @param bool $unloadedRelationsJudged whether getValidUnloadedRelations() judged or loaded every lazy loaded
     *   field that was not loaded, then the stored values are complete without loading them
     */
    private function getDataForValidity(
        Localizedfield $localizedObject,
        array $languages,
        bool $unloadedRelationsJudged
    ): array {
        if (!$localizedObject->getObject()
            || $localizedObject->getObject()->getType() != DataObject::OBJECT_TYPE_VARIANT) {
            return $localizedObject->getInternalData(!$unloadedRelationsJudged);
        }

        //prepare data for variants
        $data = [];
        foreach ($languages as $language) {
            $data[$language] = [];
            foreach ($this->getFieldDefinitions() as $fd) {
                if ($fd instanceof CalculatedValue) {
                    // getLocalizedValue() runs the calculator for a calculated value, and the only
                    // consumer of this array is checkValidity(), where CalculatedValue::checkValidity()
                    // is a no-op. The non-variant branch above already yields null for these fields,
                    // because Localizedfield::getInternalData() nulls them out.
                    $data[$language][$fd->getName()] = null;

                    continue;
                }

                $data[$language][$fd->getName()] = $localizedObject->getLocalizedValue($fd->getName(), $language);
            }
        }

        return $data;
    }

    public function getDiffDataForEditmode(mixed $data, ?DataObject\Concrete $object = null, array $params = []): ?array
    {
        $return = [];

        $myname = $this->getName();

        if (!$data instanceof Localizedfield) {
            return [];
        }

        foreach ($data->getInternalData(true) as $language => $values) {
            foreach ($this->getFieldDefinitions() as $fd) {
                $fieldname = $fd->getName();

                // a field that was never set for this language simply has no key here (internal
                // data is not pre-filled per field definition) - treat it as unset rather than
                // raising an undefined-key warning/error
                $subdata = $fd->getDiffDataForEditmode($values[$fieldname] ?? null, $object, $params);

                foreach ($subdata as $item) {
                    $diffdata['field'] = $this->getName();
                    $diffdata['key'] = $this->getName().'~'.$fieldname.'~'.$item['key'].'~'.$language;

                    $diffdata['type'] = $item['type'];
                    $diffdata['value'] = $item['value'];

                    // this is not needed anymoe
                    unset($item['type']);
                    unset($item['value']);

                    $diffdata['title'] = $this->getName().' / '.$item['title'];
                    $diffdata['lang'] = $language;
                    $diffdata['data'] = $item;
                    $diffdata['extData'] = [
                        'fieldname' => $fieldname,
                    ];

                    $diffdata['disabled'] = $item['disabled'];
                    $return[] = $diffdata;
                }
            }
        }

        return $return;
    }

    public function getDiffDataFromEditmode(array $data, ?DataObject\Concrete $object = null, array $params = []): Localizedfield
    {
        $localFields = $this->getDataFromObjectParam($object, $params);
        $localData = [];

        // get existing data
        if ($localFields instanceof Localizedfield) {
            $localData = $localFields->getInternalData(true);
        }

        $mapping = [];
        foreach ($data as $item) {
            $extData = $item['extData'];
            $fieldname = $extData['fieldname'];
            $language = $item['lang'];
            $values = $mapping[$fieldname] ?? [];

            $itemdata = $item['data'];

            // a strict null check, not truthiness: a legitimate falsey value (e.g. the string "0",
            // or false) must still be assigned below, not treated the same as "nothing submitted"
            if ($itemdata !== null) {
                $values[] = $itemdata;
            }

            $mapping[$language][$fieldname] = $values;
        }

        foreach ($mapping as $language => $fields) {
            foreach ($fields as $key => $value) {
                $fd = $this->getFieldDefinition($key);
                if ($fd && $fd->isDiffChangeAllowed($object)) {
                    if ($value == null) {
                        unset($localData[$language][$key]);
                    } else {
                        $localData[$language][$key] = $fd->getDiffDataFromEditmode($value);
                    }
                }
            }
        }

        $localizedFields = new Localizedfield($localData);
        $localizedFields->setObject($object);

        // $localData is already fully resolved above (including any lazy-loaded field, e.g. a
        // relation) - without this, the next read of such a field (e.g. via its generated getter)
        // would trigger a real lazy load from storage and silently overwrite the resolved value
        $localizedFields->setLoadedAllLazyData();

        return $localizedFields;
    }

    public function isDiffChangeAllowed(Concrete $object, array $params = []): bool
    {
        return true;
    }

    public function getBlockedVarsForExport(): array
    {
        return [
            'fieldDefinitionsCache',
            'referencedFields',
            'blockedVarsForExport',
            'permissionView',
            'permissionEdit',
        ];
    }

    public function __sleep(): array
    {
        $vars = get_object_vars($this);
        $blockedVars = $this->getBlockedVarsForExport();

        foreach ($blockedVars as $blockedVar) {
            unset($vars[$blockedVar]);
        }

        return array_keys($vars);
    }

    public function rewriteIds(mixed $container, array $idMapping, array $params = []): mixed
    {
        $data = $this->getDataFromObjectParam($container, $params);

        $validLanguages = Tool::getValidLanguages();

        foreach ($validLanguages as $language) {
            foreach ($this->getFieldDefinitions() as $fd) {
                if ($fd instanceof IdRewriterInterface) {
                    $d = $fd->rewriteIds($data, $idMapping, ['language' => $language]);
                    $data->setLocalizedValue($fd->getName(), $d, $language);
                }
            }
        }

        return $data;
    }

    public function getHideLabelsWhenTabsReached(): int
    {
        return $this->hideLabelsWhenTabsReached;
    }

    /**
     * @return $this
     */
    public function setHideLabelsWhenTabsReached(int $hideLabelsWhenTabsReached): static
    {
        $this->hideLabelsWhenTabsReached = $hideLabelsWhenTabsReached;

        return $this;
    }

    public function setMaxTabs(int $maxTabs): void
    {
        $this->maxTabs = $maxTabs;
    }

    public function getMaxTabs(): int
    {
        return $this->maxTabs;
    }

    public function getPermissionView(): ?array
    {
        return $this->permissionView;
    }

    public function setPermissionView(?array $permissionView): void
    {
        $this->permissionView = $permissionView;
    }

    public function getPermissionEdit(): ?array
    {
        return $this->permissionEdit;
    }

    public function setPermissionEdit(?array $permissionEdit): void
    {
        $this->permissionEdit = $permissionEdit;
    }

    public function getProvideSplitView(): bool
    {
        return $this->provideSplitView;
    }

    public function setProvideSplitView(bool $provideSplitView): void
    {
        $this->provideSplitView = $provideSplitView;
    }

    public function supportsDirtyDetection(): bool
    {
        return true;
    }

    public function isFilterable(): bool
    {
        return true;
    }

    public function getTabPosition(): string
    {
        return $this->tabPosition ?? 'top';
    }

    public function setTabPosition(?string $tabPosition): void
    {
        $this->tabPosition = $tabPosition;
    }

    public function getParameterTypeDeclaration(): ?string
    {
        return '?\\' . Localizedfield::class;
    }

    public function getReturnTypeDeclaration(): ?string
    {
        return '?\\' . Localizedfield::class;
    }

    public function getPhpdocInputType(): ?string
    {
        return '\\'. Localizedfield::class . '|null';
    }

    public function getPhpdocReturnType(): ?string
    {
        return '\\' . Localizedfield::class . '|null';
    }

    public function normalize(mixed $value, array $params = []): ?array
    {
        if ($value instanceof Localizedfield) {
            $items = $value->getInternalData();
            $result = [];
            foreach ($items as $language => $languageData) {
                $languageResult = [];
                foreach ($languageData as $elementName => $elementData) {
                    $fd = $this->getFieldDefinition($elementName);
                    if (!$fd) {
                        // class definition seems to have changed
                        Logger::warn('class definition seems to have changed, element name: '.$elementName);

                        continue;
                    }

                    if ($fd instanceof NormalizerInterface) {
                        $dataForResource = $fd->normalize($elementData, $params);
                        $languageResult[$elementName] = $dataForResource;
                    }
                }

                $result[$language] = $languageResult;
            }

            return $result;
        }

        return null;
    }

    public function denormalize(mixed $value, array $params = []): ?Localizedfield
    {
        if (is_array($value)) {
            $lf = new Localizedfield();
            $lf->setObject($params['object']);

            $items = [];

            foreach ($value as $language => $languageData) {
                $languageResult = [];
                foreach ($languageData as $elementName => $elementData) {
                    $fd = $this->getFieldDefinition($elementName);
                    if (!$fd) {
                        // class definition seems to have changed
                        Logger::warn('class definition seems to have changed, element name: '.$elementName);

                        continue;
                    }

                    if ($fd instanceof NormalizerInterface) {
                        $dataFromResource = $fd->denormalize($elementData, $params);
                        $languageResult[$elementName] = $dataFromResource;
                    }
                }

                $items[$language] = $languageResult;
            }

            $lf->setItems($items);

            return $lf;
        }

        return null;
    }

    public static function __set_state(array $data): static
    {
        $obj = new static();
        $obj->setValues($data);

        return $obj;
    }

    public function getFieldType(): string
    {
        return 'localizedfields';
    }
}

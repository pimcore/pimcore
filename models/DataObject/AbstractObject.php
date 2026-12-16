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

namespace Pimcore\Model\DataObject;

use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Exception;
use InvalidArgumentException;
use Pimcore;
use Pimcore\Cache;
use Pimcore\Cache\RuntimeCache;
use Pimcore\Db;
use Pimcore\Event\DataObjectEvents;
use Pimcore\Event\Model\DataObjectEvent;
use Pimcore\Logger;
use Pimcore\Model;
use Pimcore\Model\DataObject;
use Pimcore\Model\Element;
use Pimcore\Model\Element\DuplicateFullPathException;
use Pimcore\Model\Element\ElementInterface;
use Pimcore\Model\Element\StructuredValidationException;
use Pimcore\Model\Element\ValidationMessageKey;
use Pimcore\Model\Exception\StaleDataException;
use Throwable;

/**
 * @method AbstractObject\Dao getDao()
 * @method array|null getPermissions(?string $type, Model\User $user, bool $quote = true)
 * @method bool __isBasedOnLatestData()
 * @method string getCurrentFullPath()
 * @method int getChildAmount($objectTypes = [DataObject::OBJECT_TYPE_OBJECT, DataObject::OBJECT_TYPE_VARIANT, DataObject::OBJECT_TYPE_FOLDER], Model\User $user = null)
 * @method array getChildPermissions(?string $type, Model\User $user, bool $quote = true)
 */
abstract class AbstractObject extends Model\Element\AbstractElement
{
    const OBJECT_TYPE_FOLDER = 'folder';

    const OBJECT_TYPE_OBJECT = 'object';

    const OBJECT_TYPE_VARIANT = 'variant';

    const OBJECT_CHILDREN_SORT_BY_DEFAULT = 'key';

    const OBJECT_CHILDREN_SORT_BY_INDEX = 'index';

    const OBJECT_CHILDREN_SORT_ORDER_DEFAULT = 'ASC';

    /**
     * possible types of a document
     *
     * @var string[]
     */
    public static array $types = [self::OBJECT_TYPE_FOLDER, self::OBJECT_TYPE_OBJECT, self::OBJECT_TYPE_VARIANT];

    private static bool $hideUnpublished = false;

    private static bool $getInheritedValues = false;

    /**
     * @internal
     */
    protected static bool $disableDirtyDetection = false;

    /**
     * @internal
     *
     * @var string[]
     */
    protected static array $objectColumns = ['id', 'parentid', 'type', 'key', 'classid', 'classname', 'path'];

    /**
     * @internal
     */
    protected string $type = 'object';

    /**
     * @internal
     */
    protected ?string $key = null;

    /**
     * @internal
     */
    protected int $index = 0;

    /**
     * Contains a list of sibling documents
     *
     * @internal
     *
     * @var array<string, Listing>
     */
    protected array $siblings = [];

    /**
     * @internal
     *
     * @var array<string, Listing>
     */
    protected array $children = [];

    /**
     * @internal
     */
    protected ?string $childrenSortBy = null;

    /**
     * @internal
     */
    protected ?string $childrenSortOrder = null;

    /**
     * @internal
     *
     * @var string|null
     */
    protected $classId = null;

    /**
     * @internal
     *
     */
    protected ?array $__rawRelationData = null;

    /**
     * Change token of the objects row (DATETIME(6), maintained by the database) this object was loaded from or last
     * saved to. Null when unknown, e.g. for an object restored from a version. Prefixed like the other internal
     * properties, so it cannot collide with a data object field named changeToken.
     *
     * @internal
     */
    protected ?string $__changeToken = null;

    /**
     * True while save() runs for this instance, from the moment its change token was checked against the locked objects
     * row. That transaction holds the row lock until it ends, so every token change in between was written by the
     * running save itself and saving the same instance again from within it (e.g. in a version listener) is not
     * a concurrent change. Never serialized.
     *
     * @internal
     */
    protected bool $__saveInProgress = false;

    protected function getBlockedVars(): array
    {
        $blockedVars = ['versions', 'class', 'scheduledTasks', 'omitMandatoryCheck', '__saveInProgress'];

        if ($this->isInDumpState()) {
            // this is if we want to make a full dump of the object (eg. for a new version), including children for recyclebin
            // the change token belongs to the live row, a version or recycle bin dump must not carry it
            $blockedVars = array_merge($blockedVars, ['dirtyFields', '__changeToken']);
        } else {
            // this is if we want to cache the object
            // the calculated value snapshot belongs to the version dump of an object restored
            // from a version (see Concrete::__getCalculatedValueSnapshot()) and must never leak into the cache
            $blockedVars = array_merge($blockedVars, ['children', 'properties', '__calculatedValueSnapshot']);
        }

        return $blockedVars;
    }

    public static function getHideUnpublished(): bool
    {
        return self::$hideUnpublished;
    }

    public static function setHideUnpublished(bool $hideUnpublished): void
    {
        self::$hideUnpublished = $hideUnpublished;
    }

    public static function doHideUnpublished(): bool
    {
        return self::$hideUnpublished;
    }

    public static function setGetInheritedValues(bool $getInheritedValues): void
    {
        self::$getInheritedValues = $getInheritedValues;
    }

    public static function getGetInheritedValues(): bool
    {
        return self::$getInheritedValues;
    }

    public static function doGetInheritedValues(?Concrete $object = null): bool
    {
        if (self::$getInheritedValues && $object !== null) {
            $class = $object->getClass();

            return $class->getAllowInherit();
        }

        return self::$getInheritedValues;
    }

    public static function getTypes(): array
    {
        return self::$types;
    }

    /**
     * Static helper to get an object by the passed ID
     *
     * Objects are loaded without a row lock. Pass `lock => true` to load the data row of a data object with
     * `FOR UPDATE`, e.g. to serialize a read-modify-write cycle inside your own transaction. A cached object would not
     * take the lock, so `lock => true` always reads from the database, like `force => true`.
     *
     * @param array{force?: bool, lock?: bool, ...} $params
     *
     * @throws InvalidArgumentException when the lock option is not boolean
     */
    public static function getById(int $id, array $params = []): ?static
    {
        if ($id < 1) {
            return null;
        }

        $cacheKey = self::getCacheKey($id);

        $lock = self::getLockParam($params);
        unset($params['lock']);
        $params = Model\Element\Service::prepareGetByIdParams($params);
        $force = $params['force'] || $lock;

        if (!$force && RuntimeCache::isRegistered($cacheKey)) {
            $object = RuntimeCache::get($cacheKey);
            if ($object && static::typeMatch($object)) {
                return $object;
            }
        }

        if ($force || !($object = Cache::load($cacheKey))) {
            $object = new Model\DataObject();
            $previouslyCached = RuntimeCache::isRegistered($cacheKey) ? RuntimeCache::get($cacheKey) : null;

            try {
                $typeInfo = $object->getDao()->getTypeById($id);

                if (!empty($typeInfo['type']) && in_array($typeInfo['type'], DataObject::$types)) {
                    if ($typeInfo['type'] == DataObject::OBJECT_TYPE_FOLDER) {
                        $className = Folder::class;
                    } else {
                        $className = 'Pimcore\\Model\\DataObject\\' . ucfirst($typeInfo['className']);
                    }

                    /** @var AbstractObject $object */
                    $object = self::getModelFactory()->build($className);
                    RuntimeCache::set($cacheKey, $object);

                    $dao = $object->getDao();
                    if ($lock && $dao instanceof Concrete\Dao) {
                        $dao->getById($id, true);
                    } else {
                        $dao->getById($id);
                    }

                    if ($object->getModificationDate() !== null) {
                        $object->__setDataVersionTimestamp($object->getModificationDate());
                    }

                    Service::recursiveResetDirtyMap($object);

                    // force loading of relation data
                    if ($object instanceof Concrete) {
                        $object->__getRawRelationData();
                    }

                    Cache::save($object, $cacheKey);
                } else {
                    throw new Model\Exception\NotFoundException('No entry for object id ' . $id);
                }
            } catch (Model\Exception\NotFoundException $e) {
                Logger::debug($e->getMessage());

                return null;
            } catch (Throwable $e) {
                // the object is registered before it is hydrated, e.g. a lock wait timeout of a locking read must not
                // leave a half loaded one behind for the next caller
                RuntimeCache::set($cacheKey, $previouslyCached);

                throw $e;
            }
        } else {
            RuntimeCache::set($cacheKey, $object);
        }

        if (!static::typeMatch($object)) {
            return null;
        }

        Pimcore::getEventDispatcher()->dispatch(
            new DataObjectEvent($object, ['params' => $params]),
            DataObjectEvents::POST_LOAD
        );

        return $object;
    }

    /**
     * See getById() for the `lock` option.
     *
     * @param array{force?: bool, lock?: bool, ...} $params
     *
     * @throws InvalidArgumentException when the lock option is not boolean
     */
    public static function getByPath(string $path, array $params = []): static|null
    {
        if (!$path) {
            return null;
        }

        $path = Model\Element\Service::correctPath($path);

        $lock = self::getLockParam($params);
        unset($params['lock']);

        try {
            $object = new static();

            Model\Element\Service::getByPathWithNfcFallback(
                fn (string $candidate) => $object->getDao()->getByPath($candidate),
                $path
            );

            $preparedParams = Model\Element\Service::prepareGetByIdParams($params);
            $preparedParams['lock'] = $lock;

            return static::getById($object->getId(), $preparedParams);
        } catch (Model\Exception\NotFoundException $e) {
            return null;
        }
    }

    /**
     * @throws Exception
     */
    public static function getList(array $config = []): Listing
    {
        $className = DataObject::class;
        // get classname
        if (!in_array(static::class, [__CLASS__, Concrete::class, Folder::class], true)) {
            $tmpObject = new static();
            if ($tmpObject instanceof Concrete) {
                $className = 'Pimcore\\Model\\DataObject\\' . ucfirst($tmpObject->getClassName());
            }
        }

        if (!empty($config['class'])) {
            $className = ltrim($config['class'], '\\');
        }

        if ($className) {
            $listClass = $className . '\\Listing';
            /** @var DataObject\Listing $list */
            $list = self::getModelFactory()->build($listClass);
            $list->setValues($config);

            return $list;
        }

        throw new Exception('Unable to initiate list class - class not found or invalid configuration');
    }

    /**
     * @internal
     */
    protected static function typeMatch(AbstractObject $object): bool
    {
        return static::class === self::class || $object instanceof static;
    }

    /**
     * Returns a list of the children objects
     */
    public function getChildren(
        array $objectTypes = [
            self::OBJECT_TYPE_OBJECT,
            self::OBJECT_TYPE_VARIANT,
            self::OBJECT_TYPE_FOLDER,
        ],
        bool $includingUnpublished = false
    ): Listing {
        $cacheKey = $this->getListingCacheKey(func_get_args());

        if (!isset($this->children[$cacheKey])) {
            if ($this->getId()) {
                $list = new Listing();
                $list->setUnpublished($includingUnpublished);
                $list->setCondition('parentId = ?', $this->getId());
                $list->setOrderKey($this->getChildrenSortBy());
                $list->setOrder($this->getChildrenSortOrder());
                $list->setObjectTypes($objectTypes);
                $this->children[$cacheKey] = $list;
            } else {
                $list = new Listing();
                $list->setObjects([]);
                $this->children[$cacheKey] = $list;
            }
        }

        return $this->children[$cacheKey];
    }

    /**
     * Quick test if there are children
     */
    public function hasChildren(
        array $objectTypes = [
            self::OBJECT_TYPE_OBJECT,
            self::OBJECT_TYPE_VARIANT,
            self::OBJECT_TYPE_FOLDER,
        ],
        ?bool $includingUnpublished = null
    ): bool {
        return $this->getDao()->hasChildren($objectTypes, $includingUnpublished);
    }

    /**
     * Get a list of the sibling objects
     */
    public function getSiblings(
        array $objectTypes = [
            self::OBJECT_TYPE_OBJECT,
            self::OBJECT_TYPE_VARIANT,
            self::OBJECT_TYPE_FOLDER,
        ],
        bool $includingUnpublished = false
    ): Listing {
        $cacheKey = $this->getListingCacheKey(func_get_args());

        if (!isset($this->siblings[$cacheKey])) {
            $parentElement = $this->getParent();
            if ($parentElement) {
                $list = new Listing();
                $list->setUnpublished($includingUnpublished);
                $list->addConditionParam('parentId = ?', $parentElement->getId());
                if ($this->getId()) {
                    $list->addConditionParam('id != ?', $this->getId());
                }
                $list->setObjectTypes($objectTypes);
                $list->setOrderKey($parentElement->getChildrenSortBy());
                $list->setOrder($parentElement->getChildrenSortOrder());
                $this->siblings[$cacheKey] = $list;
            } else {
                $list = new Listing();
                $list->setObjects([]);
                $this->siblings[$cacheKey] = $list;
            }
        }

        return $this->siblings[$cacheKey];
    }

    /**
     * Returns true if the object has at least one sibling
     */
    public function hasSiblings(
        array $objectTypes = [
            self::OBJECT_TYPE_OBJECT,
            self::OBJECT_TYPE_VARIANT,
            self::OBJECT_TYPE_FOLDER,
        ],
        ?bool $includingUnpublished = null
    ): bool {
        return $this->getDao()->hasSiblings($objectTypes, $includingUnpublished);
    }

    /**
     * @internal
     *
     * @throws Exception
     */
    protected function doDelete(): void
    {
        // delete children
        $children = $this->getChildren(self::$types, true);
        foreach ($children as $child) {
            $child->delete();
        }

        // remove dependencies
        $d = new Model\Dependency;
        $d->cleanAllForElement($this);

        // remove all properties
        $this->getDao()->deleteAllProperties();
    }

    /**
     * @throws Exception
     */
    public function delete(): void
    {
        $this->retryableTransaction(
            beforeRetryables: function () {
                $this->dispatchEvent(new DataObjectEvent($this), DataObjectEvents::PRE_DELETE);
            },
            retryableFunc: function () {
                $this->doDelete();
                $this->getDao()->delete();
            },
            onCommit:function () {
                //clear parent data from registry
                $parentCacheKey = self::getCacheKey($this->getParentId());
                if (RuntimeCache::isRegistered($parentCacheKey)) {

                    $parent = RuntimeCache::get($parentCacheKey);
                    if ($parent instanceof self) {
                        $parent->setChildren(null);
                    }
                }
                // empty object cache
                $this->clearDependentCache();

                //clear object from registry
                RuntimeCache::set(self::getCacheKey($this->getId()), null);

                $this->dispatchEvent(new DataObjectEvent($this), DataObjectEvents::POST_DELETE);
            },
            onFailure: function ($e) {
                $failureEvent = new DataObjectEvent($this);
                $failureEvent->setArgument('exception', $e);
                $this->dispatchEvent($failureEvent, DataObjectEvents::POST_DELETE_FAILURE);

            }
        );
    }

    public function save(array $parameters = []): static
    {
        $isUpdate = false;
        $isDirtyDetectionDisabled = false;
        $newChangeToken = null;
        $updatedChildren = [];
        $differentOldPath = '';
        $hideUnpublishedBackup = false;
        /** @var AbstractObject|null $parent */
        $parent = null;
        $isNestedSave = $this->__saveInProgress;

        try {
            $this->retryableTransaction(
                beforeRetryables: function () use (
                    &$isUpdate,
                    &$parameters,
                    &$isDirtyDetectionDisabled,
                    &$parent
                ) {
                    $isDirtyDetectionDisabled = self::isDirtyDetectionDisabled();
                    $preEvent = new DataObjectEvent($this, $parameters);
                    if ($this->getId()) {
                        $isUpdate = true;
                        $this->dispatchEvent($preEvent, DataObjectEvents::PRE_UPDATE);
                    } else {
                        self::disableDirtyDetection();
                        $this->dispatchEvent($preEvent, DataObjectEvents::PRE_ADD);
                    }

                    $parameters = $preEvent->getArguments();

                    $this->correctPath();

                    // load the parent outside of the save transaction: a non-locking read in the transaction before this
                    // object's row lock would let the relation rows (see below) be read from an outdated snapshot. This
                    // does not help when save() runs inside an outer transaction that already read from the database.
                    if ($isUpdate) {
                        $parent = DataObject::getById($this->getParentId());
                    }
                },
                retryableFunc: function () use (
                    &$isUpdate,
                    &$parameters,
                    &$newChangeToken,
                    &$updatedChildren,
                    &$differentOldPath,
                    &$hideUnpublishedBackup,
                    &$parent,
                    $isNestedSave
                ) {
                    // a retried transaction starts over, its row lock is gone until it is taken again below
                    $this->__saveInProgress = $isNestedSave;

                    $hideUnpublishedBackup = self::getHideUnpublished();
                    self::setHideUnpublished(false);

                    if (!in_array($this->getType(), self::$types)) {
                        throw new Exception('invalid object type given: [' . $this->getType() . ']');
                    }

                    if (!$isUpdate) {
                        $this->getDao()->create();
                        // a new object has no relations yet, see the reset of the raw relation data below
                        $this->__rawRelationData = [];
                    }

                    // get the old path from the database before the update is done
                    $oldPath = null;
                    if ($isUpdate) {
                        // lock this object's row, so a concurrent move of this object is serialized. The parent's row is
                        // only locked when the object is moved or renamed: that is the only case in which the
                        // circular reference check needs the parent's path to stay stable. Locking it on every save would
                        // serialize all concurrent saves of sibling objects.
                        $oldPath = $this->getDao()->getCurrentFullPathForUpdate();
                        $parentFullPath = $oldPath !== $this->getRealFullPath()
                            ? $parent?->getDao()->getCurrentFullPathForUpdate()
                            : null;

                        $this->assertParentIsNotOwnDescendant($oldPath, $parentFullPath);

                        // the row is locked by now, so the token cannot change until this transaction ends
                        $this->assertBasedOnCurrentData();
                        $this->__saveInProgress = true;

                        // relations are saved as a delta against the raw relation data, which might be outdated (read
                        // before a concurrent save, or copied from another object by cloning). Reset it before update()
                        // lazy loads any relation field, so the delta is calculated against the current database state.
                        $this->__rawRelationData = null;
                    }

                    // if the old path is different from the new path, update all children
                    // we need to do the update of the children's path before $this->update() because the
                    // inheritance helper needs the correct paths of the children in InheritanceHelper::buildTree()
                    $updatedChildren = [];
                    if ($oldPath && $oldPath != $this->getRealFullPath()) {
                        $differentOldPath = $oldPath;
                        $this->getDao()->updateWorkspaces();
                        $updatedChildren = $this->getDao()->updateChildPaths($oldPath) ?? [];
                    }

                    $this->update($isUpdate, $parameters);

                    // renewed explicitly: a store-only change in the same second leaves the objects row unchanged
                    $newChangeToken = $this->getDao()->renewChangeToken();

                    self::setHideUnpublished($hideUnpublishedBackup);
                },
                onBeforeRetry: function ($e) use (&$hideUnpublishedBackup) {
                    self::setHideUnpublished($hideUnpublishedBackup);

                    if ($e instanceof UniqueConstraintViolationException) {
                        throw (new StructuredValidationException('unique constraint violation', 0, $e))
                            ->setTranslation(ValidationMessageKey::UNIQUE_CONSTRAINT);
                    }
                },
                onCommit: function () use (
                    &$isUpdate,
                    &$parameters,
                    &$newChangeToken,
                    &$differentOldPath,
                    &$updatedChildren,
                    &$isDirtyDetectionDisabled
                ) {
                    // only after the commit: a retried transaction must still compare against the token it loaded
                    $this->__changeToken = $newChangeToken;

                    $additionalTags = [];

                    foreach ($updatedChildren as $objectId) {
                        $tag = 'object_' . $objectId;
                        $additionalTags[] = $tag;

                        // remove the child also from registry (internal cache) to avoid path inconsistencies during long running scripts, such as CLI
                        RuntimeCache::set($tag, null);
                    }

                    $this->clearDependentCache($additionalTags);

                    if ($differentOldPath) {
                        $this->renewInheritedProperties();
                    }

                    // add to queue that saves dependencies
                    $this->addToDependenciesQueue();

                    //Reset Relational data to force a reload
                    $this->__rawRelationData = null;

                    $postEvent = new DataObjectEvent($this, $parameters);
                    if ($isUpdate) {
                        if ($differentOldPath) {
                            $postEvent->setArgument('oldPath', $differentOldPath);
                        }
                        $this->dispatchEvent($postEvent, DataObjectEvents::POST_UPDATE);
                    } else {
                        self::setDisableDirtyDetection($isDirtyDetectionDisabled);
                        $this->dispatchEvent($postEvent, DataObjectEvents::POST_ADD);
                    }

                },
                onFailure: function ($e) use (&$isUpdate, &$parameters, &$isDirtyDetectionDisabled) {
                    $failureEvent = new DataObjectEvent($this, $parameters);
                    $failureEvent->setArgument('exception', $e);
                    if ($isUpdate) {
                        $this->dispatchEvent($failureEvent, DataObjectEvents::POST_UPDATE_FAILURE);
                    } else {
                        // like POST_ADD, POST_ADD_FAILURE listeners run with the dirty detection restored
                        self::setDisableDirtyDetection($isDirtyDetectionDisabled);
                        $this->dispatchEvent($failureEvent, DataObjectEvents::POST_ADD_FAILURE);
                    }
                }
            );
        } catch (Throwable $e) {
            // onFailure restores the dirty detection of a failed add, but retryableFunction() passes only exceptions
            // to it, not errors
            self::setDisableDirtyDetection($isDirtyDetectionDisabled);

            throw $e;
        } finally {
            $this->__saveInProgress = $isNestedSave;
        }

        return $this;
    }

    /**
     * @internal
     *
     * @throws Exception
     */
    protected function assertParentIsNotOwnDescendant(?string $currentFullPath, ?string $parentFullPath): void
    {
        if ($currentFullPath !== null && $parentFullPath !== null && str_starts_with($parentFullPath, $currentFullPath . '/')) {
            throw new Exception('Cannot set parent, because the new parent is one of its own children, which would create a circular reference in the tree.');
        }
    }

    /**
     * @internal
     *
     * @throws Exception|DuplicateFullPathException
     */
    protected function correctPath(): void
    {
        // set path
        if ($this->getId() != 1) { // not for the root node
            if (!Element\Service::isValidKey($this->getKey(), 'object')) {
                throw new Exception('invalid key for object with id [ '.$this->getId().' ] key is: [' . $this->getKey() . ']');
            }

            if (!$this->getParentId()) {
                throw new Exception('ParentID is mandatory and can´t be null. If you want to add the element as a child to the tree´s root node, consider setting ParentID to 1.');
            }

            if ($this->getParentId() == $this->getId()) {
                throw new Exception("ParentID and ID are identical, an element can't be the parent of itself in the tree.");
            }

            $parent = DataObject::getById($this->getParentId());
            if (!$parent) {
                throw new Exception('ParentID not found.');
            }

            // use the parent's path from the database here (getCurrentFullPath), to ensure the path really exists and does not rely on the path
            // that is currently in the parent object (in memory), because this might have changed but wasn't not saved
            $this->assertParentIsNotOwnDescendant($this->getDao()->getCurrentFullPath(), $parent->getDao()->getCurrentFullPath());

            $this->setPath(str_replace('//', '/', $parent->getCurrentFullPath().'/'));

            if (strlen($this->getKey()) < 1) {
                throw new Exception('DataObject requires key');
            }
        } elseif ($this->getId() == 1) {
            // some data in root node should always be the same
            $this->setParentId(0);
            $this->setPath('/');
            $this->setKey('');
            $this->setType(DataObject::OBJECT_TYPE_FOLDER);
        }

        if (Service::pathExists($this->getRealFullPath())) {
            $duplicate = DataObject::getByPath($this->getRealFullPath());
            if ($duplicate instanceof self && $duplicate->getId() != $this->getId()) {
                $duplicateFullPathException = new DuplicateFullPathException('Duplicate full path [ '.$this->getRealFullPath().' ] - cannot save object');
                $duplicateFullPathException->setDuplicateElement($duplicate);
                $duplicateFullPathException->setCauseElement($this);

                throw $duplicateFullPathException;
            }
        }

        $this->validatePathLength();
    }

    /*
     * @throws Exception
     *
     * @internal
     */
    protected function update(?bool $isUpdate = null, array $params = []): void
    {
        $this->updateModificationInfos();

        if ($this->isFieldDirty('properties')) {
            // save properties
            $properties = $this->getProperties();
            $this->getDao()->deleteAllProperties();

            foreach ($properties as $property) {
                if (!$property->getInherited()) {
                    $property->setDao(null);
                    $property->setCid($this->getId());
                    $property->setCtype('object');
                    $property->setCpath($this->getRealFullPath());
                    $property->save();
                }
            }
        }

        // force loading of relation data
        if ($this instanceof Concrete) {
            $this->__getRawRelationData();
        }

        // set object to registry
        RuntimeCache::set(self::getCacheKey($this->getId()), $this);
    }

    public function clearDependentCache(array $additionalTags = []): void
    {
        self::clearDependentCacheByObjectId($this->getId(), $additionalTags);
    }

    /**
     * @internal
     */
    public static function clearDependentCacheByObjectId(int $objectId, array $additionalTags = []): void
    {
        if (!$objectId) {
            throw new Exception('object ID missing');
        }

        try {
            $tags = ['object_' . $objectId, 'object_properties', 'output'];
            $tags = array_merge($tags, $additionalTags);

            Cache::clearTags($tags);
        } catch (Exception $e) {
            Logger::crit((string) $e);
        }
    }

    /**
     * @internal
     */
    public function saveIndex(int $index): void
    {
        $this->getDao()->saveIndex($index);
        $this->clearDependentCache();
    }

    public function getFullPath(): string
    {
        $path = $this->getPath() . $this->getKey();

        return $path;
    }

    public function getRealPath(): string
    {
        return $this->getPath();
    }

    public function getRealFullPath(): string
    {
        return $this->getFullPath();
    }

    public function getParentId(): ?int
    {
        $parentId = parent::getParentId();

        // fall back to parent if no ID is set but we have a parent object
        if (!$parentId && $this->parent) {
            return $this->parent->getId();
        }

        return $parentId;
    }

    public function getType(): string
    {
        return $this->type;
    }

    public function getKey(): ?string
    {
        return $this->key;
    }

    public function getIndex(): int
    {
        return $this->index;
    }

    public function setParentId(?int $parentId): static
    {
        if ($parentId !== $this->parentId) {
            $this->markFieldDirty('parentId');
        }

        parent::setParentId($parentId);

        $this->siblings = [];

        return $this;
    }

    public function setType(string $type): static
    {
        $this->type = $type;

        return $this;
    }

    public function setKey(string $key): static
    {
        $this->key = $key;

        return $this;
    }

    public function setIndex(int $index): static
    {
        $this->index = $index;

        return $this;
    }

    public function setChildrenSortBy(?string $childrenSortBy): void
    {
        if ($this->childrenSortBy !== $childrenSortBy) {
            $this->children = [];
        }
        $this->childrenSortBy = $childrenSortBy;
    }

    /**
     * @return $this
     */
    public function setChildren(
        ?Listing $children,
        array $objectTypes = [
            self::OBJECT_TYPE_OBJECT,
            self::OBJECT_TYPE_VARIANT,
            self::OBJECT_TYPE_FOLDER,
        ],
        bool $includingUnpublished = false
    ): static {
        if ($children === null) {
            // unset all cached children
            $this->children = [];
        } else {
            //default cache key
            $cacheKey = $this->getListingCacheKey([$objectTypes, $includingUnpublished]);
            $this->children[$cacheKey] = $children;
        }

        return $this;
    }

    public function getParent(): ?AbstractObject
    {
        $parent = parent::getParent();

        return $parent instanceof AbstractObject ? $parent : null;
    }

    public function setParent(?ElementInterface $parent): static
    {
        $newParentId = $parent instanceof self ? $parent->getId() : null;
        $this->setParentId($newParentId);
        /** @var Element\AbstractElement $parent */
        $this->parent = $parent;

        return $this;
    }

    public function getChildrenSortBy(): string
    {
        return $this->childrenSortBy ?? self::OBJECT_CHILDREN_SORT_BY_DEFAULT;
    }

    public static function doNotRestoreKeyAndPath(): bool
    {
        return self::$doNotRestoreKeyAndPath;
    }

    public static function setDoNotRestoreKeyAndPath(bool $doNotRestoreKeyAndPath): void
    {
        self::$doNotRestoreKeyAndPath = $doNotRestoreKeyAndPath;
    }

    /**
     * @throws Exception
     */
    public function get(string $fieldName, ?string $language = null): mixed
    {
        if (!$fieldName) {
            throw new Exception('Field name must not be empty.');
        }

        return $this->{'get'.ucfirst($fieldName)}($language);
    }

    /**
     * @throws Exception
     */
    public function set(string $fieldName, mixed $value, ?string $language = null): mixed
    {
        if (!$fieldName) {
            throw new Exception('Field name must not be empty.');
        }

        return $this->{'set'.ucfirst($fieldName)}($value, $language);
    }

    /**
     * @internal
     */
    public static function isDirtyDetectionDisabled(): bool
    {
        return self::$disableDirtyDetection;
    }

    /**
     * @internal
     */
    public static function setDisableDirtyDetection(bool $disableDirtyDetection): void
    {
        self::$disableDirtyDetection = $disableDirtyDetection;
    }

    /**
     * @internal
     */
    public static function disableDirtyDetection(): void
    {
        self::setDisableDirtyDetection(true);
    }

    /**
     * @internal
     */
    public static function enableDirtyDetection(): void
    {
        self::setDisableDirtyDetection(false);
    }

    /**
     * @internal
     */
    public function __getChangeToken(): ?string
    {
        return $this->__changeToken;
    }

    /**
     * @internal
     */
    public function __setChangeToken(?string $changeToken): void
    {
        $this->__changeToken = $changeToken;
    }

    /**
     * Compares the change token this object was loaded with against the locked objects row. A mismatch means another
     * process wrote or deleted the row in the meantime, so saving would overwrite the concurrent change or recreate
     * the deleted row.
     *
     * @throws StaleDataException
     */
    private function assertBasedOnCurrentData(): void
    {
        if ($this->__changeToken === null || $this->__saveInProgress) {
            return;
        }

        $currentToken = $this->getDao()->getChangeTokenForUpdate();
        if ($currentToken === $this->__changeToken) {
            return;
        }

        throw new StaleDataException(sprintf(
            'Object %d was %s by another process since it was loaded, reload it with getById() and [\'force\' => true] and apply the changes again',
            $this->getId(),
            $currentToken === null ? 'deleted' : 'changed'
        ));
    }

    /**
     * Extracts and validates the 'lock' option from the given params, false (no row lock) if it is not given.
     *
     * @param array<string, mixed> $params
     */
    private static function getLockParam(array $params): bool
    {
        if (!array_key_exists('lock', $params)) {
            return false;
        }

        if (!is_bool($params['lock'])) {
            throw new InvalidArgumentException('The "lock" parameter must be of type boolean');
        }

        return $params['lock'];
    }

    /**
     * @internal
     */
    protected function getListingCacheKey(array $args = []): string
    {
        $objectTypes = $args[0] ?? [self::OBJECT_TYPE_OBJECT, self::OBJECT_TYPE_VARIANT, self::OBJECT_TYPE_FOLDER];
        $includingUnpublished = (bool)($args[1] ?? false);

        if (is_array($objectTypes)) {
            $objectTypes = implode('_', $objectTypes);
        }

        $cacheKey = $objectTypes . (!empty($includingUnpublished) ? '_' : '') . (string)$includingUnpublished;

        return $cacheKey;
    }

    /**
     * @return AbstractObject
     */
    public function setChildrenSortOrder(?string $reverseSort): Element\ElementInterface
    {
        $this->childrenSortOrder = $reverseSort;

        return $this;
    }

    public function getChildrenSortOrder(): string
    {
        return $this->childrenSortOrder ?? self::OBJECT_CHILDREN_SORT_ORDER_DEFAULT;
    }

    /**
     * @return $this
     */
    public function setClassId(string $classId): static
    {
        $this->classId = $classId;

        return $this;
    }

    public function getClassId(): ?string
    {
        return $this->classId;
    }

    /**
     * @internal
     *
     */
    public function __getRawRelationData(): array
    {
        if ($this->__rawRelationData === null) {
            $db = Db::get();
            $this->__rawRelationData = $db->fetchAllAssociative('SELECT * FROM object_relations_' . $this->getClassId() . ' WHERE src_id = ?', [$this->getId()]);
        }

        return $this->__rawRelationData;
    }

    /**
     * load lazy loaded fields before cloning
     */
    public function __clone(): void
    {
        parent::__clone();

        $this->parent = null;
        // note that children is currently needed for the recycle bin
        $this->siblings = [];
    }

    /**
     * @return mixed
     *
     * @throws Exception
     */
    public static function __callStatic(string $method, array $arguments)
    {
        $propertyName = lcfirst(preg_replace('/^getBy/i', '', $method));

        $db = \Pimcore\Db::get();

        if (in_array(strtolower($propertyName), self::$objectColumns)) {
            $value = array_key_exists(0, $arguments) ? $arguments[0] : throw new InvalidArgumentException('Mandatory argument $value not set.');
            $limit = $arguments[1] ?? null;
            $offset = $arguments[2] ?? 0;
            $objectTypes = $arguments[3] ?? null;

            $defaultCondition = $db->quoteIdentifier($propertyName).' = '.$db->quote($value).' ';

            $listConfig = [
                'condition' => $defaultCondition,
            ];

            if (!is_array($limit)) {
                $listConfig['limit'] = $limit;
                $listConfig['offset'] = $offset;
            } else {
                $listConfig = array_merge($listConfig, $limit);
                $limitCondition = $limit['condition'] ?? '';
                $listConfig['condition'] = $defaultCondition.$limitCondition;
            }

            $list = static::makeList($listConfig, $objectTypes);

            if (isset($listConfig['limit']) && $listConfig['limit'] == 1) {
                $elements = $list->getObjects();

                return isset($elements[0]) ? $elements[0] : null;
            }

            return $list;
        }

        // there is no property for the called method, so throw an exception
        Logger::error('Class: DataObject\\AbstractObject => call to undefined static method ' . $method);

        throw new Exception('Call to undefined static method ' . $method . ' in class DataObject\\AbstractObject');
    }

    /**
     * @throws Exception
     */
    protected static function makeList(array $listConfig, ?array $objectTypes): Listing
    {
        $allowedObjectTypes = [static::OBJECT_TYPE_VARIANT, static::OBJECT_TYPE_OBJECT];
        $list = static::getList($listConfig);

        if (empty($objectTypes)) {
            $objectTypes = $allowedObjectTypes;
        } elseif (array_diff($objectTypes, $allowedObjectTypes)) {
            Logger::error('Class: DataObject\\AbstractObject => Unsupported object type in array ' . implode(',', $objectTypes));

            throw new Exception('Unsupported object type in array [' . implode(',', $objectTypes) . '] in class DataObject\\AbstractObject');
        }

        $list->setObjectTypes($objectTypes);

        return $list;
    }
}

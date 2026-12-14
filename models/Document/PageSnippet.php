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

namespace Pimcore\Model\Document;

use __PHP_Incomplete_Class;
use Exception;
use Pimcore;
use Pimcore\Document\Editable\EditableUsageResolver;
use Pimcore\Event\DocumentEvents;
use Pimcore\Event\Model\DocumentEvent;
use Pimcore\Http\RequestHelper;
use Pimcore\Logger;
use Pimcore\Messenger\VersionDeleteMessage;
use Pimcore\Model;
use Pimcore\Model\Document;
use Pimcore\Model\Document\Editable\Loader\EditableLoaderInterface;
use Pimcore\Model\Element\StructuredValidationException;
use Pimcore\Model\Element\ValidationMessageKey;
use Pimcore\SystemSettingsConfig;
use TypeError;

/**
 * @method Model\Document\PageSnippet\Dao getDao()
 * @method Model\Version|null getLatestVersion(?int $userId = null, bool $includingPublished = false)
 */
abstract class PageSnippet extends Model\Document
{
    use Model\Element\Traits\ScheduledTasksTrait;

    /**
     * @internal
     *
     */
    protected ?string $controller = null;

    /**
     * @internal
     *
     */
    protected ?string $template = null;

    /**
     * Contains all content-editables of the document
     *
     * @internal
     *
     *
     */
    protected ?array $editables = null;

    /**
     * Contains all versions of the document
     *
     * @internal
     *
     */
    protected ?array $versions = null;

    /**
     * @internal
     *
     */
    protected ?int $contentMainDocumentId = null;

    /**
     * @internal
     *
     * @var null|int
     */
    protected $contentMasterDocumentId;

    /**
     * @internal
     */
    protected bool $supportsContentMain = true;

    /**
     * @internal
     *
     */
    protected ?bool $missingRequiredEditable = null;

    /**
     * @internal
     */
    protected ?bool $staticGeneratorEnabled = null;

    /**
     * @internal
     *
     */
    protected ?int $staticGeneratorLifetime = null;

    /**
     * @internal
     *
     */
    protected array $inheritedEditables = [];

    private static bool $getInheritedValues = false;

    public function __construct()
    {
        $this->contentMasterDocumentId = & $this->contentMainDocumentId;
    }

    public static function setGetInheritedValues(bool $getInheritedValues): void
    {
        self::$getInheritedValues = $getInheritedValues;
    }

    public static function getGetInheritedValues(): bool
    {
        return self::$getInheritedValues;
    }

    public function save(array $parameters = []): static
    {
        // checking the required editables renders the document, so this needs to be
        // before the database transaction, see also https://github.com/pimcore/pimcore/issues/8992
        $this->checkMissingRequiredEditable();
        if ($this->getMissingRequiredEditable() && $this->getPublished()) {
            throw (new StructuredValidationException(
                'Prevented publishing document - missing values for required editables'
            ))->setTranslation(ValidationMessageKey::MISSING_REQUIRED_EDITABLES);
        }

        return parent::save($parameters);
    }

    protected function update(array $params = []): void
    {
        // update elements
        $editables = $this->getEditables();
        $this->getDao()->deleteAllEditables();

        parent::update($params);

        foreach ($editables as $editable) {
            if (!$editable->getInherited()) {
                $editable->setDao(null);
                $editable->setDocumentId($this->getId());
                $editable->save();
            }
        }

        // scheduled tasks are saved in $this->saveVersion();
        // save version if needed, only `existingVersion` is passed on, the versioning events keep their arguments
        $this->saveVersion(false, false, $params['versionNote'] ?? null, false, array_intersect_key($params, ['existingVersion' => true]));
    }

    /**
     * Accepts an additional optional argument `array $parameters = []` (read via func_get_arg())
     * with custom arguments that are passed on to the versioning events; `existingVersion` (Model\Version, internal)
     * writes the version data into that version instead of creating a new one. It will become a regular
     * method parameter in the next major version.
     *
     * @throws Exception
     */
    public function saveVersion(bool $setModificationDate = true, bool $saveOnlyVersion = true, ?string $versionNote = null, bool $isAutoSave = false /* , array $parameters = [] */): ?Model\Version
    {
        // TODO: promote $parameters to a regular signature parameter in the next major version (2027.1)
        $parameters = 5 <= func_num_args() ? func_get_arg(4) : [];
        if (!is_array($parameters)) {
            throw new TypeError(sprintf('%s(): Argument #5 ($parameters) must be of type array, %s given', __METHOD__, get_debug_type($parameters)));
        }
        $coreParameters = [
            'saveVersionOnly' => true,
            'isAutoSave' => $isAutoSave,
        ];
        $eventParameters = array_merge($parameters, $coreParameters);
        $existingVersion = $this->resolveExistingVersionParameter($parameters);

        try {
            // hook should be also called if "save only new version" is selected
            if ($saveOnlyVersion) {
                $preUpdateEvent = new DocumentEvent($this, $eventParameters);
                Pimcore::getEventDispatcher()->dispatch($preUpdateEvent, DocumentEvents::PRE_UPDATE);
            }

            // set date
            if ($setModificationDate) {
                $this->setModificationDate(time());
            }

            // scheduled tasks are saved always, they are not versioned!
            $this->saveScheduledTasks();

            // create version
            $version = null;

            // only create a new version if there is at least 1 allowed
            // or if saveVersion() was called directly (it's a newer version of the object)
            // with an existing version that version is written into, no version is added
            $documentsConfig = SystemSettingsConfig::get()['documents'];
            if ((is_null($documentsConfig['versions']['days'] ?? null) && is_null($documentsConfig['versions']['steps'] ?? null))
                || (!empty($documentsConfig['versions']['steps']))
                || !empty($documentsConfig['versions']['days'])
                || $setModificationDate
                || $existingVersion !== null) {
                $saveStackTrace = !($documentsConfig['versions']['disable_stack_trace'] ?? false);
                $version = $this->doSaveVersion($versionNote, $saveOnlyVersion, $saveStackTrace, $isAutoSave, $existingVersion);
            }

            // hook should be also called if "save only new version" is selected
            if ($saveOnlyVersion) {
                $postUpdateEvent = new DocumentEvent($this, $eventParameters);
                Pimcore::getEventDispatcher()->dispatch($postUpdateEvent, DocumentEvents::POST_UPDATE);
            }

            return $version;
        } catch (Exception $e) {
            $postUpdateFailureEvent = new DocumentEvent($this, array_merge($eventParameters, [
                'exception' => $e,
            ]));
            Pimcore::getEventDispatcher()->dispatch($postUpdateFailureEvent, DocumentEvents::POST_UPDATE_FAILURE);

            throw $e;
        }
    }

    protected function doDelete(): void
    {
        // Dispatch Symfony Message Bus to delete versions, bounded to the currently existing ones
        Pimcore::getContainer()->get('messenger.bus.pimcore-core')->dispatch(
            new VersionDeleteMessage(
                Service::getElementType($this),
                $this->getId(),
                Model\Version::getHighestIdForElement(Service::getElementType($this), $this->getId(), true) ?? 0
            )
        );

        // remove all tasks
        $this->getDao()->deleteAllTasks();

        parent::doDelete();
    }

    public function getCacheTags(array $tags = []): array
    {
        $tags = parent::getCacheTags($tags);

        foreach ($this->getEditables() as $editable) {
            $tags = $editable->getCacheTags($this, $tags);
        }

        return $tags;
    }

    public function resolveDependencies(): array
    {
        $dependencies = [parent::resolveDependencies()];

        foreach ($this->getEditables() as $editable) {
            $dependencies[] = $editable->resolveDependencies();
        }

        if ($this->getContentMainDocument() instanceof Document) {
            $mainDocumentId = $this->getContentMainDocument()->getId();
            $dependencies[] = [
                'document_' . $mainDocumentId => [
                    'id' => $mainDocumentId,
                    'type' => 'document',
                ],
            ];
        }

        return array_merge(...$dependencies);
    }

    public function getController(): ?string
    {
        if (empty($this->controller)) {
            $this->controller = Pimcore::getContainer()->getParameter('pimcore.documents.default_controller');
        }

        return $this->controller;
    }

    public function getTemplate(): ?string
    {
        return $this->template;
    }

    /**
     * @return $this
     */
    public function setController(?string $controller): static
    {
        $this->controller = $controller;

        return $this;
    }

    /**
     * @return $this
     */
    public function setTemplate(?string $template): static
    {
        $this->template = $template;

        return $this;
    }

    /**
     * Set raw data of an editable (eg. for editmode)
     *
     * @internal
     *
     * @return $this
     */
    public function setRawEditable(string $name, string $type, mixed $data): static
    {
        try {
            if ($type) {
                /** @var EditableLoaderInterface $loader */
                $loader = Pimcore::getContainer()->get(Document\Editable\Loader\EditableLoader::class);
                $editable = $loader->build($type);

                $this->editables = $this->editables ?? [];
                $this->editables[$name] = $editable;
                $this->editables[$name]->setDataFromEditmode($data);
                $this->editables[$name]->setName($name);
                $this->editables[$name]->setDocument($this);
            }
        } catch (Exception $e) {
            Logger::warning("can't set element " . $name . ' with the type ' . $type . ' to the document: ' . $this->getRealFullPath());
        }

        return $this;
    }

    /**
     * Set an element with the given key/name
     *
     *
     * @return $this
     */
    public function setEditable(Editable $editable): static
    {
        $this->getEditables();
        $this->editables[$editable->getName()] = $editable;

        return $this;
    }

    /**
     * @return $this
     */
    public function removeEditable(string $name): static
    {
        $this->getEditables();
        if (isset($this->editables[$name])) {
            unset($this->editables[$name]);
        }

        return $this;
    }

    /**
     * Get an editable with the given key/name
     *
     *
     */
    public function getEditable(string $name): ?Editable
    {
        $editables = $this->getEditables();
        if (isset($this->editables[$name])) {
            return $editables[$name];
        }

        $inheritedEditable = null;
        if (array_key_exists($name, $this->inheritedEditables)) {
            $inheritedEditable = $this->inheritedEditables[$name];
        }

        if (!$inheritedEditable) {
            // check for content main document (inherit data)
            $contentMainDocument = $this->getContentMainDocument();
            if ($contentMainDocument instanceof self && $contentMainDocument->getId() != $this->getId()) {
                $inheritedEditable = $contentMainDocument->getEditable($name);
                if ($inheritedEditable) {
                    $inheritedEditable = clone $inheritedEditable;
                    $inheritedEditable->setInherited(true);
                    $this->inheritedEditables[$name] = $inheritedEditable;
                }
            }
        }

        return $inheritedEditable;
    }

    /**
     *
     * @return $this
     *
     * @throws Exception
     */
    public function setContentMainDocumentId(int|string|null $contentMainDocumentId, bool $validate = false): static
    {
        // this is that the path is automatically converted to ID => when setting directly from admin UI
        if (!is_numeric($contentMainDocumentId) && !empty($contentMainDocumentId)) {
            if ($contentMainDocument = Document\PageSnippet::getByPath($contentMainDocumentId)) {
                $contentMainDocumentId = $contentMainDocument->getId();
            } else {
                // Content main document was deleted or don't exist
                $contentMainDocumentId = null;
            }
        }

        // Don't set the content main document if the document is already part of the main document chain
        if ($contentMainDocumentId) {
            if ($currentContentMainDocument = Document\PageSnippet::getById((int) $contentMainDocumentId)) {
                $maxDepth = 20;
                do {
                    if ($currentContentMainDocument->getId() === $this->getId()) {
                        throw new Exception('This document is already part of the main document chain, please choose a different one.');
                    }
                    $currentContentMainDocument = $currentContentMainDocument->getContentMainDocument();
                } while ($currentContentMainDocument && $maxDepth-- > 0 && $validate);
            } else {
                // Content main document was deleted or don't exist
                $contentMainDocumentId = null;
            }
        }

        $this->contentMainDocumentId = ($contentMainDocumentId ? (int) $contentMainDocumentId : null);

        return $this;
    }

    public function getContentMainDocumentId(): ?int
    {
        return $this->contentMainDocumentId;
    }

    public function getContentMainDocument(): ?PageSnippet
    {
        if ($mainDocumentId = $this->getContentMainDocumentId()) {
            return Document\PageSnippet::getById($mainDocumentId);
        }

        return null;
    }

    /**
     * @return $this
     */
    public function setContentMainDocument(?PageSnippet $document): static
    {
        if ($document instanceof self) {
            $this->setContentMainDocumentId($document->getId(), true);
        } else {
            $this->setContentMainDocumentId(null);
        }

        return $this;
    }

    public function hasEditable(string $name): bool
    {
        return $this->getEditable($name) !== null;
    }

    /**
     * @return Editable[]
     */
    public function getEditables(): array
    {
        if ($this->editables === null) {
            $documentEditables = $this->getDao()->getEditables();

            if (self::getGetInheritedValues() && $this->supportsContentMain() && $this->getContentMainDocument()) {
                $contentMainEditables = $this->getContentMainDocument()->getEditables();

                // Clone and mark every editable coming from the content-main document
                // as inherited so that the DAO's update() loop skips persisting them
                // onto this child document. Without this, any editable present in the
                // merged map (e.g. an areablock and all its children) gets written to
                // the child on the first Save & Publish, permanently shadowing the
                // inheritance and causing the content-main content to disappear on
                // subsequent page loads.
                //
                // PageSnippet::update() already guards against saving inherited editables:
                //   if (!$editable->getInherited()) { $editable->save(); }
                // getEditable() applies the same clone+setInherited pattern for the
                // single-editable lookup path; this keeps getEditables() consistent.
                $markedContentMainEditables = [];
                foreach ($contentMainEditables as $key => $contentMainEditable) {
                    $cloned = clone $contentMainEditable;
                    $cloned->setInherited(true);
                    $markedContentMainEditables[$key] = $cloned;
                }

                $documentEditables = array_merge($markedContentMainEditables, $documentEditables);
                $this->inheritedEditables = $documentEditables;
            }

            $this->setEditables($documentEditables);
        }

        return $this->editables;
    }

    /**
     * @return $this
     */
    public function setEditables(?array $editables): static
    {
        $this->editables = $editables;

        return $this;
    }

    /**
     * @return Model\Version[]
     */
    public function getVersions(): array
    {
        if ($this->versions === null) {
            $this->setVersions($this->getDao()->getVersions());
        }

        return $this->versions;
    }

    /**
     * @return $this
     */
    public function setVersions(?array $versions): static
    {
        $this->versions = $versions;

        return $this;
    }

    /**
     * @see Document::getFullPath
     *
     */
    public function getHref(): string
    {
        return $this->getFullPath();
    }

    public function __sleep(): array
    {
        $finalVars = [];
        $parentVars = parent::__sleep();

        $blockedVars = ['inheritedEditables'];

        foreach ($parentVars as $key) {
            if (!in_array($key, $blockedVars)) {
                $finalVars[] = $key;
            }
        }

        return $finalVars;
    }

    /**
     *
     *
     * @throws Exception
     */
    public function getUrl(?string $hostname = null, ?string $scheme = null): string
    {
        if (!$scheme) {
            $scheme = 'http://';

            /** @var RequestHelper $requestHelper */
            $requestHelper = Pimcore::getContainer()->get(RequestHelper::class);
            if ($requestHelper->hasMainRequest()) {
                $scheme = $requestHelper->getMainRequest()->getScheme() . '://';
            }
        }

        if (!$hostname) {
            $hostname = $this->getHostname();
        }

        $url = $scheme . $hostname;
        if ($this instanceof Page && $this->getPrettyUrl()) {
            $url .= $this->getPrettyUrl();
        } else {
            $site = \Pimcore\Tool\Frontend::getSiteForDocument($this);
            if ($site instanceof Model\Site) {
                $url .= preg_replace('@^'.$site->getRootPath().'/?@', '/', $this->getRealFullPath());
            } else {
                $url .= $this->getFullPath();
            }
        }

        return $url;
    }

    private function getHostname(): string
    {
        $site = \Pimcore\Tool\Frontend::getSiteForDocument($this);
        if ($site instanceof Model\Site && $site->getMainDomain()) {
            return $site->getMainDomain();
        }

        return \Pimcore\Config::getSystemConfiguration('general')['domain']
            ?: \Pimcore\Tool::getHostname()
            ?: throw new Exception('No hostname available');
    }

    /**
     * checks if the document is missing values for required editables
     *
     */
    public function getMissingRequiredEditable(): ?bool
    {
        return $this->missingRequiredEditable;
    }

    /**
     * @return $this
     */
    public function setMissingRequiredEditable(?bool $missingRequiredEditable): static
    {
        $this->missingRequiredEditable = $missingRequiredEditable;

        return $this;
    }

    /**
     * @internal
     *
     */
    public function supportsContentMain(): bool
    {
        return $this->supportsContentMain;
    }

    /**
     * Validates if there is a missing value for required editable
     *
     * @internal
     */
    protected function checkMissingRequiredEditable(): void
    {
        // load data which must be requested
        $this->getProperties();
        $this->getEditables();

        //Allowed tags for required check
        $allowedTypes = ['input', 'wysiwyg', 'textarea', 'numeric'];

        if ($this->getMissingRequiredEditable() === null) {
            /** @var EditableUsageResolver $editableUsageResolver */
            $editableUsageResolver = Pimcore::getContainer()->get(EditableUsageResolver::class);

            try {
                $documentCopy = Service::cloneMe($this);
                if ($documentCopy instanceof self) {
                    // rendering could fail if the controller/action doesn't exist, in this case we can skip the required check
                    $editableNames = $editableUsageResolver->getUsedEditableNames($documentCopy);
                    foreach ($editableNames as $editableName) {
                        $editable = $documentCopy->getEditable($editableName);
                        if ($editable instanceof Editable && in_array($editable->getType(), $allowedTypes)) {
                            $editableConfig = $editable->getConfig();
                            if ($editable->isEmpty() && isset($editableConfig['required']) && $editableConfig['required'] == true) {
                                $this->setMissingRequiredEditable(true);

                                break;
                            }
                        }
                    }
                }
            } catch (Exception $e) {
                // noting to do, as rendering the document failed for whatever reason
            }
        }
    }

    public function getStaticGeneratorEnabled(): ?bool
    {
        return $this->staticGeneratorEnabled;
    }

    public function setStaticGeneratorEnabled(?bool $staticGeneratorEnabled): void
    {
        $this->staticGeneratorEnabled = $staticGeneratorEnabled;
    }

    public function getStaticGeneratorLifetime(): ?int
    {
        return $this->staticGeneratorLifetime;
    }

    public function setStaticGeneratorLifetime(?int $staticGeneratorLifetime): void
    {
        $this->staticGeneratorLifetime = $staticGeneratorLifetime;
    }

    public function __wakeup(): void
    {
        $propertyMappings = [
            'contentMasterDocumentId' => 'contentMainDocumentId',
        ];

        foreach ($propertyMappings as $oldProperty => $newProperty) {
            if ($this->$newProperty === null) {
                $this->$newProperty = $this->$oldProperty;
                $this->$oldProperty = & $this->$newProperty;
            }
        }

        // A version holds the editables as serialized objects. An editable whose class is not available
        // anymore (a removed editable, or one of a bundle that is not installed anymore) comes back as
        // __PHP_Incomplete_Class and would break saving or rendering the document, so it is dropped.
        if (is_array($this->editables)) {
            $this->editables = array_filter(
                $this->editables,
                static fn (mixed $editable): bool => !$editable instanceof __PHP_Incomplete_Class
            );
        }

        parent::__wakeup();
    }
}

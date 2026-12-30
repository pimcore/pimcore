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

use Exception;
use Pimcore;
use Pimcore\Config;
use Pimcore\Document\Renderer\DocumentRendererInterface;
use Pimcore\Event\DocumentEvents;
use Pimcore\Event\Model\DocumentEvent;
use Pimcore\File;
use Pimcore\Image\HtmlToImage;
use Pimcore\Model;
use Pimcore\Model\Document;
use Pimcore\Model\Document\Editable\IdRewriterInterface;
use Pimcore\Model\Document\Editable\LazyLoadingInterface;
use Pimcore\Model\Element;
use Pimcore\Model\Element\ElementInterface;
use Pimcore\Model\Element\ValidationException;
use Pimcore\SystemSettingsConfig;
use Pimcore\Tool\Serialize;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Request;

/**
 * @method \Pimcore\Model\Document\Service\Dao getDao()
 * @method int[] getTranslations(Document $document, string $task = 'open')
 * @method void addTranslation(Document $document, Document $translation, string $language = null)
 * @method void removeTranslation(Document $document)
 * @method int getTranslationSourceId(Document $document)
 * @method void removeTranslationLink(Document $document, Document $targetDocument)
 */
class Service extends Model\Element\Service
{
    /**
     * @internal
     */
    protected ?Model\User $_user;

    /**
     * @internal
     */
    protected array $_copyRecursiveIds = [];

    /**
     * @var Document[]
     */
    protected array $nearestPathCache;

    public function __construct(?Model\User $user = null)
    {
        $this->_user = $user;
    }

    /**
     * Renders a document outside of a view
     *
     * Parameter order was kept for BC (useLayout before query and options).
     */
    public static function render(Document\PageSnippet $document, array $attributes = [], bool $useLayout = false, array $query = [], array $options = []): string
    {
        $container = Pimcore::getContainer();

        $renderer = $container->get(DocumentRendererInterface::class);

        // keep useLayout compatibility
        $attributes['_useLayout'] = $useLayout;
        $content = $renderer->render($document, $attributes, $query, $options);

        return $content;
    }

    /**
     * @return Page|Document|null copied document
     *
     * @throws Exception
     */
    public function copyRecursive(Document $target, Document $source, bool $initial = true): Page|Document|null
    {
        // avoid recursion
        if ($initial) {
            $this->_copyRecursiveIds = [];
        }
        if (in_array($source->getId(), $this->_copyRecursiveIds)) {
            return null;
        }

        if ($source instanceof Document\PageSnippet) {
            $source->getEditables();
        }

        $source->getProperties();

        // triggers actions before document cloning
        $event = new DocumentEvent($source, [
            'target_element' => $target,
        ]);
        Pimcore::getEventDispatcher()->dispatch($event, DocumentEvents::PRE_COPY);
        $target = $event->getArgument('target_element');

        /** @var Document $new */
        $new = Element\Service::cloneMe($source);
        $new->setId(null);
        $new->setChildren(null);
        $new->setKey(Element\Service::getSafeCopyName($new->getKey(), $target));
        $new->setParentId($target->getId());
        $new->setUserOwner($this->_user ? $this->_user->getId() : 0);
        $new->setUserModification($this->_user ? $this->_user->getId() : 0);
        $new->setDao(null);
        $new->setLocked(null);
        $new->setCreationDate(time());
        if ($new instanceof Page) {
            $new->setPrettyUrl(null);
        }

        $new->save();

        // add to store
        $this->_copyRecursiveIds[] = $new->getId();

        foreach ($source->getChildren(true) as $child) {
            $this->copyRecursive($new, $child, false);
        }

        $this->updateChildren($target, $new);

        // triggers actions after the complete document cloning
        $event = new DocumentEvent($new, [
            'base_element' => $source, // the element used to make a copy
        ]);
        Pimcore::getEventDispatcher()->dispatch($event, DocumentEvents::POST_COPY);

        return $new;
    }

    /**
     * @throws ValidationException
     */
    public function copyAsChild(Document $target, Document $source, bool $enableInheritance = false, bool $resetIndex = false, ?string $language = null): Page|Document|PageSnippet
    {
        if ($source instanceof Document\PageSnippet) {
            $source->getEditables();
        }

        $source->getProperties();

        // triggers actions before document cloning
        $event = new DocumentEvent($source, [
            'target_element' => $target,
        ]);
        Pimcore::getEventDispatcher()->dispatch($event, DocumentEvents::PRE_COPY);
        $target = $event->getArgument('target_element');

        /**
         * @var Document $new
         */
        $new = Element\Service::cloneMe($source);
        $new->setId(null);
        $new->setChildren(null);
        $new->setKey(Element\Service::getSafeCopyName($new->getKey(), $target));
        $new->setParentId($target->getId());
        $new->setUserOwner($this->_user ? $this->_user->getId() : 0);
        $new->setUserModification($this->_user ? $this->_user->getId() : 0);
        $new->setDao(null);
        $new->setLocked(null);
        $new->setCreationDate(time());

        if ($resetIndex) {
            // this needs to be after $new->setParentId($target->getId()); -> dependency!
            $new->setIndex($new->getDao()->getNextIndex());
        }

        if ($new instanceof Page) {
            $new->setPrettyUrl(null);
        }

        if ($enableInheritance && ($new instanceof Document\PageSnippet) && $new->supportsContentMain()) {
            $new->setEditables([]);
            $new->setMissingRequiredEditable(false);
            $new->setContentMainDocumentId($source->getId(), true);
        }

        if ($language) {
            $new->setProperty('language', 'text', $language, false, true);
        }

        $new->save();

        $this->updateChildren($target, $new);

        //link translated document
        if ($language) {
            $this->addTranslation($source, $new, $language);
        }

        // triggers actions after the complete document cloning
        $event = new DocumentEvent($new, [
            'base_element' => $source, // the element used to make a copy
        ]);
        Pimcore::getEventDispatcher()->dispatch($event, DocumentEvents::POST_COPY);

        return $new;
    }

    /**
     *
     *
     * @throws ValidationException
     */
    public function copyContents(Document $target, Document $source): Link|Page|Document|PageSnippet
    {
        // check if the type is the same
        if (get_class($source) != get_class($target)) {
            throw new Exception('Source and target have to be the same type');
        }

        // triggers actions before document cloning
        $event = new DocumentEvent($source, [
            'target_element' => $target,
        ]);
        Pimcore::getEventDispatcher()->dispatch($event, DocumentEvents::PRE_COPY);
        $target = $event->getArgument('target_element');

        if ($source instanceof Document\PageSnippet) {
            /** @var PageSnippet $target */
            $target->setEditables($source->getEditables());

            $target->setTemplate($source->getTemplate());
            $target->setController($source->getController());

            if ($source instanceof Document\Page) {
                /** @var Page $target */
                $target->setTitle($source->getTitle());
                $target->setDescription($source->getDescription());
            }
        } elseif ($source instanceof Document\Link) {
            /** @var Link $target */
            $target->setInternalType($source->getInternalType());
            $target->setInternal($source->getInternal());
            $target->setDirect($source->getDirect());
            $target->setLinktype($source->getLinktype());
        }

        $target->setUserModification($this->_user ? $this->_user->getId() : 0);
        $target->setProperties(self::cloneProperties($source->getProperties()));
        $target->save();

        return $target;
    }

    /**
     * @internal
     */
    public static function gridDocumentData(Document $document): array
    {
        $data = Element\Service::gridElementData($document);

        if ($document instanceof Document\Page) {
            $data['title'] = $document->getTitle();
            $data['description'] = $document->getDescription();
        } else {
            $data['title'] = '';
            $data['description'] = '';
            $data['name'] = '';
        }

        return $data;
    }

    /**
     * @internal
     */
    public static function loadAllDocumentFields(Document $doc): Document
    {
        $doc->getProperties();

        if ($doc instanceof Document\PageSnippet) {
            foreach ($doc->getEditables() as $name => $data) {
                if ($data instanceof LazyLoadingInterface) {
                    $data->load();
                }
            }
        }

        return $doc;
    }

    public static function pathExists(string $path, ?string $type = null): bool
    {
        if (!$path) {
            return false;
        }

        $path = Element\Service::correctPath($path);

        try {
            $document = new Document();
            // validate path
            if (self::isValidPath($path, 'document')) {
                try {
                    Element\Service::getByPathWithNfcFallback(
                        fn (string $candidate) => $document->getDao()->getByExactPath($candidate),
                        $path
                    );
                } catch (Model\Exception\NotFoundException) {
                    // none of the exact-path candidates matched - fall back to a pretty URL
                    // match against the original requested path only, same as getByPath()
                    $document->getDao()->getByPrettyUrl($path);
                }

                return true;
            }
        } catch (Exception $e) {
        }

        return false;
    }

    public static function isValidType(string $type): bool
    {
        return in_array($type, Document::getTypes());
    }

    /**
     * Rewrites id from source to target, $rewriteConfig contains
     * array(
     *  "document" => array(
     *      SOURCE_ID => TARGET_ID,
     *      SOURCE_ID => TARGET_ID
     *  ),
     *  "object" => array(...),
     *  "asset" => array(...)
     * )
     *
     * @internal
     */
    public static function rewriteIds(Document $document, array $rewriteConfig, array $params = []): Document|PageSnippet
    {
        // rewriting elements only for snippets and pages
        if ($document instanceof Document\PageSnippet) {
            if (array_key_exists('enableInheritance', $params) && $params['enableInheritance']) {
                $editables = $document->getEditables();
                $changedEditables = [];
                $contentMain = $document->getContentMainDocument();
                if ($contentMain instanceof Document\PageSnippet) {
                    $contentMainEditables = $contentMain->getEditables();
                    foreach ($contentMainEditables as $contentMainEditable) {
                        if ($contentMainEditable instanceof IdRewriterInterface) {
                            $editable = clone $contentMainEditable;
                            $editable->rewriteIds($rewriteConfig);

                            if (Serialize::serialize($editable) != Serialize::serialize($contentMainEditable)) {
                                $changedEditables[] = $editable;
                            }
                        }
                    }
                }

                if (count($changedEditables) > 0) {
                    $editables = $changedEditables;
                }
            } else {
                $editables = $document->getEditables();
                foreach ($editables as &$editable) {
                    if ($editable instanceof IdRewriterInterface) {
                        $editable->rewriteIds($rewriteConfig);
                    }
                }

                // a copied document inheriting from a copied document has to inherit from the copy;
                // a copy inheriting from its own source is mapped to itself and keeps its source
                $contentMainId = $document->getContentMainDocumentId();
                $newContentMainId = $contentMainId ? ($rewriteConfig['document'][$contentMainId] ?? null) : null;
                if ($newContentMainId && self::canInheritFrom($document, (int) $newContentMainId)) {
                    $document->setContentMainDocumentId($newContentMainId);
                }
            }

            $document->setEditables($editables);
        } elseif ($document instanceof Document\Hardlink) {
            if (array_key_exists('document', $rewriteConfig) && $document->getSourceId() && array_key_exists((int) $document->getSourceId(), $rewriteConfig['document'])) {
                $document->setSourceId($rewriteConfig['document'][(int) $document->getSourceId()]);
            }
        } elseif ($document instanceof Document\Link) {
            if (array_key_exists('document', $rewriteConfig) && $document->getLinktype() == 'internal' && $document->getInternalType() == 'document' && array_key_exists((int) $document->getInternal(), $rewriteConfig['document'])) {
                $document->setInternal($rewriteConfig['document'][(int) $document->getInternal()]);
            }
        }

        // rewriting properties
        $properties = $document->getProperties();
        foreach ($properties as &$property) {
            $property->rewriteIds($rewriteConfig);
        }
        $document->setProperties($properties);

        return $document;
    }

    /**
     * The document has to support a content main document, and the new one has to be a page or
     * snippet whose own chain of content main documents does not lead back to the document.
     */
    private static function canInheritFrom(Document\PageSnippet $document, int $contentMainId): bool
    {
        if (!$document->supportsContentMain()) {
            return false;
        }

        $contentMain = Document\PageSnippet::getById($contentMainId);
        if (!$contentMain instanceof Document\PageSnippet) {
            return false;
        }

        // the chain must neither reach the document nor loop in itself
        $visitedIds = [$document->getId() => true];
        while ($contentMain instanceof Document\PageSnippet) {
            if (isset($visitedIds[$contentMain->getId()])) {
                return false;
            }
            $visitedIds[$contentMain->getId()] = true;
            $contentMain = $contentMain->getContentMainDocument();
        }

        return true;
    }

    /**
     * @internal
     */
    public static function getByUrl(string $url): ?Document
    {
        $urlParts = parse_url($url);
        $document = null;

        if ($urlParts['path']) {
            $document = Document::getByPath($urlParts['path']);

            // search for a page in a site
            if (!$document && isset($urlParts['host'])) {
                $sitesList = new Model\Site\Listing();
                $sitesObjects = $sitesList->load();

                foreach ($sitesObjects as $site) {
                    if ($site->getRootDocument() && (in_array($urlParts['host'], $site->getDomains()) || $site->getMainDomain() == $urlParts['host'])) {
                        if ($document = Document::getByPath($site->getRootDocument() . $urlParts['path'])) {
                            break;
                        }
                    }
                }
            }
        }

        return $document;
    }

    public static function getUniqueKey(ElementInterface $element, int $nr = 0): string
    {
        $list = new Listing();
        $list->setUnpublished(true);
        $key = Element\Service::getValidKey($element->getKey(), 'document');
        if (!$key) {
            throw new Exception('No item key set.');
        }
        if ($nr) {
            $key = $key . '_' . $nr;
        }

        $parent = $element->getParent();
        if (!$parent) {
            throw new Exception('You have to set a parent document to determine a unique Key');
        }

        if (!$element->getId()) {
            $list->setCondition('parentId = ? AND `key` = ? ', [$parent->getId(), $key]);
        } else {
            $list->setCondition('parentId = ? AND `key` = ? AND id != ? ', [$parent->getId(), $key, $element->getId()]);
        }
        $check = $list->loadIdList();
        if (!empty($check)) {
            $nr++;
            $key = self::getUniqueKey($element, $nr);
        }

        return $key;
    }

    /**
     * Get the nearest document by path. Used to match nearest document for a static route.
     *
     * @internal
     */
    public function getNearestDocumentByPath(string|Request $path, bool $ignoreHardlinks = false, array $types = []): ?Document
    {
        if ($path instanceof Request) {
            $path = urldecode($path->getPathInfo());
        }

        $cacheKey = $ignoreHardlinks . implode('-', $types);
        $document = null;

        if (isset($this->nearestPathCache[$cacheKey])) {
            $document = $this->nearestPathCache[$cacheKey];
        } else {
            $paths = ['/'];
            $tmpPaths = [];

            $pathParts = explode('/', $path);
            foreach ($pathParts as $pathPart) {
                $tmpPaths[] = $pathPart;

                $t = implode('/', $tmpPaths);
                $paths[] = $t;
            }

            $paths = array_reverse($paths);
            foreach ($paths as $p) {
                if ($document = Document::getByPath($p)) {
                    if (empty($types) || in_array($document->getType(), $types)) {
                        $document = $this->nearestPathCache[$cacheKey] = $document;

                        break;
                    }
                } elseif (Model\Site::isSiteRequest()) {
                    // also check for a pretty url in a site
                    $site = Model\Site::getCurrentSite();

                    // undo the changed made by the site detection in self::match()
                    $originalPath = preg_replace('@^' . $site->getRootPath() . '@', '', $p);

                    $sitePrettyDocId = $this->getDao()->getDocumentIdByPrettyUrlInSite($site, $originalPath);
                    if ($sitePrettyDocId) {
                        if ($sitePrettyDoc = Document::getById($sitePrettyDocId)) {
                            $document = $this->nearestPathCache[$cacheKey] = $sitePrettyDoc;

                            break;
                        }
                    }
                }
            }
        }

        if ($document) {
            if (!$ignoreHardlinks) {
                if ($document instanceof Document\Hardlink) {
                    if ($hardLinkedDocument = Document\Hardlink\Service::getNearestChildByPath($document, $path)) {
                        $document = $hardLinkedDocument;
                    } else {
                        $document = Document\Hardlink\Service::wrap($document);
                    }
                }
            }

            return $document;
        }

        return null;
    }

    /**
     * Returns the base URL Gotenberg's Chromium loads page previews from. It is resolved from the
     * operator configuration only (documents.preview_url_prefix, then the main domain of the system
     * settings), never from the current request, whose Host header is client-controlled.
     * Returns an empty string when neither is configured.
     *
     * @internal
     */
    public static function getPagePreviewHostUrl(): string
    {
        $previewUrlPrefix = Config::getSystemConfiguration('documents')['preview_url_prefix'] ?? '';
        if (is_string($previewUrlPrefix) && $previewUrlPrefix !== '') {
            return $previewUrlPrefix;
        }

        $domain = SystemSettingsConfig::get()['general']['domain'] ?? '';
        if (is_string($domain) && $domain !== '') {
            return 'https://' . $domain;
        }

        return '';
    }

    /**
     * The origin of the preview URL is never taken from a request: an explicit $hostUrl (CLI option) wins,
     * otherwise it is resolved by getPagePreviewHostUrl().
     *
     * @param Request|null $request Unused. Kept only so that the positions of the other parameters do not
     *                              change for callers; the request host must never select the preview origin.
     *
     * @throws Exception
     *
     * @internal
     */
    public static function generatePagePreview(int $id, ?Request $request = null, ?string $hostUrl = null): bool
    {
        $filesystem = new Filesystem();
        $doc = Document\Page::getById($id);
        if (!$doc) {
            return false;
        }
        if (!$hostUrl) {
            // resolved from the configuration only, never from the host of the current request
            $hostUrl = self::getPagePreviewHostUrl();
        }
        if ($hostUrl === '') {
            return false;
        }

        $url = $hostUrl . $doc->getRealFullPath();
        $tmpFile = PIMCORE_SYSTEM_TEMP_DIRECTORY . '/screenshot_tmp_' . $doc->getId() . '.png';
        $file = $doc->getPreviewImageFilesystemPath();

        if (HtmlToImage::convert($url, $tmpFile)) {
            $im = \Pimcore\Image::getInstance();
            if (!$im->load($tmpFile)) {
                unlink($tmpFile);

                return false;
            }
            $im->scaleByWidth(800);

            // Rendered into the temp root and published with rename() rather than saved
            // straight into the preview directory. That directory is shared and long-lived,
            // so mkdir() is a no-op that does not refresh its timestamps when it already
            // exists, and anything reaping stale empty directories under var/tmp -
            // housekeeping, systemd-tmpfiles, an operator - can remove it between mkdir()
            // and the write. A save into the vanished directory throws with Imagick and
            // silently produces no file with GD; rename() fails visibly instead, so the
            // directory is recreated and the move retried. The bound keeps a directory
            // that genuinely cannot be written from turning into a loop.
            //
            // The temp path is unique per invocation, not per document: concurrent preview
            // jobs for the same page would otherwise rename each other's render away (or
            // publish it) while the other is still between save() and rename().
            $previewTmpFile = File::getLocalTempFilePath('jpg');
            $im->save($previewTmpFile, 'jpeg', 85);
            unlink($tmpFile);

            $published = false;
            for ($attempt = 0; $attempt < 3 && !$published; $attempt++) {
                $filesystem->mkdir(dirname($file), 0775);
                $published = @rename($previewTmpFile, $file);
            }

            if (!$published) {
                @unlink($previewTmpFile);

                return false;
            }

            return true;
        }

        return false;
    }
}

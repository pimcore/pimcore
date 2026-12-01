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

use DOMElement;
use Pimcore;
use Pimcore\Model\DataObject;
use Pimcore\Model\DataObject\ClassDefinition\Data;
use Pimcore\Model\DataObject\ClassDefinition\Helper\WysiwygPersistingScope;
use Pimcore\Model\DataObject\Classificationstore\KeyFilter;
use Pimcore\Model\Element;
use Pimcore\Model\Element\StructuredValidationException;
use Pimcore\Model\Element\ValidationMessageKey;
use Pimcore\Normalizer\NormalizerInterface;
use Pimcore\Tool\DomCrawler;
use Pimcore\Tool\Text;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerInterface;

class Wysiwyg extends Data implements ResourcePersistenceAwareInterface, QueryResourcePersistenceAwareInterface, TypeDeclarationSupportInterface, EqualComparisonInterface, VarExporterInterface, NormalizerInterface, IdRewriterInterface, PreGetDataInterface, LayoutDefinitionEnrichmentInterface
{
    use DataObject\ClassDefinition\Data\Extension\Text;
    use DataObject\Traits\DataHeightTrait;
    use DataObject\Traits\DataWidthTrait;
    use DataObject\Traits\SimpleComparisonTrait;
    use DataObject\Traits\SimpleNormalizerTrait;

    private static HtmlSanitizerInterface $pimcoreWysiwygSanitizer;

    /**
     * @internal
     */
    public string $toolbarConfig = '';

    /**
     * @internal
     */
    public bool $excludeFromSearchIndex = false;

    /**
     * @internal
     *
     */
    public string|int $maxCharacters = 0;

    public function enrichLayoutDefinition(?DataObject\Concrete $object, array $context = []): static
    {
        $this->width = $this->getWidth() ?: '100%';

        return $this;
    }

    private static function getWysiwygSanitizer(): HtmlSanitizerInterface
    {
        return self::$pimcoreWysiwygSanitizer ??= Pimcore::getContainer()->get(Text::PIMCORE_WYSIWYG_SANITIZER_ID);
    }

    public function setToolbarConfig(string $toolbarConfig): void
    {
        $this->toolbarConfig = $toolbarConfig;
    }

    public function getToolbarConfig(): string
    {
        return $this->toolbarConfig;
    }

    public function isExcludeFromSearchIndex(): bool
    {
        return $this->excludeFromSearchIndex;
    }

    /**
     * @return $this
     */
    public function setExcludeFromSearchIndex(bool $excludeFromSearchIndex): static
    {
        $this->excludeFromSearchIndex = $excludeFromSearchIndex;

        return $this;
    }

    public function getMaxCharacters(): int|string
    {
        return $this->maxCharacters;
    }

    public function setMaxCharacters(int|string $maxCharacters): void
    {
        $this->maxCharacters = $maxCharacters;
    }

    /**
     *
     *
     * @see ResourcePersistenceAwareInterface::getDataForResource
     */
    public function getDataForResource(mixed $data, ?DataObject\Concrete $object = null, array $params = []): ?string
    {
        return $this->prepareDataForResource($data, $params, true);
    }

    /**
     * @param bool $isSave whether the value is about to be stored; then references to elements the current backend
     *                     user may not view are dropped
     */
    private function prepareDataForResource(mixed $data, array $params, bool $isSave): ?string
    {
        if (is_string($data) && ($params['sanitize'] ?? true)) {
            $data = self::getWysiwygSanitizer()->sanitizeFor('body', $data);
        }

        if ($isSave && is_string($data)) {
            $data = Text::removeReferencesNotViewableByCurrentUser($data);
        }

        return Text::wysiwygTextKeepingLinks($data, [
            'object' => $params['owner'] ?? null,
            'context' => $this,
            'language' => $params['language'] ?? null,
        ]);
    }

    /**
     *
     *
     * @see ResourcePersistenceAwareInterface::getDataFromResource
     */
    public function getDataFromResource(mixed $data, ?DataObject\Concrete $object = null, array $params = []): ?string
    {
        return Text::wysiwygTextKeepingLinks($data, [
            'object' => $params['owner'] ?? null,
            'context' => $this,
            'language' => $params['language'] ?? null,
        ]);
    }

    /**
     *
     *
     * @see QueryResourcePersistenceAwareInterface::getDataForQueryResource
     */
    public function getDataForQueryResource(mixed $data, ?DataObject\Concrete $object = null, array $params = []): ?string
    {
        $data = $this->getDataForResource($data, $object, array_merge($params, ['sanitize' => false]));

        if (null !== $data) {
            $data = strip_tags($data, '<a><img>');
            $data = str_replace("\r\n", ' ', $data);
            $data = str_replace("\n", ' ', $data);
            $data = str_replace("\r", ' ', $data);
            $data = str_replace("\t", '', $data);
            $data = preg_replace('#[ ]+#', ' ', $data);
        }

        return $data;
    }

    public function getDataForSearchIndex(DataObject\Localizedfield|DataObject\Fieldcollection\Data\AbstractData|DataObject\Objectbrick\Data\AbstractData|DataObject\Concrete $object, array $params = []): string
    {
        if ($this->isExcludeFromSearchIndex()) {
            return '';
        } else {
            return parent::getDataForSearchIndex($object, $params);
        }
    }

    /**
     *
     *
     * @see Data::getDataForEditmode
     *
     */
    public function getDataForEditmode(mixed $data, ?DataObject\Concrete $object = null, array $params = []): ?string
    {
        if (is_string($data)) {
            $data = self::sanitize($data);
        }

        return $this->prepareDataForResource($data, array_merge($params, ['sanitize' => false]), false);
    }

    /**
     * @see Data::getDataFromEditmode
     *
     */
    public function getDataFromEditmode(mixed $data, ?DataObject\Concrete $object = null, array $params = []): ?string
    {
        if ($data === '') {
            return null;
        }

        return $data;
    }

    public function resolveDependencies(mixed $data): array
    {
        return Text::getDependenciesOfWysiwygText($data);
    }

    public function getCacheTags(mixed $data, array $tags = []): array
    {
        return Text::getCacheTagsOfWysiwygText($data, $tags);
    }

    public function checkValidity(mixed $data, bool $omitMandatoryCheck = false, array $params = []): void
    {
        if (!$omitMandatoryCheck && $this->getMandatory() && empty($data)) {
            throw (new StructuredValidationException('Empty mandatory field [ '.$this->getName().' ]'))
                ->setTranslation(ValidationMessageKey::MANDATORY);
        }
        $dependencies = Text::getDependenciesOfWysiwygText($data);
        foreach ($dependencies as $key => $value) {
            $el = Element\Service::getElementById($value['type'], $value['id']);
            if (!$el) {
                throw new Element\ValidationException('Invalid dependency in wysiwyg text');
            }
        }
    }

    public function preGetData(mixed $container, array $params = []): ?string
    {
        $data = '';
        if ($container instanceof DataObject\Concrete) {
            $data = $container->getObjectVar($this->getName());
        } elseif ($container instanceof DataObject\Localizedfield || $container instanceof DataObject\Classificationstore || $container instanceof DataObject\Data\BlockElement) {
            $data = $params['data'];
        } elseif ($container instanceof DataObject\Fieldcollection\Data\AbstractData) {
            $data = $container->getObjectVar($this->getName());
        } elseif ($container instanceof DataObject\Objectbrick\Data\AbstractData) {
            $data = $container->getObjectVar($this->getName());
        }

        if (is_string($data)) {
            $data = self::sanitize($data);
        }

        $textParams = [
            'object' => $container,
            'context' => $this,
            'language' => $params['language'] ?? null,
        ];

        // the editor and the save keep links to unpublished elements, everywhere else (frontend, CLI) they are
        // reduced to their text
        if (Pimcore::inAdmin() || WysiwygPersistingScope::isActive()) {
            return Text::wysiwygTextKeepingLinks($data, $textParams);
        }

        return Text::wysiwygText($data, $textParams);
    }

    /** Generates a pretty version preview (similar to getVersionPreview) can be either html or
     * a image URL. See the https://github.com/pimcore/object-merger bundle documentation for details
     *
     *
     */
    public function getDiffVersionPreview(?string $data, ?DataObject\Concrete $object = null, array $params = []): array|string
    {
        if ($data) {
            $value = [];
            $value['html'] = self::sanitize($data);
            $value['type'] = 'html';

            return $value;
        } else {
            return '';
        }
    }

    public function rewriteIds(mixed $container, array $idMapping, array $params = []): mixed
    {
        $data = $this->getDataFromObjectParam($container, $params);

        if ($data) {
            $html = new DomCrawler($data);
            $es = $html->filter('a[pimcore_id], img[pimcore_id]');

            /** @var DOMElement $el */
            foreach ($es as $el) {
                if ($el->hasAttribute('href') || $el->hasAttribute('src')) {
                    $type = $el->getAttribute('pimcore_type');
                    $id = (int) $el->getAttribute('pimcore_id');

                    if ($idMapping[$type][$id] ?? false) {
                        $el->setAttribute('pimcore_id', strtr($el->getAttribute('pimcore_id'), $idMapping[$type]));
                    }
                }
            }

            $data = $html->html();

            $html->clear();
            unset($html);
        }

        return $data;
    }

    /**
     * Sanitizing on read must not depend on the value having gone through a regular save: a draft
     * version (saved via "version"/"autoSave") is serialized without passing
     * {@see getDataForResource()}, and values set via setters or imports may never be saved at all.
     * The read paths therefore sanitize the value themselves instead of relying on the persistence
     * path it took.
     *
     * A value stored by a regular save is sanitized again when it is read, so the sanitizer has to
     * return its own output unchanged. A project that replaces or decorates the
     * `pimcore.wysiwyg_sanitizer` service has to keep its output stable in the same way.
     */
    private static function sanitize(?string $text): ?string
    {
        if ($text === null) {
            return null;
        }

        return self::getWysiwygSanitizer()->sanitizeFor('body', $text);
    }

    public function isFilterable(): bool
    {
        return true;
    }

    public function getParameterTypeDeclaration(): ?string
    {
        return '?string';
    }

    public function getReturnTypeDeclaration(): ?string
    {
        return '?string';
    }

    public function getPhpdocInputType(): ?string
    {
        return 'string|null';
    }

    public function getPhpdocReturnType(): ?string
    {
        return 'string|null';
    }

    public function getColumnType(): string
    {
        return 'longtext';
    }

    public function getQueryColumnType(): string
    {
        return $this->getColumnType();
    }

    public function getFieldType(): string
    {
        return 'wysiwyg';
    }

    public function getClassificationStoreKeyFilter(): KeyFilter
    {
        return KeyFilter::FullText;
    }

    /**
     * @see Data::getVersionPreview
     */
    public function getVersionPreview(mixed $data, ?DataObject\Concrete $object = null, array $params = []): string
    {
        $sanitized = self::getWysiwygSanitizer()->sanitizeFor('body', (string) $data);

        return Text::wysiwygText($sanitized, array_merge($params, [
            'object' => $object,
            'context' => $this,
        ])) ?? '';
    }
}

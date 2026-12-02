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
use Pimcore\Logger;
use Pimcore\Model;
use Pimcore\Model\Asset;
use Pimcore\Model\Document;
use Pimcore\Model\Document\Editable\Link\AttributeSanitizer;
use Pimcore\Model\Element;

/**
 * @method \Pimcore\Model\Document\Link\Dao getDao()
 */
class Link extends Model\Document
{
    use Model\Element\Traits\ScheduledTasksTrait;

    /**
     * Contains the ID of the internal ID
     *
     * @internal
     *
     */
    protected ?int $internal = null;

    /**
     * Contains the type of the internal ID
     *
     * @internal
     *
     */
    protected ?string $internalType = null;

    /**
     * Contains object of linked Document|Asset|DataObject
     *
     * @internal
     *
     */
    protected Model\Element\ElementInterface|Model\Element\ElementDescriptor|null $object = null;

    /**
     * Contains the direct link as plain text
     *
     * @internal
     */
    protected string $direct = '';

    /**
     * Type of the link (internal/direct)
     *
     * @internal
     */
    protected string $linktype = 'internal';

    protected string $type = 'link';

    /**
     * path of the link
     *
     * @internal
     */
    protected string $href = '';

    public function resolveDependencies(): array
    {
        $dependencies = parent::resolveDependencies();

        if ($this->getLinktype() === 'internal') {
            $element = $this->getElement();

            if ($element instanceof Document || $element instanceof Asset) {
                $key = $this->getInternalType() . '_' . $element->getId();

                $dependencies[$key] = [
                    'id' => $element->getId(),
                    'type' => $this->getInternalType(),
                ];
            }
        }

        return $dependencies;
    }

    public function getCacheTags(array $tags = []): array
    {
        $tags = parent::getCacheTags($tags);

        if ($this->getLinktype() === 'internal') {
            $element = $this->getElement();
            if ($element instanceof Document || $element instanceof Asset) {
                if ($element->getId() != $this->getId() && !array_key_exists($element->getCacheTag(), $tags)) {
                    $tags = $element->getCacheTags($tags);
                }
            }
        }

        return $tags;
    }

    /**
     * Returns the plain text path of the link
     *
     * A direct link whose URL is rejected by the active AttributeSanitizer policy
     * (e.g. javascript: under the strict policy) results in an empty string.
     */
    public function getHref(): string
    {
        $path = '';
        if ($this->getLinktype() === 'internal') {
            $element = $this->getElement();
            if ($element instanceof Document || $element instanceof Asset) {
                $path = $element->getFullPath();
            } else {
                if ($element instanceof Model\DataObject\Concrete) {
                    if ($linkGenerator = $element->getClass()->getLinkGenerator()) {
                        $path = $linkGenerator->generate(
                            $element,
                            [
                                'document' => $this,
                                'context' => $this,
                            ]
                        );
                    }
                }
            }
        } else {
            $direct = $this->getDirect();
            $path = AttributeSanitizer::getInstance()->isUrlAllowed($direct) ? $direct : '';
        }

        $this->href = $path;

        return $path;
    }

    /**
     * Returns the plain text path of the link needed for the editmode
     *
     */
    public function getRawHref(): string
    {
        $rawHref = '';
        if ($this->getLinktype() === 'internal') {
            $element = $this->getElement();
            if (
                $element instanceof Document ||
                $element instanceof Asset ||
                $element instanceof Model\DataObject\Concrete
            ) {
                $rawHref = $element->getFullPath();
            }
        } else {
            $rawHref = $this->getDirect();
        }

        return $rawHref;
    }

    /**
     * Returns the path of the link including the anchor and parameters
     *
     */
    public function getLink(): string
    {
        $path = $this->getHref();

        $parameters = $this->getProperty('navigation_parameters');
        if (is_string($parameters) && strlen($parameters) > 0) {
            $path .= '?' . str_replace('?', '', $parameters);
        }

        $anchor = $this->getProperty('navigation_anchor');
        if (is_string($anchor) && strlen($anchor) > 0) {
            $path .= '#' . str_replace('#', '', $anchor);
        }

        return $path;
    }

    /**
     * Returns the id of the internal document|asset which is linked
     *
     */
    public function getInternal(): ?int
    {
        return $this->internal;
    }

    /**
     * Returns the direct link (eg. http://www.pimcore.org/test)
     *
     */
    public function getDirect(): string
    {
        return $this->direct;
    }

    /**
     * Returns the type of the link (internal/direct)
     *
     */
    public function getLinktype(): string
    {
        return $this->linktype;
    }

    public function setInternal(?int $internal): static
    {
        // the loaded element belongs to the previous target
        $this->object = null;

        if (!empty($internal)) {
            $this->internal = $internal;
            $this->setObjectFromId();
        } else {
            $this->internal = null;
        }

        return $this;
    }

    public function setDirect(string $direct): static
    {
        $this->direct = $direct;

        return $this;
    }

    public function setLinktype(string $linktype): static
    {
        $this->linktype = $linktype;

        return $this;
    }

    public function getInternalType(): ?string
    {
        return $this->internalType;
    }

    public function setInternalType(?string $type): static
    {
        if ($type !== $this->internalType) {
            // reloaded by getElement() with the new type
            $this->object = null;
        }
        $this->internalType = $type;

        return $this;
    }

    public function getElement(): ?Model\Element\ElementInterface
    {
        if ($this->object instanceof Model\Element\ElementDescriptor) {
            $this->object = Element\Service::getElementById($this->object->getType(), $this->object->getId());
        }
        if ($this->object instanceof Model\Element\ElementInterface) {
            return $this->object;
        }
        if ($this->setObjectFromId()) {
            return $this->object;
        }

        return null;
    }

    public function setElement(?Model\Element\ElementInterface $element): static
    {
        $this->object = $element;

        return $this;
    }

    private function setObjectFromId(): ?Model\Element\ElementInterface
    {
        try {
            if ($this->internal) {
                if ($this->internalType == 'document') {
                    if ($this->getId() == $this->internal) {
                        throw new Exception('Prevented infinite redirection loop: attempted to linking "' . $this->getKey() . '" to itself. ');
                    }
                    $this->object = Document::getById($this->internal);
                } elseif ($this->internalType == 'asset') {
                    $this->object = Asset::getById($this->internal);
                } elseif ($this->internalType == 'object') {
                    $this->object = Model\DataObject\Concrete::getById($this->internal);
                }
            }
        } catch (Exception $e) {
            Logger::warn((string) $e);
            $this->internalType = '';
            $this->internal = null;
            $this->object = null;
        }

        return $this->object;
    }

    /**
     * returns the ready-use html for this link
     *
     * Whether a link with a script-executing URL scheme (javascript:, vbscript:, most data: URIs) is
     * rendered with an empty href depends on the active
     * \Pimcore\Model\Document\Editable\Link\AttributeSanitizer policy
     * ("pimcore.documents.editables.link_sanitizer.strict") - see that class.
     */
    public function getHtml(): string
    {
        $attributes = [
            'class',
            'target',
            'title',
            'accesskey',
            'tabindex',
            'rel' => 'relation',
        ];

        $link = $this->getLink();
        $link .= $this->getProperty('navigation_parameters') . $this->getProperty('navigation_anchor');

        // escaping keeps the value inside the href attribute, but it does not make the URL itself
        // safe - a "direct" link is editor-controlled, so its scheme is subject to the same policy
        // as the Link editable
        if (!AttributeSanitizer::getInstance()->isUrlAllowed($link)) {
            $link = '';
        }

        $attribs = [];
        foreach ($attributes as $key => $name) {
            $key = is_numeric($key) ? $name : $key;
            $value = $this->getProperty('navigation_' . $name);
            if ($value) {
                $attribs[] = $key . '="' . self::escapeDoubleQuotes((string) $value) . '"';
            }
        }

        return '<a href="' . self::escapeDoubleQuotes($link) . '" ' . implode(' ', $attribs) . '>' . htmlspecialchars($this->getProperty('navigation_name')) . '</a>';
    }

    /**
     * Escapes only the character that can end a double-quoted attribute value, so the value cannot
     * break out of its attribute while every input that was safe before renders byte-identically.
     */
    private static function escapeDoubleQuotes(string $value): string
    {
        return str_replace('"', '&quot;', $value);
    }

    protected function update(array $params = []): void
    {
        parent::update($params);

        $this->saveScheduledTasks();
    }

    public function __sleep(): array
    {
        $finalVars = [];
        $parentVars = parent::__sleep();

        $blockedVars = ['object'];

        foreach ($parentVars as $key) {
            if (!in_array($key, $blockedVars)) {
                $finalVars[] = $key;
            }
        }

        return $finalVars;
    }
}

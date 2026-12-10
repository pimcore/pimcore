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

use Symfony\Contracts\Service\ResetInterface;

/**
 * Resolves the label one option of a select or multiselect key is shown under.
 *
 * The language chain is {@see LanguageChainResolver}'s, shared with {@see LabelResolver}, and the
 * walk ends at null rather than at a stored column: an option has none, and its authored label is
 * a render-time fallback the caller already holds.
 *
 * The rows are held per request, keyed by (keyId, language) and carrying the whole option list of
 * that key, because a caller renders a key's options together: one statement answers every option
 * of every key it was warmed with. The memo is cleared at the request and messenger-message
 * boundary via the kernel.reset tag, and on a write by {@see OptionLabel\Dao}.
 *
 * @internal
 */
final class OptionLabelResolver implements OptionLabelResolverInterface, ResetInterface
{
    /**
     * @var array<int, array<string, array<string, string|null>>> key id => language => option value => label
     */
    private array $labels = [];

    public function __construct(private readonly LanguageChainResolver $languageChainResolver)
    {
    }

    /**
     * @param int[] $keyIds
     */
    public function preload(array $keyIds, string $language): void
    {
        $this->loadChain($keyIds, $this->languageChainResolver->get($language));
    }

    public function getLabel(int $keyId, string $optionValue, string $language): ?string
    {
        return $this->resolveLabel($keyId, $optionValue, $language)->getValue();
    }

    public function resolveLabel(int $keyId, string $optionValue, string $language): ResolvedLabel
    {
        $languages = $this->languageChainResolver->get($language);
        $this->loadChain([$keyId], $languages);

        foreach ($languages as $chainLanguage) {
            $label = $this->labels[$keyId][$chainLanguage][$optionValue] ?? null;

            if ($label !== null && $label !== '') {
                return ResolvedLabel::fromLabelRow($label);
            }
        }

        return ResolvedLabel::none();
    }

    /**
     * Drops the memo of one key, for the code that has just written one of its option labels.
     */
    public function invalidate(int $keyId): void
    {
        unset($this->labels[$keyId]);
    }

    public function reset(): void
    {
        $this->labels = [];
    }

    /**
     * Reads every (key, language) pair of the chain that is not held yet with one statement. A key
     * with no row for a language is held as an empty list, so it is not looked up again.
     *
     * @param int[] $keyIds
     * @param string[] $languages
     */
    private function loadChain(array $keyIds, array $languages): void
    {
        $missing = [];

        foreach (array_unique($keyIds) as $keyId) {
            foreach ($languages as $chainLanguage) {
                if (!array_key_exists($chainLanguage, $this->labels[$keyId] ?? [])) {
                    $missing[] = $keyId;

                    break;
                }
            }
        }

        if ($missing === []) {
            return;
        }

        $list = new OptionLabel\Listing();
        $list->setCondition(
            '`keyId` IN (' . implode(',', array_fill(0, count($missing), '?')) . ')'
            . ' AND `language` IN (' . implode(',', array_fill(0, count($languages), '?')) . ')',
            [...$missing, ...$languages]
        );

        // held only once the load succeeded, so a failed read is not remembered as an empty list
        $loaded = $list->load();

        foreach ($missing as $keyId) {
            foreach ($languages as $chainLanguage) {
                $this->labels[$keyId][$chainLanguage] ??= [];
            }
        }

        foreach ($loaded as $optionLabel) {
            $this->labels[$optionLabel->getKeyId()][$optionLabel->getLanguage()][$optionLabel->getOptionValue()]
                = $optionLabel->getLabel();
        }
    }
}

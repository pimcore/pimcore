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

use Pimcore\Tool;
use Symfony\Contracts\Service\ResetInterface;

/**
 * The languages a classification store label lookup tries, in order: the requested language, the
 * languages it falls back to transitively, and last the installation default language.
 *
 * Shared by {@see LabelResolver} and {@see OptionLabelResolver} - the two read different tables but
 * walk the same chain, and a chain that differed between them would label a key in one language and
 * its options in another.
 *
 * @internal
 */
final class LanguageChainResolver implements ResetInterface
{
    /**
     * @var array<string, list<string>> language => resolved fallback chain
     *
     * The chain is a pure function of the language and the system settings, neither of which
     * changes within a request, but it was rebuilt per lookup: `Tool::getFallbackLanguagesFor()`
     * and `Tool::getDefaultLanguage()` both read `settings_store`. Measured on an object layout
     * carrying 600 classification store values: 1,266 `SELECT * FROM settings_store WHERE
     * id = 'system_settings'` in one request.
     */
    private array $chains = [];

    /**
     * @return string[]
     */
    public function get(string $language): array
    {
        return $this->chains[$language] ??= $this->build($language);
    }

    public function reset(): void
    {
        $this->chains = [];
    }

    /**
     * The default language is the rung that answers the ordinary installation: fallback_languages
     * is empty until an operator fills it in, and without this step every such installation falls
     * through to the technical name.
     *
     * The chain doubles as the visited set, so a cycle among the configured fallbacks ends here
     * rather than looping.
     *
     * @return string[]
     */
    private function build(string $language): array
    {
        $chain = [];
        $pending = [$language];

        while ($pending !== []) {
            $current = array_shift($pending);
            if (in_array($current, $chain, true)) {
                continue;
            }

            $chain[] = $current;
            // breadth first, like the fallback walk of Classificationstore::getFallbackValue()
            foreach (Tool::getFallbackLanguagesFor($current) as $fallbackLanguage) {
                $pending[] = $fallbackLanguage;
            }
        }

        $defaultLanguage = Tool::getDefaultLanguage();
        if ($defaultLanguage !== null && !in_array($defaultLanguage, $chain, true)) {
            $chain[] = $defaultLanguage;
        }

        return $chain;
    }
}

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

namespace Pimcore\Tests\Unit\Translation;

use Pimcore;
use Pimcore\Cache\RuntimeCache;
use Pimcore\Db;
use Pimcore\Model\Translation;
use Pimcore\Tests\Support\Test\TestCase;
use Pimcore\Tool;
use Pimcore\Translation\Translator;
use ReflectionObject;
use ReflectionProperty;
use Symfony\Component\Translation\Loader\ArrayLoader;
use Symfony\Component\Translation\MessageCatalogueInterface;
use Symfony\Component\Translation\Translator as SymfonyTranslator;
use Symfony\Contracts\Translation\TranslatorInterface;

class TranslatorTest extends TestCase
{
    protected Translator $translator;

    /**
     * ['locale' => 'fallback']
     *
     */
    protected array $locales = [
        'en' => '',
        'de' => 'en',
        'de_AT' => 'de',
        'fr' => '',
    ];

    protected array $translations = [
        'en' => [
            'simple_key' => 'EN Text',
            'fallback_key' => 'EN Fallback',
            'Text As Key' => 'EN Text',
            'text_params' => 'Text with %Param1% and %Param2%',
            'indexed_params' => 'Action "%3$s" on %1$s (ID %2$s) in 2026',
            'mixed_params' => 'Action %s on %name% in 2026',
            'count_key' => '%count% Count',
            'count_key_190' => 'This is a translated text generated from translator service, using count parameter to be replaced from passed parameters and having %count% characters to test text greater than 190 characters.',
            'count_plural_1' => '1 Item',
            'count_plural_n' => '%count% Items',
            'case_key' => 'Lower Case Key',
            'CASE_KEY' => 'Upper Case Key',
            'fallback_to_EN' => 'EN',
            'fallback_to_DE' => 'wrong: EN DB',
            'fallback_to_YML_EN' => '',
            'fallback_to_YML_DE' => 'wrong: EN DB',
            'fallback_to_YML_AT' => '',
        ],
        'de' => [
            'simple_key' => 'DE Text',
            'fallback_key' => '',
            'fallback_to_EN' => '',
            'fallback_to_DE' => 'DE',
            'fallback_to_YML_EN' => '',
            'fallback_to_YML_DE' => '',
            'fallback_to_YML_AT' => '',
            'Text As Key' => '',
            'text_params' => '',
            'count_key' => '',
        ],
        'de_AT' => [
            'simple_key' => 'AT Text',
            'fallback_key' => '',
            'fallback_to_EN' => '',
            'fallback_to_DE' => '',
            'fallback_to_YML_EN' => '',
            'fallback_to_YML_DE' => '',
            'fallback_to_YML_AT' => '',
            'Text As Key' => '',
            'text_params' => '',
            'count_key' => '',
        ],
        'fr' => [
            'simple_key' => 'FR Text',
            'Text As Key' => '',
        ],
    ];

    protected function setUp(): void
    {
        parent::setUp();

        $this->translator = Pimcore::getContainer()->get(TranslatorInterface::class);

        // the first catalogue Symfony's translator has to build itself (instead of reading it from its cache
        // directory) applies the translation resources it was configured with, which discards every catalogue
        // loaded so far - while Pimcore's translator still considers them initialized and does not merge the
        // database translations again. Trigger that once, before the fixtures and the reset below, instead of
        // letting it happen in the middle of a test.
        $this->warmUpCatalogues();

        $this->addTranslations();

        // the translator is shared with everything that ran before this test (other suites included) and
        // builds a domain/locale catalogue only once - make sure it sees the fixtures written above and
        // nothing that was translated earlier in the run
        $this->resetTranslatorState();
    }

    private function warmUpCatalogues(): void
    {
        foreach (array_keys($this->locales) as $locale) {
            $this->translator->getCatalogue($locale);
        }
    }

    protected function tearDown(): void
    {
        $this->removeTranslations();
        $this->resetTranslatorState();
        parent::tearDown();
    }

    private function resetTranslatorState(): void
    {
        $this->translator->resetCache();

        $symfonyTranslator = $this->findWrappedSymfonyTranslator($this->translator);
        if ($symfonyTranslator) {
            (new ReflectionProperty(SymfonyTranslator::class, 'catalogues'))->setValue($symfonyTranslator, []);
        }
    }

    /**
     * Pimcore's translator (and, in debug mode, Symfony's data collector) wrap the Symfony translator that
     * actually caches the catalogues; walk the "translator" properties down to it.
     */
    private function findWrappedSymfonyTranslator(object $translator): ?SymfonyTranslator
    {
        while (!$translator instanceof SymfonyTranslator) {
            $inner = null;
            for ($class = new ReflectionObject($translator); $class; $class = $class->getParentClass()) {
                if ($class->hasProperty('translator')) {
                    $inner = $class->getProperty('translator')->getValue($translator);

                    break;
                }
            }

            if (!is_object($inner)) {
                return null;
            }

            $translator = $inner;
        }

        return $translator;
    }

    private function addTranslations(): void
    {
        foreach ($this->locales as $locale => $fallback) {
            foreach ($this->translations[$locale] as $transKey => $trans) {
                $t = Translation::getByKey($transKey, Translation::DOMAIN_DEFAULT, true);
                $t->addTranslation($locale, $trans ?? '');
                $t->save();
            }
        }
    }

    private function removeTranslations(): void
    {
        foreach ($this->locales as $locale => $fallback) {
            foreach ($this->translations[$locale] as $transKey => $trans) {
                $t = Translation::getByKey($transKey);
                if ($t instanceof Translation) {
                    $t->delete();
                }
            }
        }
    }

    /**
     * Guards the condition resetTranslatorState() exists for: once a locale's catalogue has been built,
     * neither Translator::lazyInitialize() nor the wrapped Symfony translator pick up a translation saved
     * afterwards. The "de" part only passes when the Symfony catalogues are dropped as well: "de" has no
     * value of its own, so the first lookup stores the "en" fallback value in the "de" catalogue, and a
     * re-initialization alone keeps that copy instead of falling back to the new "en" value.
     */
    public function testResetMakesTranslationsSavedAfterCatalogueInitializationVisible(): void
    {
        $key = 'stale_catalogue_' . uniqid();

        // the test's own fixture, saved directly so that the translator never has to create the key
        $translation = new Translation();
        $translation->setDomain(Translation::DOMAIN_DEFAULT);
        $translation->setKey($key);
        foreach (Tool::getValidLanguages() as $language) {
            $translation->addTranslation($language, '');
        }
        $translation->addTranslation('en', 'Old EN');
        $translation->save();

        try {
            // prime the catalogues: "de" resolves through its "en" fallback and remembers the value
            $this->translator->setLocale('de');
            $this->assertSame('Old EN', $this->translator->trans($key));
            $this->translator->setLocale('en');
            $this->assertSame('Old EN', $this->translator->trans($key));

            $translation->addTranslation('en', 'New EN');
            $translation->save();

            // the already built catalogues do not see the saved value - this is the state an earlier test
            // leaves behind for this test class; if this assertion fails the translator no longer caches
            // stale entries and resetTranslatorState() can go
            $this->assertSame('Old EN', $this->translator->trans($key));
            $this->translator->setLocale('de');
            $this->assertSame('Old EN', $this->translator->trans($key));

            $this->resetTranslatorState();

            $this->assertSame('New EN', $this->translator->trans($key), 'saved "en" value not visible through the "de" fallback after reset');
            $this->translator->setLocale('en');
            $this->assertSame('New EN', $this->translator->trans($key), 'saved "en" value not visible after reset');
        } finally {
            $translation->delete();
        }
    }

    public function testTranslateSimpleText(): void
    {
        //Translate en
        $this->translator->setLocale('en');
        $this->assertEquals($this->translations['en']['simple_key'], $this->translator->trans('simple_key'));

        //Translate de
        $this->translator->setLocale('de');
        $this->assertEquals($this->translations['de']['simple_key'], $this->translator->trans('simple_key'));

        //Translate fr
        $this->translator->setLocale('fr');
        $this->assertEquals($this->translations['fr']['simple_key'], $this->translator->trans('simple_key'));

        //Returns Fallback("en") value
        $this->translator->setLocale('de');
        $this->assertEquals($this->translations['en']['fallback_key'], $this->translator->trans('fallback_key'));
    }

    public function testTranslateTextAsKey(): void
    {
        //Returns Translated value
        $this->translator->setLocale('en');
        $this->assertEquals($this->translations['en']['Text As Key'], $this->translator->trans('Text As Key'));

        //Returns Fallback("en") value
        $this->translator->setLocale('de');
        $this->assertEquals($this->translations['en']['simple_key'], $this->translator->trans('Text As Key'));

        //Returns Key value (no translation + no fallback)
        //        $this->translator->setLocale('fr');
        //        $this->assertEquals('Text As Key', $this->translator->trans('Text As Key'));
    }

    public function testTranslateTextWithParams(): void
    {
        //Returns Translated value with params value
        $this->translator->setLocale('en');
        $this->assertEquals(
            strtr($this->translations['en']['text_params'],
                [   '%Param1%' => 'First Parameter',
                    '%Param2%' => 'Second Parameter',
                ]
            ),
            $this->translator->trans('text_params',
                [   '%Param1%' => 'First Parameter',
                    '%Param2%' => 'Second Parameter',
                ]
            )
        );

        //Returns Fallback("en") value with params value
        $this->translator->setLocale('de');
        $this->assertEquals(
            strtr($this->translations['en']['text_params'],
                [   '%Param1%' => 'First Parameter',
                    '%Param2%' => 'Second Parameter',
                ]
            ),
            $this->translator->trans('text_params',
                [   '%Param1%' => 'First Parameter',
                    '%Param2%' => 'Second Parameter',
                ]
            )
        );
    }

    public function testTranslateTextWithIndexedParams(): void
    {
        $this->translator->setLocale('en');
        $this->assertEquals(
            'Action "Submit" on Product /a1 (ID 42) in 2026',
            $this->translator->trans('indexed_params', ['Product /a1', 42, 'Submit'])
        );
    }

    public function testTranslateTextWithIndexedAndNamedParams(): void
    {
        $this->translator->setLocale('en');
        $this->assertEquals(
            'Action Submit on Product /a1 in 2026',
            $this->translator->trans('mixed_params', ['Submit', '%name%' => 'Product /a1'])
        );
    }

    public function testTranslateWithCountParam(): void
    {
        $this->translator->setLocale('en');
        $this->assertEquals('2 Count', $this->translator->trans('count_key', ['%count%' => 2]));

        //fallback
        $this->translator->setLocale('de');
        $this->assertEquals('2 Count', $this->translator->trans('count_key', ['%count%' => 2]));
    }

    public function testTranslateLongerTextWithCountParam(): void
    {
        $this->translator->setLocale('en');
        $this->assertEquals(strtr($this->translations['en']['count_key_190'], ['%count%' => 192]), $this->translator->trans('count_key_190', ['%count%' => 192]));
    }

    public function testTranslatePluralizationWithCountParam(): void
    {
        $this->translator->setLocale('en');
        $this->assertEquals($this->translations['en']['count_plural_1'], $this->translator->trans('count_plural_1|count_plural_n', ['%count%' => 1]));
        $this->assertEquals(strtr($this->translations['en']['count_plural_n'], ['%count%' => 5]), $this->translator->trans('count_plural_1|count_plural_n', ['%count%' => 5]));
    }

    public function testTranslateCaseSensitive(): void
    {
        // Case sensitive
        $this->translator->setLocale('en');
        //Lower case key
        $this->assertEquals($this->translations['en']['case_key'], $this->translator->trans('case_key'));

        //Upper case key
        $this->assertEquals($this->translations['en']['CASE_KEY'], $this->translator->trans('CASE_KEY'));
    }

    public function testLoadingTranslationList(): void
    {
        $translations = new Translation\Listing();
        $translations->setDomain('messages');

        $translations = $translations->getTranslations();
        $this->assertCount(count($this->translations['en']), $translations);

        $translations = new Translation\Listing();
        $translations->setDomain('messages');
        $translations->addConditionParam('`key` like :key', ['key' => 'simple%']);

        $translations = $translations->getTranslations();
        $this->assertCount(1, $translations);

        //test: Filter by languages
        $translations = new Translation\Listing();
        $translations->setDomain('messages');
        $translations->setLanguages(['en', 'de']);

        $translations = $translations->getTranslations();
        $translationValues = $translations[0]->getTranslations();
        $this->assertArrayNotHasKey('fr', $translationValues);
    }

    public function testCacheGetsInvalidatedOnSave(): void
    {
        $translationsListing = new Translation\Listing();
        $translationsListing->setDomain('messages');
        $beforeAdd = $translationsListing->load();

        $translation = new Translation();
        $translation->setDomain('messages');
        $translation->setKey('test');
        $translation->setTranslations(['en' => 'test']);
        $translation->save();

        $afterAdd = $translationsListing->load();

        $this->assertCount(count($beforeAdd) + 1, $afterAdd);
    }

    public function testSanitizedTranslation(): void
    {
        $translation = new Translation();
        $key = 'sanitizerTest';
        $translation->setDomain('messages');
        $translation->setKey($key);
        $translation->setTranslations(['en' => '!@#$%^abc\'"<script>console.log("ops");</script> 测试&lt; edf &gt; "']);
        $translation->save();

        RuntimeCache::clear();

        $translation = Translation::getByKey($key);
        $getter = $translation->getTranslation('en');
        $this->assertEquals('!@#$%^abc\'" 测试< edf > "', html_entity_decode($getter), 'Asserting translation is properly sanitized');

        $db = Db::get();
        $dbValue = $db->fetchOne(
            sprintf(
                'SELECT `text` FROM translations_messages WHERE `key` = %s AND `language` = %s',
                $db->quote($key),
                $db->quote('en')
            )
        );
        $this->assertEquals('!@#$%^abc\'" 测试< edf > "', html_entity_decode($dbValue), 'Asserting translation is persisted as sanitized');
    }

    public function testDatabaseTranslationsSurviveDiscardedCatalogues(): void
    {
        $this->translator->setLocale('de');
        $this->assertEquals($this->translations['de']['simple_key'], $this->translator->trans('simple_key'));
        $this->translator->setLocale('fr');
        $this->assertEquals($this->translations['fr']['simple_key'], $this->translator->trans('simple_key'));

        // Symfony discards all loaded catalogues e.g. when a catalogue is built from scratch late in the request
        $this->translator->setFallbackLocales($this->translator->getFallbackLocales());

        $this->translator->setLocale('de');
        $this->assertEquals($this->translations['de']['simple_key'], $this->translator->trans('simple_key'));
        $this->translator->setLocale('en');
        $this->assertEquals($this->translations['en']['simple_key'], $this->translator->trans('simple_key'));
        $this->translator->setLocale('fr');
        $this->assertEquals($this->translations['fr']['simple_key'], $this->translator->trans('simple_key'));
    }

    public function testInitializedCatalogueDoesNotQueryTheDatabase(): void
    {
        $this->translator->setLocale('de');
        $this->assertEquals($this->translations['de']['simple_key'], $this->translator->trans('simple_key'));

        $db = Db::get();
        $selectsBefore = (int) $db->fetchAssociative("SHOW SESSION STATUS LIKE 'Com_select'")['Value'];

        for ($i = 0; $i < 10; $i++) {
            // the per-request memoization of Translation::isAValidDomain() does not survive e.g. Pimcore::collectGarbage()
            RuntimeCache::clear();
            $this->assertEquals($this->translations['de']['simple_key'], $this->translator->trans('simple_key'));
        }

        $selectsAfter = (int) $db->fetchAssociative("SHOW SESSION STATUS LIKE 'Com_select'")['Value'];
        $this->assertSame(0, $selectsAfter - $selectsBefore, 'trans() must not query the database once the catalogue is initialized');
    }

    public function testDatabaseTranslationsSurviveCatalogueDiscardedWhileInitializingFallback(): void
    {
        $symfonyTranslator = new class('de') extends SymfonyTranslator {
            private bool $discarded = false;

            public function getCatalogue(?string $locale = null): MessageCatalogueInterface
            {
                // the first time the fallback locale is built, Symfony throws away everything loaded so far
                if ('en' === $locale && !$this->discarded) {
                    $this->discarded = true;
                    $this->catalogues = [];
                }

                return parent::getCatalogue($locale);
            }
        };
        $symfonyTranslator->addLoader('array', new ArrayLoader());
        $symfonyTranslator->setFallbackLocales(['en']);
        $symfonyTranslator->addResource('array', ['static_key' => 'EN Static'], 'en');
        $symfonyTranslator->addResource('array', ['static_key' => 'DE Static'], 'de');

        $translator = new Translator($symfonyTranslator);

        $this->assertEquals($this->translations['de']['simple_key'], $translator->trans('simple_key', [], null, 'de'));
        $this->assertEquals($this->translations['en']['simple_key'], $translator->trans('simple_key', [], null, 'en'));
        $this->assertEquals('DE Static', $translator->trans('static_key', [], null, 'de'));
    }

    public function testFallbackBetweenYMLandDB(): void
    {
        $this->translator->setLocale('de_AT');
        $this->assertEquals('YML AT', $this->translator->trans('fallback_to_YML_AT'));

        //fallback to german translation when no de_AT is set
        $this->assertEquals('DE', $this->translator->trans('fallback_to_DE'));
        $this->assertEquals('YML DE', $this->translator->trans('fallback_to_YML_DE'));

        //fallback to english translation when no de_AT nor german is set
        $this->translator->setLocale('de_AT');
        $this->assertEquals('EN', $this->translator->trans('fallback_to_EN'));
        $this->assertEquals('YML EN', $this->translator->trans('fallback_to_YML_EN'));
    }
}

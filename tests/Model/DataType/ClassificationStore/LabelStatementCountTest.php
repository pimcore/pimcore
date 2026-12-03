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

namespace Pimcore\Tests\Model\DataType\ClassificationStore;

use Pimcore;
use Pimcore\Db;
use Pimcore\Model\DataObject\Classificationstore\KeyConfig;
use Pimcore\Model\DataObject\Classificationstore\Label\Dao as LabelDao;
use Pimcore\Model\DataObject\Classificationstore\LabelEntityType;
use Pimcore\Model\DataObject\Classificationstore\LabelResolver;
use Pimcore\Model\DataObject\Classificationstore\LanguageChainResolver;
use Pimcore\SystemSettingsConfig;
use Pimcore\Tests\Support\Helper\Pimcore as PimcoreModule;

/**
 * The labels of a whole set of entities are read in one batch, and a second resolution of the same
 * entity within the request reads nothing at all.
 *
 * @group model.datatype.classificationstore
 */
class LabelStatementCountTest extends AbstractBatchedRelationTest
{
    use LabelFixtureTrait;

    private const KEY_COUNT = 50;

    private const LANGUAGE = 'de';

    private const LANGUAGE_WITH_TRANSITIVE_FALLBACK = 'de_AT';

    /**
     * A language of the test installation that carries no label here, so that a chain ending in it
     * reaches nothing.
     */
    private const LANGUAGE_WITHOUT_LABELS = 'fr';

    /**
     * @var array<string, mixed>|null the settings as they were before a test rewrote them
     */
    private ?array $originalSystemSettings = null;

    protected function tearDown(): void
    {
        $this->restoreSystemSettings();

        Db::get()->executeStatement('DELETE FROM `' . LabelDao::TABLE_NAME_LABELS . '`');
        $this->resetRequestScopedMemos();

        parent::tearDown();
    }

    public function testResolvingManyKeysCostsOneStatementAndTheRepeatCostsNone(): void
    {
        $keys = $this->createLabelledKeys(self::LANGUAGE);

        $resolver = $this->labelResolver();
        $resolver->reset();

        $entityIds = array_map(static fn ($keyConfig): int => (int) $keyConfig->getId(), $keys);

        $this->startMeasurement();
        $resolver->preload(LabelEntityType::Key, $entityIds, self::LANGUAGE);
        foreach ($keys as $keyConfig) {
            $this->assertNotNull($resolver->getTitle($keyConfig, self::LANGUAGE));
        }

        $this->assertSame(
            1,
            $this->countReadStatements(),
            'resolving ' . self::KEY_COUNT . ' keys of one type and one language must cost one statement'
        );

        $this->startMeasurement();
        foreach ($keys as $keyConfig) {
            $this->assertNotNull($resolver->getTitle($keyConfig, self::LANGUAGE));
        }

        $this->assertSame(0, $this->countReadStatements(), 'a second resolution within the request reads nothing');
    }

    /**
     * `de_AT` falls back to `de`, which falls back to `en`, and the default language follows those:
     * the longer chain has to be folded into the one statement rather than read language by language.
     */
    public function testATransitiveLanguageChainStillCostsOneStatement(): void
    {
        $keys = $this->createLabelledKeys(self::LANGUAGE);

        $resolver = $this->labelResolver();
        $resolver->reset();

        $entityIds = array_map(static fn ($keyConfig): int => (int) $keyConfig->getId(), $keys);

        $this->startMeasurement();
        $resolver->preload(LabelEntityType::Key, $entityIds, self::LANGUAGE_WITH_TRANSITIVE_FALLBACK);
        foreach ($keys as $keyConfig) {
            $this->assertNotNull($resolver->getTitle($keyConfig, self::LANGUAGE_WITH_TRANSITIVE_FALLBACK));
        }

        $this->assertSame(
            1,
            $this->countReadStatements(),
            'the whole language chain of ' . self::KEY_COUNT . ' keys must cost one statement'
        );
    }

    /**
     * The language chain is a pure function of the language and the system settings, and `walk()`
     * asks for it BEFORE consulting the label memo - so without a memo of its own every resolved
     * key rebuilt it, and each rebuild reads the system settings. Measured on a Studio object
     * layout carrying 600 classification store values, before the system settings were themselves
     * memoised per request (#19706): 1,266 `SELECT * FROM settings_store` in one request.
     *
     * That memo is only safe because the request boundary drops it, and this pins both halves of
     * that: a fallback configuration changed mid-request is NOT picked up, and after the boundary
     * it IS. Stated as what the memo means rather than as the statements it saves - whether a
     * chain rebuild reaches the database at all depends on where the installation stores its
     * system settings, so a statement count measures the environment rather than this memo.
     *
     * The boundary is both resolvers together, because each carries its own `kernel.reset` tag:
     * the chain memo moved out of {@see LabelResolver} into {@see LanguageChainResolver} when the
     * option labels began sharing it, so `LabelResolver::reset()` alone no longer touches it.
     */
    public function testTheLanguageChainIsMemoisedPerRequestAndRebuiltAtTheRequestBoundary(): void
    {
        $keyConfig = $this->createKey('chain');
        $keyId = (int) $keyConfig->getId();

        // only `de` carries a label; `de_AT` reaches it through the configured fallback
        $this->writeLabel(LabelEntityType::Key, $keyId, self::LANGUAGE, 'Titel', null);

        $this->resetRequestScopedMemos();
        $resolver = $this->labelResolver();

        $this->assertTrue(
            $resolver->resolveTitle($keyConfig, self::LANGUAGE_WITH_TRANSITIVE_FALLBACK)->isFromLabelRow(),
            'the premise: the configured fallback of ' . self::LANGUAGE_WITH_TRANSITIVE_FALLBACK
            . ' reaches the stored ' . self::LANGUAGE . ' label'
        );

        // the fallback now leads to a language that carries no label at all
        $this->setFallbackLanguage(self::LANGUAGE_WITH_TRANSITIVE_FALLBACK, self::LANGUAGE_WITHOUT_LABELS);

        // only the label rows are re-read, so what answers below can only be the memoised chain
        $resolver->invalidate(LabelEntityType::Key, $keyId);

        $this->assertTrue(
            $resolver->resolveTitle($keyConfig, self::LANGUAGE_WITH_TRANSITIVE_FALLBACK)->isFromLabelRow(),
            'within the request the chain is answered from the memo, so the changed fallback is not seen yet'
        );

        $this->resetRequestScopedMemos();

        $this->assertFalse(
            $resolver->resolveTitle($keyConfig, self::LANGUAGE_WITH_TRANSITIVE_FALLBACK)->isFromLabelRow(),
            'after the request boundary the chain is rebuilt, so the changed fallback is picked up'
        );
    }

    /**
     * What the `kernel.reset` tag does at the request and messenger-message boundary: both memos
     * go, the labels and the language chains, each on its own service.
     */
    private function resetRequestScopedMemos(): void
    {
        $this->labelResolver()->reset();
        $this->grabService(LanguageChainResolver::class)->reset();
    }

    /**
     * Rewrites the fallback of one language, remembering the settings as they were so that
     * tearDown() can put them back - they are installation wide and the rest of the suite reads
     * them.
     */
    private function setFallbackLanguage(string $language, string $fallbackLanguage): void
    {
        $this->originalSystemSettings ??= SystemSettingsConfig::get();

        $settings = SystemSettingsConfig::get();
        $settings['general']['fallback_languages'][$language] = $fallbackLanguage;
        $this->systemSettingsConfig()->testSave($settings);
    }

    private function restoreSystemSettings(): void
    {
        if ($this->originalSystemSettings === null) {
            return;
        }

        $this->systemSettingsConfig()->testSave($this->originalSystemSettings);
        $this->originalSystemSettings = null;
    }

    private function systemSettingsConfig(): SystemSettingsConfig
    {
        return $this->grabService(SystemSettingsConfig::class);
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $serviceId
     *
     * @return T
     */
    private function grabService(string $serviceId): object
    {
        return $this->getModule('\\' . PimcoreModule::class)->grabService($serviceId);
    }

    /**
     * @return KeyConfig[]
     */
    private function createLabelledKeys(string $language): array
    {
        $keys = [];

        for ($index = 0; $index < self::KEY_COUNT; $index++) {
            $keyConfig = $this->createKey('label' . $index);
            $this->writeLabel(
                LabelEntityType::Key,
                (int) $keyConfig->getId(),
                $language,
                'Titel ' . $index,
                null
            );

            $keys[] = $keyConfig;
        }

        return $keys;
    }

    private function labelResolver(): LabelResolver
    {
        return Pimcore::getContainer()->get(LabelResolver::class);
    }
}

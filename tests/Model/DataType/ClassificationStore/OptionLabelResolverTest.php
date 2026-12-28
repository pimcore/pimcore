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

use Doctrine\DBAL\Schema\Schema;
use Pimcore;
use Pimcore\Bundle\CoreBundle\Migrations\Version20261201120000;
use Pimcore\Db;
use Pimcore\Model\DataObject\Classificationstore\KeyConfig;
use Pimcore\Model\DataObject\Classificationstore\LabelEntityType;
use Pimcore\Model\DataObject\Classificationstore\OptionLabel;
use Pimcore\Model\DataObject\Classificationstore\OptionLabel\Dao as OptionLabelDao;
use Pimcore\Model\DataObject\Classificationstore\OptionLabelResolver;
use Pimcore\Model\Exception\InvalidConfigException;
use Pimcore\Tests\Support\Test\ModelTestCase;
use Psr\Log\NullLogger;
use function array_map;

/**
 * The option-label chain. The test environment configures `de` to fall back to `en` and `de_AT` to
 * fall back to `de`, leaves `fr` without a fallback, and resolves the default language to `en`
 * (tests/Support/Resources/system_settings.json).
 *
 * @group model.classificationstore.label
 */
final class OptionLabelResolverTest extends ModelTestCase
{
    use LabelFixtureTrait;

    private const MIGRATION_SCRATCH_TABLE = 'cs_option_labels_scratch';

    /**
     * The widths of the two key columns, as the installer dump and the migration declare them.
     */
    private const OPTION_VALUE_MAX_LENGTH = 255;

    private const LANGUAGE_MAX_LENGTH = 16;

    private const LANGUAGE_DE = 'de';

    private const LANGUAGE_DE_AT = 'de_AT';

    private const LANGUAGE_EN = 'en';

    private const LANGUAGE_FR = 'fr';

    private const VALUE_ALLOY = 'alloy';

    private const VALUE_STEEL = 'steel';

    private const LABEL_DE = 'Alufelge';

    private const LABEL_EN = 'Alloy wheel';

    protected function tearDown(): void
    {
        $this->deleteLabelFixtures();
        Pimcore::getContainer()->get(OptionLabelResolver::class)->reset();

        parent::tearDown();
    }

    public function testTheRequestedLanguageAnswersBeforeItsFallback(): void
    {
        $keyId = $this->createKeyId();

        $this->writeOptionLabel($keyId, self::VALUE_ALLOY, self::LANGUAGE_EN, self::LABEL_EN);
        $this->assertSame(self::LABEL_EN, $this->resolver()->getLabel($keyId, self::VALUE_ALLOY, self::LANGUAGE_DE));

        $this->writeOptionLabel($keyId, self::VALUE_ALLOY, self::LANGUAGE_DE, self::LABEL_DE);
        $this->assertSame(self::LABEL_DE, $this->resolver()->getLabel($keyId, self::VALUE_ALLOY, self::LANGUAGE_DE));
    }

    /**
     * `de_AT` falls back to `de`, which falls back to `en`: a rung two steps away has to answer.
     */
    public function testTheChainWalksTheConfiguredFallbacksTransitively(): void
    {
        $keyId = $this->createKeyId();

        $this->writeOptionLabel($keyId, self::VALUE_ALLOY, self::LANGUAGE_EN, self::LABEL_EN);
        $this->assertSame(
            self::LABEL_EN,
            $this->resolver()->getLabel($keyId, self::VALUE_ALLOY, self::LANGUAGE_DE_AT)
        );

        $this->writeOptionLabel($keyId, self::VALUE_ALLOY, self::LANGUAGE_DE, self::LABEL_DE);
        $this->assertSame(
            self::LABEL_DE,
            $this->resolver()->getLabel($keyId, self::VALUE_ALLOY, self::LANGUAGE_DE_AT)
        );
    }

    /**
     * The ordinary installation: fallback_languages is empty until an operator fills it in, so the
     * default language is the only rung between the requested language and nothing.
     */
    public function testTheChainEndsAtTheDefaultLanguage(): void
    {
        $keyId = $this->createKeyId();

        $this->writeOptionLabel($keyId, self::VALUE_ALLOY, self::LANGUAGE_EN, self::LABEL_EN);

        $this->assertSame(
            self::LABEL_EN,
            $this->resolver()->getLabel($keyId, self::VALUE_ALLOY, self::LANGUAGE_FR)
        );
    }

    /**
     * An option has no stored column below the chain - its authored label lives in the key's
     * definition - so the walk ends at null rather than at a value the caller did not store.
     */
    public function testAnOptionWithNothingStoredResolvesToNull(): void
    {
        $keyId = $this->createKeyId();

        $this->writeOptionLabel($keyId, self::VALUE_ALLOY, self::LANGUAGE_DE, self::LABEL_DE);

        $resolved = $this->resolver()->resolveLabel($keyId, self::VALUE_STEEL, self::LANGUAGE_DE);

        $this->assertNull($resolved->getValue());
        $this->assertFalse($resolved->isFromLabelRow());
    }

    /**
     * The provenance a caller needs to tell a localized label from the authored one it would
     * otherwise render - the same question {@see ResolvedLabel::isFromLabelRow()} answers for a
     * title. The own-column state is unreachable here, because an option has no column.
     */
    public function testAStoredLabelIsReportedAsComingFromALabelRow(): void
    {
        $keyId = $this->createKeyId();

        $this->writeOptionLabel($keyId, self::VALUE_ALLOY, self::LANGUAGE_DE, self::LABEL_DE);

        $resolved = $this->resolver()->resolveLabel($keyId, self::VALUE_ALLOY, self::LANGUAGE_DE);

        $this->assertSame(self::LABEL_DE, $resolved->getValue());
        $this->assertTrue($resolved->isFromLabelRow());
    }

    /**
     * An emptied label is absent, so the chain continues past it rather than rendering a blank
     * option.
     */
    public function testAnEmptyStoredLabelCountsAsAbsent(): void
    {
        $keyId = $this->createKeyId();

        $this->writeOptionLabel($keyId, self::VALUE_ALLOY, self::LANGUAGE_EN, self::LABEL_EN);
        $this->writeOptionLabel($keyId, self::VALUE_ALLOY, self::LANGUAGE_DE, '');

        $this->assertSame(self::LABEL_EN, $this->resolver()->getLabel($keyId, self::VALUE_ALLOY, self::LANGUAGE_DE));
    }

    /**
     * The values of one option list are told apart exactly, as the option subset tells them apart:
     * under a case-insensitive collation one row would answer for both spellings and the two would
     * collide under the primary key.
     */
    public function testOptionValuesAreComparedExactly(): void
    {
        $keyId = $this->createKeyId();

        $this->writeOptionLabel($keyId, self::VALUE_ALLOY, self::LANGUAGE_DE, self::LABEL_DE);
        $this->writeOptionLabel($keyId, 'Alloy', self::LANGUAGE_DE, 'Zweite Felge');

        $this->assertSame(self::LABEL_DE, $this->resolver()->getLabel($keyId, self::VALUE_ALLOY, self::LANGUAGE_DE));
        $this->assertSame('Zweite Felge', $this->resolver()->getLabel($keyId, 'Alloy', self::LANGUAGE_DE));
        $this->assertSame(2, $this->countOptionLabels($keyId));
    }

    /**
     * The memo is per request, so a label written after one was resolved has to be seen - the DAO
     * invalidates the key it wrote.
     */
    public function testAWrittenLabelInvalidatesWhatWasAlreadyResolved(): void
    {
        $keyId = $this->createKeyId();

        $this->assertNull($this->resolver()->getLabel($keyId, self::VALUE_ALLOY, self::LANGUAGE_DE));

        $this->writeOptionLabel($keyId, self::VALUE_ALLOY, self::LANGUAGE_DE, self::LABEL_DE);

        $this->assertSame(self::LABEL_DE, $this->resolver()->getLabel($keyId, self::VALUE_ALLOY, self::LANGUAGE_DE));
    }

    /**
     * One call warms a whole set of keys for the whole chain. Proven by emptying the table behind
     * the resolver's back - straight through the connection, so the DAO invalidates nothing - and
     * asking again: an answer can then only have come from what the preload held.
     */
    public function testPreloadWarmsEverySetKeyForTheWholeChain(): void
    {
        $storeId = $this->createStore()->getId();
        $first = $this->createKeyId($storeId);
        $second = $this->createKeyId($storeId);

        $this->writeOptionLabel($first, self::VALUE_ALLOY, self::LANGUAGE_DE, self::LABEL_DE);
        $this->writeOptionLabel($second, self::VALUE_STEEL, self::LANGUAGE_EN, self::LABEL_EN);

        $resolver = $this->resolver();
        $resolver->reset();
        $resolver->preload([$first, $second], self::LANGUAGE_DE);

        Db::get()->executeStatement('DELETE FROM `' . OptionLabelDao::TABLE_NAME_OPTION_LABELS . '`');

        $this->assertSame(self::LABEL_DE, $resolver->getLabel($first, self::VALUE_ALLOY, self::LANGUAGE_DE));
        $this->assertSame(
            self::LABEL_EN,
            $resolver->getLabel($second, self::VALUE_STEEL, self::LANGUAGE_DE),
            'the fallback rung is warmed with the requested language, not read separately'
        );
    }

    /**
     * `keyId` is a real foreign key, which the polymorphic entity address of the title table could
     * not be: the labels of a deleted key go with it rather than attaching to its successor.
     */
    public function testTheLabelsOfADeletedKeyGoWithIt(): void
    {
        $keyId = $this->createKeyId();

        $this->writeOptionLabel($keyId, self::VALUE_ALLOY, self::LANGUAGE_DE, self::LABEL_DE);
        $this->assertSame(1, $this->countOptionLabels($keyId));

        Db::get()->delete('classificationstore_keys', ['id' => $keyId]);

        $this->assertSame(0, $this->countOptionLabels($keyId));
    }

    /**
     * The rows go by themselves, through the foreign key - but the memo is request scoped and
     * nothing in a cascade reaches it, so a caller that rendered an option before the key was
     * deleted would keep being handed its label for the rest of the request.
     */
    public function testDeletingAKeyDropsWhatTheResolverHoldsForIt(): void
    {
        $key = $this->createEntity(LabelEntityType::Key);
        $keyId = (int) $key->getId();

        $this->writeOptionLabel($keyId, self::VALUE_ALLOY, self::LANGUAGE_DE, self::LABEL_DE);
        $this->assertSame(
            self::LABEL_DE,
            $this->resolver()->getLabel($keyId, self::VALUE_ALLOY, self::LANGUAGE_DE),
            'the premise: the label is resolved, and held, before the key is deleted'
        );

        $key->delete();

        $this->assertSame(0, $this->countOptionLabels($keyId));
        $this->assertNull(
            $this->resolver()->getLabel($keyId, self::VALUE_ALLOY, self::LANGUAGE_DE),
            'a label of a key that no longer exists must not keep being answered'
        );
    }

    /**
     * Strict SQL mode is off in the default connection, so a value the column cannot hold would be
     * truncated onto a neighbour's row rather than refused.
     */
    public function testAnOptionValueTooLongForTheColumnIsRefused(): void
    {
        $this->expectException(InvalidConfigException::class);

        (new OptionLabel())->setOptionValue(str_repeat('a', self::OPTION_VALUE_MAX_LENGTH + 1));
    }

    /**
     * The column is utf8mb4 VARCHAR(255), so its width is 255 CHARACTERS and a multibyte one
     * occupies exactly one of them. Counted in bytes the guard refuses values the column holds
     * perfectly well - an option value written in any non-latin script runs out at a third of the
     * width - so the measure has to be the column's own.
     */
    public function testTheOptionValueGuardCountsCharactersRatherThanBytes(): void
    {
        $keyId = $this->createKeyId();
        $widestValue = str_repeat('ä', self::OPTION_VALUE_MAX_LENGTH);

        $this->assertSame(
            2 * self::OPTION_VALUE_MAX_LENGTH,
            strlen($widestValue),
            'the premise: this value is twice as long in bytes as the column is wide in characters'
        );

        $this->writeOptionLabel($keyId, $widestValue, self::LANGUAGE_DE, self::LABEL_DE);

        $this->assertSame(
            self::LABEL_DE,
            $this->resolver()->getLabel($keyId, $widestValue, self::LANGUAGE_DE),
            'a truncated value would not be found again under the value the key declares'
        );

        $this->expectException(InvalidConfigException::class);
        (new OptionLabel())->setOptionValue(str_repeat('ä', self::OPTION_VALUE_MAX_LENGTH + 1));
    }

    /**
     * The same measure for the language, although no real locale tag is written in anything but
     * ASCII: the two guards sit next to each other and a reader finding one counting bytes and the
     * other characters has no way to tell which is the mistake.
     */
    public function testTheLanguageGuardCountsCharactersRatherThanBytes(): void
    {
        $optionLabel = new OptionLabel();

        $optionLabel->setLanguage(str_repeat('ü', self::LANGUAGE_MAX_LENGTH));
        $this->assertSame(self::LANGUAGE_MAX_LENGTH, mb_strlen($optionLabel->getLanguage(), 'UTF-8'));

        $this->expectException(InvalidConfigException::class);
        $optionLabel->setLanguage(str_repeat('ü', self::LANGUAGE_MAX_LENGTH + 1));
    }

    /**
     * The installer dump and the migration are two hand-written DDLs for one table, so they are
     * compared rather than trusted: the suite installs from the dump, and an installation that
     * migrated instead has to end up with the same table.
     */
    public function testTheMigrationCreatesTheSameTableAsTheInstallerDump(): void
    {
        $db = Db::get();
        $migration = new Version20261201120000($db, new NullLogger());

        // an empty schema is the fresh install the migration is written for
        $migration->up(new Schema());
        $planned = array_map(static fn ($query) => $query->getStatement(), $migration->getSql());
        $this->assertCount(1, $planned);

        $db->executeStatement(
            str_replace(OptionLabelDao::TABLE_NAME_OPTION_LABELS, self::MIGRATION_SCRATCH_TABLE, $planned[0])
        );

        try {
            $this->assertSame(
                $this->describeColumns(OptionLabelDao::TABLE_NAME_OPTION_LABELS),
                $this->describeColumns(self::MIGRATION_SCRATCH_TABLE)
            );
            $this->assertSame(
                $this->describeIndexes(OptionLabelDao::TABLE_NAME_OPTION_LABELS),
                $this->describeIndexes(self::MIGRATION_SCRATCH_TABLE)
            );
        } finally {
            $db->executeStatement('DROP TABLE `' . self::MIGRATION_SCRATCH_TABLE . '`');
        }
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function describeColumns(string $table): array
    {
        return Db::get()->fetchAllAssociative(
            'SELECT `COLUMN_NAME`, `COLUMN_TYPE`, `IS_NULLABLE`, `COLUMN_DEFAULT`, `COLUMN_KEY`,'
            . ' `ORDINAL_POSITION`, `CHARACTER_SET_NAME`, `COLLATION_NAME`'
            . ' FROM `information_schema`.`COLUMNS`'
            . ' WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = ? ORDER BY `ORDINAL_POSITION`',
            [$table]
        );
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function describeIndexes(string $table): array
    {
        return Db::get()->fetchAllAssociative(
            'SELECT `INDEX_NAME`, `SEQ_IN_INDEX`, `COLUMN_NAME`, `NON_UNIQUE`'
            . ' FROM `information_schema`.`STATISTICS`'
            . ' WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = ?'
            . ' ORDER BY `INDEX_NAME`, `SEQ_IN_INDEX`',
            [$table]
        );
    }

    private function resolver(): OptionLabelResolver
    {
        return Pimcore::getContainer()->get(OptionLabelResolver::class);
    }

    private function createKeyId(?int $storeId = null): int
    {
        $key = $this->createEntity(LabelEntityType::Key, $storeId);
        $this->assertInstanceOf(KeyConfig::class, $key);

        return (int) $key->getId();
    }

    private function writeOptionLabel(int $keyId, string $optionValue, string $language, ?string $label): void
    {
        $optionLabel = new OptionLabel();
        $optionLabel->setKeyId($keyId);
        $optionLabel->setOptionValue($optionValue);
        $optionLabel->setLanguage($language);
        $optionLabel->setLabel($label);
        $optionLabel->save();
    }

    private function countOptionLabels(int $keyId): int
    {
        return (int) Db::get()->fetchOne(
            'SELECT COUNT(*) FROM `' . OptionLabelDao::TABLE_NAME_OPTION_LABELS . '` WHERE `keyId` = ?',
            [$keyId]
        );
    }
}

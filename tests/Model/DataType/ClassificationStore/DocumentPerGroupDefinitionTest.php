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

use Pimcore\Model\DataObject\ClassDefinition\Data\EncryptedField;
use Pimcore\Model\DataObject\ClassDefinition\Data\MultiValue;
use Pimcore\Model\DataObject\ClassDefinition\Data\Select;
use Pimcore\Tests\Support\Util\OptionsProvider\StaticListOptionsProvider;

/**
 * The same enriched layout against a store on the document engine, which is the only engine that
 * offers the `multiValue` declaration - so the wrapper cases live here rather than beside the
 * EAV ones.
 *
 * @group model.datatype.classificationstore
 */
class DocumentPerGroupDefinitionTest extends PerGroupDefinitionTest
{
    /** What {@see StaticListOptionsProvider} fills the list with. */
    private const PROVIDED = ['a', 'b', 'c'];

    protected function getStoreEngine(): ?string
    {
        return 'document';
    }

    /**
     * A `multiValue` implements none of the enrichment interfaces: the type it wraps is what holds
     * the vocabulary, so the provider has to be asked through the wrapper or the editor is served
     * an empty dropdown for a `country` or a `select` inside a multiValue key.
     */
    public function testTheProviderFillsTheListOfTheTypeAMultiValueKeyWraps(): void
    {
        $group = $this->createGroup('multiValueProvider');
        $keyConfig = $this->createKey(
            'multiValueProvider',
            true,
            $this->multiValue($this->selectWithProvider(StaticListOptionsProvider::class))
        );

        // no option subset: the enrichment is then the only thing that can fill the list
        $this->assignKey($group, $keyConfig, 0);

        $definition = $this->enrich(
            $this->createObject('multiValueProvider', [$group->getId() => true])
        )[$group->getId()]['keys'][0]['definition'];

        // the key is still answered as the wrapper; the list is on the type that answers for the value
        $this->assertInstanceOf(MultiValue::class, $definition);
        $this->assertSame(self::PROVIDED, array_column($definition->getDelegate()->getOptions() ?? [], 'value'));
    }

    /**
     * The other wrapper, through the same layout path: an `encryptedField` enriches by handing the
     * call to its delegate, and a delegate rebuilt from a blob that carries no name answered null to
     * the `string $fieldname` of {@see Select::enrichLayoutDefinition()} - which raised a TypeError
     * on the layout of EVERY object of the class, so the whole classification store tab was gone.
     */
    public function testTheProviderFillsTheListOfTheTypeAnEncryptedFieldKeyWraps(): void
    {
        $group = $this->createGroup('encryptedProvider');
        $keyConfig = $this->createKey(
            'encryptedProvider',
            true,
            $this->encryptedField($this->selectWithProvider(StaticListOptionsProvider::class))
        );

        // no option subset: the enrichment is then the only thing that can fill the list
        $this->assignKey($group, $keyConfig, 0);

        $definition = $this->enrich(
            $this->createObject('encryptedProvider', [$group->getId() => true])
        )[$group->getId()]['keys'][0]['definition'];

        // the key is still answered as the wrapper; the list is on the type that answers for the value
        $this->assertInstanceOf(EncryptedField::class, $definition);
        $this->assertSame(self::PROVIDED, array_column($definition->getDelegate()->getOptions() ?? [], 'value'));
    }

    /**
     * A `multiValue` key the way the key dialog stores one: the delegate carries no name of its own.
     */
    private function multiValue(Select $delegate): MultiValue
    {
        $wrapper = new MultiValue();
        $wrapper->setDelegateDatatype($delegate->getFieldType());
        $wrapper->setDelegate($delegate);

        return $wrapper;
    }

    /**
     * An `encryptedField` key the way the key dialog stores one: the delegate carries no name either.
     */
    private function encryptedField(Select $delegate): EncryptedField
    {
        $wrapper = new EncryptedField();
        $wrapper->setDelegateDatatype($delegate->getFieldType());
        $wrapper->setDelegate($delegate);

        return $wrapper;
    }
}

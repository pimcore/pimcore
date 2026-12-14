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

namespace Pimcore\Tests\Unit\Extension\Document\Areabrick;

use Pimcore\Extension\Document\Areabrick\EditableDialogBoxConfiguration;
use Pimcore\Tests\Support\Test\TestCase;

class EditableDialogBoxConfigurationTest extends TestCase
{
    public function testSizeOptionsAreRemoved(): void
    {
        foreach (['getWidth', 'setWidth', 'getHeight', 'setHeight'] as $method) {
            $this->assertFalse(
                method_exists(EditableDialogBoxConfiguration::class, $method),
                sprintf('%s::%s() must not exist.', EditableDialogBoxConfiguration::class, $method)
            );
        }

        foreach (['width', 'height'] as $property) {
            $this->assertFalse(
                property_exists(EditableDialogBoxConfiguration::class, $property),
                sprintf('%s::$%s must not exist.', EditableDialogBoxConfiguration::class, $property)
            );
        }
    }

    public function testJsonSerializeOnlyContainsSupportedOptions(): void
    {
        $config = (new EditableDialogBoxConfiguration())
            ->setId('dialogBox-content')
            ->setItems([['type' => 'input', 'name' => 'headline']])
            ->setReloadOnClose(true);

        $this->assertSame(
            [
                'id' => 'dialogBox-content',
                'items' => [['type' => 'input', 'name' => 'headline']],
                'reloadOnClose' => true,
            ],
            $config->jsonSerialize()
        );
        $this->assertSame(
            '{"id":"dialogBox-content","items":[{"type":"input","name":"headline"}],"reloadOnClose":true}',
            json_encode($config)
        );
    }

    public function testDefaultsOfSupportedOptions(): void
    {
        $config = new EditableDialogBoxConfiguration();

        $this->assertNull($config->getId());
        $this->assertSame([], $config->getItems());
        $this->assertFalse($config->getReloadOnClose());
        $this->assertSame(['id', 'items', 'reloadOnClose'], array_keys($config->jsonSerialize()));
    }

    public function testItemsCanBeAdded(): void
    {
        $config = (new EditableDialogBoxConfiguration())
            ->addItem(['type' => 'input', 'name' => 'a'])
            ->addItem(['type' => 'input', 'name' => 'b']);

        $this->assertCount(2, $config->getItems());
        $this->assertSame('b', $config->getItems()[1]['name']);
    }
}

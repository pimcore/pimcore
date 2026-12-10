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

namespace Pimcore\Tests\Unit\Model\DataObject\ClassDefinition\Data;

use PHPUnit\Framework\TestCase;
use Pimcore\Model\DataObject\ClassDefinition\Data\Numeric;
use Pimcore\Model\DataObject\Concrete;

/**
 * A numeric field with a decimal column (decimalSize / decimalPrecision) is typed as string in the
 * generated class. Routing its value through a float (as the setter used to do for rounding) lost
 * digits: a DECIMAL(30,10) value kept ~16 significant digits and big values turned into exponent
 * notation. The value has to stay exactly as it was set, rounding is up to the DECIMAL column.
 */
class NumericPreSetDataTest extends TestCase
{
    private function decimalField(?int $size, ?int $precision): Numeric
    {
        $field = new Numeric();
        $field->setName('amount');
        $field->setDecimalSize($size);
        $field->setDecimalPrecision($precision);

        return $field;
    }

    public function testDecimalValueIsKeptExactlyAsSet(): void
    {
        $cases = [
            'more digits than a float can hold' => ['1234567890123.1234567890', 30, 10],
            'beyond the float mantissa, no exponent notation' => ['12345678901234567890.12', 30, 2],
            'tiny fraction' => ['0.1234567890123456789', 30, 19],
            'more fraction digits than the scale (the column rounds)' => ['19.999', 10, 2],
            'already padded value, e.g. as loaded from the database' => ['20.00', 10, 2],
            'negative value' => ['-2.675', 10, 2],
        ];

        foreach ($cases as $case => [$value, $size, $precision]) {
            $field = $this->decimalField($size, $precision);

            $this->assertSame($value, $field->preSetData(new Concrete(), $value), $case);
        }
    }

    public function testDecimalValueSurvivesLoadingAndSettingAgain(): void
    {
        $field = $this->decimalField(30, 10);
        $stored = '1234567890123.1234567890';

        $loaded = $field->getDataFromResource($stored);
        $this->assertSame($stored, $loaded);

        $this->assertSame($stored, $field->preSetData(new Concrete(), $loaded));
        $this->assertSame($stored, $field->getDataForResource($loaded));
    }

    public function testValueIsHandedToTheDatabaseUnrounded(): void
    {
        $this->assertSame('19.999', $this->decimalField(10, 2)->getDataForResource('19.999'));
    }

    public function testNullAndFieldsWithoutDecimalPrecisionAreLeftAlone(): void
    {
        $this->assertNull($this->decimalField(10, 2)->preSetData(new Concrete(), null));
        $this->assertSame(0.1, (new Numeric())->preSetData(new Concrete(), 0.1));
        $this->assertSame(1.005, (new Numeric())->preSetData(new Concrete(), 1.005));
        $this->assertSame('12.3456', $this->decimalField(10, null)->preSetData(new Concrete(), '12.3456'));
    }
}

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

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Pimcore\Model\DataObject\ClassDefinition\Data\Numeric;
use Pimcore\Model\DataObject\Concrete;

/**
 * A numeric field with a decimal column (decimalSize / decimalPrecision) is typed as string in the
 * generated class, so preSetData() has to hand back a string that keeps every digit the column can
 * hold. Routing the value through a float lost precision (a DECIMAL(30,10) value kept ~16 significant
 * digits) and produced exponent notation for big values.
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

    #[DataProvider('decimalValueProvider')]
    public function testDecimalValueIsRoundedExactlyAndPaddedToScale(string|int|float $input, int $size, int $precision, string $expected): void
    {
        $result = $this->decimalField($size, $precision)->preSetData(new Concrete(), $input);

        $this->assertSame($expected, $result);
    }

    /**
     * @return array<string, array{string|int|float, int, int, string}>
     */
    public static function decimalValueProvider(): array
    {
        return [
            'keeps all digits a float cannot represent' => ['1234567890123.1234567890', 30, 10, '1234567890123.1234567890'],
            'keeps tiny fractions' => ['0.1234567890123456789', 30, 19, '0.1234567890123456789'],
            'value beyond the float mantissa, no exponent notation' => ['12345678901234567890.12', 30, 2, '12345678901234567890.12'],
            'pads to the scale' => ['19.999', 10, 2, '20.00'],
            'pads a short fraction' => ['1.5', 10, 4, '1.5000'],
            'integer string' => ['7', 10, 2, '7.00'],
            'rounds half up' => ['2.675', 10, 2, '2.68'],
            'rounds half up (0.285)' => ['0.285', 10, 2, '0.29'],
            'rounds down below half' => ['2.674999999999999999', 30, 2, '2.67'],
            'rounds half away from zero for negatives' => ['-2.675', 10, 2, '-2.68'],
            'carry across the decimal point' => ['9.995', 10, 2, '10.00'],
            'carry through several digits' => ['999.999', 10, 2, '1000.00'],
            'negative rounding to zero drops the sign' => ['-0.004', 10, 2, '0.00'],
            'leading plus sign' => ['+1.005', 10, 2, '1.01'],
            'no integer part' => ['.5', 10, 2, '0.50'],
            'no fraction part' => ['5.', 10, 2, '5.00'],
            'surplus leading zeros' => ['007.1', 10, 2, '7.10'],
            'comma as decimal separator' => ['1,5', 10, 2, '1.50'],
            'already normalized value stays untouched (idempotent)' => ['1234567890123.1000000000', 30, 10, '1234567890123.1000000000'],
            'int input' => [5, 10, 2, '5.00'],
            'float input' => [0.1 + 0.2, 10, 2, '0.30'],
            'exponent notation input' => ['1.5e3', 10, 2, '1500.00'],
        ];
    }

    public function testRoundingTwiceDoesNotChangeTheValue(): void
    {
        $field = $this->decimalField(30, 10);

        $once = $field->preSetData(new Concrete(), '1234567890123.123456789049');
        $twice = $field->preSetData(new Concrete(), $once);

        $this->assertSame('1234567890123.1234567890', $once);
        $this->assertSame($once, $twice);
    }

    public function testNullStaysNull(): void
    {
        $this->assertNull($this->decimalField(10, 2)->preSetData(new Concrete(), null));
    }

    public function testFieldWithoutDecimalPrecisionIsLeftAlone(): void
    {
        $this->assertSame(0.1, (new Numeric())->preSetData(new Concrete(), 0.1));
        $this->assertSame(1.005, (new Numeric())->preSetData(new Concrete(), 1.005));
        $this->assertSame('12.3456', $this->decimalField(10, null)->preSetData(new Concrete(), '12.3456'));
    }
}

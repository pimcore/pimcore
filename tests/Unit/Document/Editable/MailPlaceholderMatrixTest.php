<?php
declare(strict_types=1);

/**
 * Pimcore
 *
 * This source file is available under two different licenses:
 * - GNU General Public License version 3 (GPLv3)
 * - Pimcore Open Core License (POCL)
 * Full copyright and license information is available in
 * LICENSE.md which is distributed with this source code.
 *
 *  @copyright  Copyright (c) Pimcore GmbH (http://www.pimcore.org)
 *  @license    Pimcore Open Core License (POCL)
 */

namespace Pimcore\Tests\Unit\Document\Editable;

use Closure;
use Pimcore\Mail\PlaceholderContext;
use Pimcore\Model\Document\Editable;
use Pimcore\Model\Document\Email;
use Pimcore\Model\Document\Editable\Input;
use Pimcore\Model\Document\Editable\Multiselect;
use Pimcore\Model\Document\Editable\Select;
use Pimcore\Model\Document\Editable\Table;
use Pimcore\Model\Document\Editable\Textarea;
use Pimcore\Model\Document\Editable\Wysiwyg;
use Pimcore\Tests\Support\Test\TestCase;

/**
 * Matrix of editables whose frontend output is placeholder-rendered during a mail render and of those that are not.
 */
final class MailPlaceholderMatrixTest extends TestCase
{
    private const TEXT = 'Hi {{ name }}';

    protected function needsDb(): bool
    {
        return false;
    }

    private static function renderer(): Closure
    {
        return static fn (string $content): string => str_replace('{{ name }}', 'John', $content);
    }

    /**
     * @return array<string, array{0: Closure(): Editable}>
     */
    public static function allowedEditables(): array
    {
        return [
            'input' => [static function (): Editable {
                $e = new Input();
                $e->setDataFromResource(self::TEXT);

                return $e;
            }],
            'textarea' => [static function (): Editable {
                $e = new Textarea();
                $e->setDataFromResource(self::TEXT);

                return $e;
            }],
            'wysiwyg' => [static function (): Editable {
                $e = new Wysiwyg();
                $e->setDocument(new Email());
                $e->setDataFromResource(self::TEXT);

                return $e;
            }],
        ];
    }

    /**
     * @return array<string, array{0: Closure(): Editable}>
     */
    public static function deniedEditables(): array
    {
        return [
            'select' => [static function (): Editable {
                $e = new Select();
                $e->setDataFromResource(self::TEXT);

                return $e;
            }],
            'multiselect' => [static function (): Editable {
                $e = new Multiselect();
                $e->setDataFromResource(serialize([self::TEXT]));

                return $e;
            }],
            'table' => [static function (): Editable {
                $e = new Table();
                $e->setDataFromResource(serialize([[self::TEXT]]));

                return $e;
            }],
        ];
    }

    /**
     * @dataProvider allowedEditables
     */
    public function testTextEditablesAreRenderedInActiveContext(Closure $factory): void
    {
        $editable = $factory();
        $editable->setEditmode(false);

        $output = PlaceholderContext::run(self::renderer(), static fn (): mixed => $editable->render());

        $this->assertStringContainsString('Hi John', (string) $output);
        $this->assertStringNotContainsString('{{', (string) $output);
    }

    /**
     * @dataProvider allowedEditables
     */
    public function testTextEditablesStayLiteralOutsideContext(Closure $factory): void
    {
        $editable = $factory();
        $editable->setEditmode(false);

        $this->assertStringContainsString('{{ name }}', (string) $editable->render());
    }

    /**
     * @dataProvider deniedEditables
     */
    public function testOtherEditablesAreNeverPlaceholderRendered(Closure $factory): void
    {
        $editable = $factory();
        $editable->setEditmode(false);

        $output = PlaceholderContext::run(self::renderer(), static fn (): mixed => $editable->render());

        $this->assertStringContainsString('{{ name }}', (string) $output);
        $this->assertStringNotContainsString('John', (string) $output);
    }

    /**
     * @dataProvider allowedEditables
     */
    public function testNestedRenderSeesContext(Closure $factory): void
    {
        $editable = $factory();
        $editable->setEditmode(false);

        $output = PlaceholderContext::run(
            static fn (string $c): string => $c,
            static fn (): mixed => PlaceholderContext::run(
                self::renderer(),
                static fn (): mixed => $editable->render()
            )
        );

        $this->assertStringContainsString('Hi John', (string) $output);
        $this->assertFalse(PlaceholderContext::isActive());
    }
}

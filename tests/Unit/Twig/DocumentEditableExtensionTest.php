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

namespace Pimcore\Tests\Unit\Twig;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Pimcore\Model\Document\Editable\EditableInterface;
use Pimcore\Model\Document\PageSnippet;
use Pimcore\Templating\Renderer\EditableRenderer;
use Pimcore\Twig\Extension\DocumentEditableExtension;
use Stringable;
use Twig\Environment;
use Twig\Error\RuntimeError;
use Twig\Loader\ArrayLoader;

/**
 * @internal
 */
final class DocumentEditableExtensionTest extends TestCase
{
    /**
     * @return array{Environment, DocumentEditableExtensionRecordingRenderer, PageSnippet}
     */
    private function buildTwigEnvironment(): array
    {
        $renderer = new DocumentEditableExtensionRecordingRenderer();

        $env = new Environment(new ArrayLoader(), ['debug' => false, 'cache' => false]);
        $env->addExtension(new DocumentEditableExtension($renderer));

        return [$env, $renderer, new class extends PageSnippet {}];
    }

    /**
     * @return array<string, array{string}>
     */
    public static function removedBlockFunctionProvider(): array
    {
        return [
            'plain call' => ["{{ pimcore_block('items') }}"],
            'with options' => ["{{ pimcore_block('items', {'manual': true}) }}"],
            'iterator access' => ["{% for i in pimcore_block('items').iterator %}x{% endfor %}"],
            'inside iterate function' => ["{% for i in pimcore_iterate_block(pimcore_block('items')) %}x{% endfor %}"],
            'mixed case' => ["{{ pimcore_Block('items') }}"],
            'upper case' => ["{{ pimcore_BLOCK('items') }}"],
        ];
    }

    #[DataProvider('removedBlockFunctionProvider')]
    public function testPimcoreBlockFunctionIsRemoved(string $template): void
    {
        [$env, $renderer, $document] = $this->buildTwigEnvironment();

        try {
            $env->createTemplate($template)->render(['document' => $document]);
            $this->fail('The Twig function pimcore_block must no longer render a block.');
        } catch (RuntimeError $e) {
            $this->assertStringContainsString('pimcore_block', $e->getMessage());
            $this->assertStringContainsString('pimcoreblock', $e->getMessage());
            $this->assertStringContainsString('pimcoremanualblock', $e->getMessage());
        }

        $this->assertSame([], $renderer->calls, 'No editable must be built for a removed function.');
    }

    public function testOtherEditableFunctionsStillRender(): void
    {
        [$env, $renderer, $document] = $this->buildTwigEnvironment();

        $output = $env->createTemplate("{{ pimcore_input('headline', {'width': 100}) }}")
            ->render(['document' => $document]);

        $this->assertSame('rendered:input:headline', $output);
        $this->assertSame([['input', 'headline']], $renderer->calls);
    }

    public function testCountBlockFunctionStillResolvesTheBlockEditable(): void
    {
        [$env, $renderer, $document] = $this->buildTwigEnvironment();

        $output = $env->createTemplate("{{ pimcore_count_block('items') }}")
            ->render(['document' => $document]);

        $this->assertSame('0', $output);
        $this->assertSame([['block', 'items']], $renderer->calls);
    }
}

/**
 * @internal
 */
final class DocumentEditableExtensionRecordingRenderer extends EditableRenderer
{
    /** @var list<array{string, string}> */
    public array $calls = [];

    public function __construct()
    {
        // Intentionally skip parent::__construct() — render() is overridden completely.
    }

    public function render(
        PageSnippet $document,
        string $type,
        string $name,
        array $options = [],
        ?bool $editmode = null
    ): EditableInterface {
        $this->calls[] = [$type, $name];
        $label = 'rendered:' . $type . ':' . $name;

        return new class($label) implements EditableInterface, Stringable {
            public function __construct(private readonly string $label)
            {
            }

            public function __toString(): string
            {
                return $this->label;
            }

            public function render(): mixed
            {
                return $this->label;
            }

            public function getData(): mixed
            {
                return null;
            }

            public function getType(): string
            {
                return 'stub';
            }

            public function isEmpty(): bool
            {
                return false;
            }

            public function setDataFromEditmode(mixed $data): static
            {
                return $this;
            }

            public function setDataFromResource(mixed $data): static
            {
                return $this;
            }
        };
    }
}

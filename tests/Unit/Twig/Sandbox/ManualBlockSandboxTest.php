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

namespace Pimcore\Tests\Unit\Twig\Sandbox;

use Generator;
use PHPUnit\Framework\TestCase;
use Pimcore\Model\Document\Editable\BlockInterface;
use Pimcore\Model\Document\Editable\EditableInterface;
use Pimcore\Model\Document\PageSnippet;
use Pimcore\Templating\Renderer\EditableRenderer;
use Pimcore\Twig\Extension\DocumentEditableExtension;
use Pimcore\Twig\Sandbox\SecurityPolicy;
use Twig\Environment;
use Twig\Extension\SandboxExtension;
use Twig\Loader\ArrayLoader;
use Twig\Sandbox\SecurityError;

/**
 * @internal
 */
final class ManualBlockSandboxTest extends TestCase
{
    public function testManualBlockTagDoesNotInvokeBlockEntryPointsInSandbox(): void
    {
        $block = new class() implements BlockInterface, EditableInterface {
            public int $calls = 0;

            public function getIterator(): Generator
            {
                yield 1 => 1;
            }

            public function start(): void
            {
                $this->calls++;
            }

            public function end(): void
            {
                $this->calls++;
            }

            public function blockConstruct(): void
            {
                $this->calls++;
            }

            public function blockDestruct(): void
            {
                $this->calls++;
            }

            public function blockStart(): void
            {
            }

            public function blockEnd(): void
            {
            }

            public function getCount(): int
            {
                return 1;
            }

            public function getCurrent(): int
            {
                return 0;
            }

            public function getCurrentIndex(): int
            {
                return 0;
            }

            public function isEmpty(): bool
            {
                return false;
            }

            public function setCurrent(int $current): void
            {
            }

            public function getConfig(): array
            {
                return [];
            }

            public function render(): mixed
            {
                return '';
            }

            public function getData(): mixed
            {
                return null;
            }

            public function getType(): string
            {
                return 'block';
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

        $renderer = new ManualBlockSandboxStubRenderer($block);
        $env = new Environment(
            new ArrayLoader([
                'test.html.twig' => '{% pimcoremanualblock "myblock" %}a{% blockiterate %}b{% endblockiterate %}'
                    . '{% endpimcoremanualblock %}',
            ]),
            ['debug' => false, 'cache' => false]
        );
        $env->addExtension(new DocumentEditableExtension($renderer));
        $policy = new SecurityPolicy(allowedTags: ['pimcoremanualblock', 'blockiterate']);
        $env->addExtension(new SandboxExtension($policy, true));

        $document = new class() extends PageSnippet {};

        try {
            $env->render('test.html.twig', ['document' => $document]);
            $this->fail('Block entry points must not be callable from a sandboxed template');
        } catch (SecurityError) {
            $this->addToAssertionCount(1);
        }

        $this->assertSame(0, $block->calls);
    }
}

/**
 * @internal
 */
final class ManualBlockSandboxStubRenderer extends EditableRenderer
{
    public function __construct(private readonly EditableInterface $block)
    {
    }

    public function render(
        PageSnippet $document,
        string $type,
        string $name,
        array $options = [],
        ?bool $editmode = null
    ): EditableInterface {
        return $this->block;
    }
}

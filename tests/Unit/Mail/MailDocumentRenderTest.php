<?php
declare(strict_types=1);

/**
 * Pimcore
 *
 * This source file is available under two different licenses:
 * - GNU General Public License version 3 (GPLv3)
 * - Pimcore Commercial License (PCL)
 * Full copyright and license information is available in
 * LICENSE.md which is distributed with this source code.
 *
 * @copyright  Copyright (c) Pimcore GmbH (http://www.pimcore.org)
 * @license    http://www.pimcore.org/license     GPLv3 and PCL
 */

namespace Pimcore\Tests\Unit\Mail;

use Pimcore;
use Pimcore\Document\Renderer\DocumentRendererInterface;
use Pimcore\Mail;
use Pimcore\Model\Document\Email;
use Pimcore\Model\Document\PageSnippet;
use Pimcore\Tests\Support\Test\TestCase;

class MailDocumentRenderTest extends TestCase
{
    private function useAutoescapingRenderer(): void
    {
        // behaves like an autoescaping document template printing the "name" param
        $renderer = new class() implements DocumentRendererInterface {
            public function render(PageSnippet $document, array $attributes = [], array $query = [], array $options = []): string
            {
                return '<p>Hi ' . htmlspecialchars((string) ($attributes['name'] ?? ''), ENT_QUOTES) . '</p>'
                    . '<p>Dear {{ name }}</p>';
            }
        };

        Pimcore::getContainer()->set(DocumentRendererInterface::class, $renderer);
    }

    public function testParamValueShownUnchangedAndNotEvaluated(): void
    {
        $this->useAutoescapingRenderer();

        $mail = new Mail();
        $mail->setDocument(new Email());
        $mail->setParams(['name' => '{{ 7*7 }} and {% if 1 %}x{% endif %}']);

        $html = $mail->getBodyHtmlRendered();

        $this->assertStringNotContainsString('49', $html);
        $this->assertStringNotContainsString('&amp;#123;', $html);
        $this->assertStringContainsString('{{ 7*7 }} and {% if 1 %}x{% endif %}', html_entity_decode($html));
    }

    public function testNestedParamValueNotEvaluatedWhilePlaceholderResolved(): void
    {
        $renderer = new class() implements DocumentRendererInterface {
            public function render(PageSnippet $document, array $attributes = [], array $query = [], array $options = []): string
            {
                return '<p>' . htmlspecialchars((string) ($attributes['user']['note'] ?? ''), ENT_QUOTES) . '</p>'
                    . '<p>Dear {{ name }}</p>';
            }
        };
        Pimcore::getContainer()->set(DocumentRendererInterface::class, $renderer);

        $mail = new Mail();
        $mail->setDocument(new Email());
        $mail->setParams(['name' => 'John', 'user' => ['note' => '{{ 7*7 }}{% if 1 %}y{% endif %}']]);

        $html = $mail->getBodyHtmlRendered();

        $this->assertStringContainsString('Dear John', $html);
        $this->assertStringNotContainsString('49', $html);
        $this->assertStringNotContainsString('y' . '</p>', $html);
    }

    public function testDocumentPlaceholderStillResolved(): void
    {
        $this->useAutoescapingRenderer();

        $mail = new Mail();
        $mail->setDocument(new Email());
        $mail->setParams(['name' => 'John']);

        $this->assertStringContainsString('Dear John', $mail->getBodyHtmlRendered());
    }
}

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

namespace Pimcore\Tests\Unit\Workflow\Notification;

use PHPUnit\Framework\TestCase;
use Pimcore\Model\DataObject\Concrete;
use Pimcore\Workflow\Notification\NotificationEmailService;
use Symfony\Component\Routing\RouterInterface;
use Symfony\Component\Templating\EngineInterface;
use Symfony\Component\Workflow\WorkflowInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;

class NotificationEmailServiceTest extends TestCase
{
    public function testLabelsFallBackToTheStudioDomain(): void
    {
        // the admin domain does not know the labels, the studio domain does (Studio-only installs)
        $translator = $this->createStub(TranslatorInterface::class);
        $translator->method('trans')->willReturnCallback(
            static fn (string $id, array $parameters = [], ?string $domain = null, ?string $locale = null): string => $domain === 'studio' ? $id . '[studio@' . $locale . ']' : $id
        );

        $workflow = $this->createStub(WorkflowInterface::class);
        $workflow->method('getName')->willReturn('workflow_label');

        $subject = $this->createStub(Concrete::class);
        $subject->method('getId')->willReturn(42);

        $service = new class($this->createStub(EngineInterface::class), $this->createStub(RouterInterface::class), $translator) extends NotificationEmailService {
            public function parameters(WorkflowInterface $workflow, Concrete $subject): array
            {
                return $this->getNotificationEmailParameters('Product', $subject, $workflow, 'submit_label', '', 'fr');
            }

            protected function getNoteInfo(int $id): string
            {
                return '';
            }
        };

        $parameters = $service->parameters($workflow, $subject);

        $this->assertSame('submit_label[studio@fr]', $parameters['actionLabel']);
        $this->assertSame('workflow_label[studio@fr]', $parameters['workflowLabel']);
        // the existing template parameters stay untouched
        $this->assertSame('submit_label', $parameters['action']);
        $this->assertSame('workflow_label', $parameters['workflowName']);
    }

    public function testBundledTemplateRendersTheTranslatedLabels(): void
    {
        $translator = $this->createStub(TranslatorInterface::class);
        $translator->method('trans')->willReturnCallback(
            static fn (string $id, array $parameters = [], ?string $domain = null, ?string $locale = null): string => $id === 'workflow_change_email_notification_text' ? implode('|', $parameters) : $id . '@' . $domain
        );

        $workflow = $this->createStub(WorkflowInterface::class);
        $workflow->method('getName')->willReturn('workflow_label');

        $subject = $this->createStub(Concrete::class);
        $subject->method('getId')->willReturn(42);
        $subject->method('getFullPath')->willReturn('/path');

        $twig = new Environment(
            new FilesystemLoader(__DIR__ . '/../../../../bundles/CoreBundle/templates/Workflow/NotificationEmail'),
            ['strict_variables' => true]
        );
        $parameters = [
            'subjectType' => 'Product',
            'subject' => $subject,
            'action' => 'submit_label',
            'workflow' => $workflow,
            'deeplink' => '',
            'note_description' => '',
            'translator' => $translator,
            'lang' => 'fr',
        ];

        $translated = $twig->render('notificationEmail.html.twig', $parameters + [
            'actionLabel' => 'Soumettre',
            'workflowLabel' => 'Validation',
        ]);
        $this->assertStringContainsString('Product /path|42|Soumettre|Validation', $translated);

        // parameters of a custom getNotificationEmailParameters() override without the new labels
        $legacy = $twig->render('notificationEmail.html.twig', $parameters);
        $this->assertStringContainsString('Product /path|42|submit_label@admin|workflow_label@admin', $legacy);
    }
}

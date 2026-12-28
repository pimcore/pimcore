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
use Pimcore\Model\Notification\Service\NotificationService;
use Pimcore\Model\User;
use Pimcore\Workflow\Notification\PimcoreNotificationService;
use Pimcore\Workflow\Transition;
use Symfony\Component\Translation\Loader\YamlFileLoader;
use Symfony\Component\Translation\MessageCatalogue;
use Symfony\Component\Translation\TranslatorBagInterface;
use Symfony\Component\Translation\Translator;
use Symfony\Component\Workflow\WorkflowInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

class PimcoreNotificationServiceTest extends TestCase
{
    public function testNoteHeadingIsTranslatedInTheRecipientLanguage(): void
    {
        $translator = $this->createStub(TranslatorInterface::class);
        $translator->method('trans')->willReturnCallback(
            static fn (string $id, array $parameters = [], ?string $domain = null, ?string $locale = null): string => $id . '@' . $locale
        );

        $sent = $this->sendNotification($translator);

        $this->assertCount(1, $sent);
        [$userId, $title, $message] = $sent[0];
        $this->assertSame(7, $userId);
        $this->assertSame('workflow_change_email_notification_subject@fr', $title);
        $this->assertStringEndsWith("workflow_change_email_notification_note@fr\nThe comment", $message);
    }

    public function testLabelsFallBackToTheStudioDomain(): void
    {
        // the admin domain does not know the labels, the studio domain does (Studio-only installs)
        $translator = $this->createStub(TranslatorInterface::class);
        $translator->method('trans')->willReturnCallback(
            static function (string $id, array $parameters = [], ?string $domain = null, ?string $locale = null): string {
                if ($domain === 'studio' && in_array($id, ['submit_label', 'workflow_label'], true)) {
                    return $id . '[studio@' . $locale . ']';
                }

                return in_array($id, ['workflow_change_email_notification_text', 'workflow_change_email_notification_subject'], true) ? implode('|', $parameters) : $id;
            }
        );

        $sent = $this->sendNotification($translator);

        $this->assertCount(1, $sent);
        $this->assertStringContainsString('submit_label[studio@fr]', $sent[0][2]);
        $this->assertStringContainsString('workflow_label[studio@fr]', $sent[0][2]);
        $this->assertStringContainsString('workflow_label[studio@fr]', $sent[0][1]);
    }

    public function testAdminTranslationOfLabelsWinsOverTheStudioDomain(): void
    {
        $translator = $this->createStub(TranslatorInterface::class);
        $translator->method('trans')->willReturnCallback(
            static function (string $id, array $parameters = [], ?string $domain = null, ?string $locale = null): string {
                if ($id === 'workflow_change_email_notification_text') {
                    return implode('|', $parameters);
                }

                return $domain === 'admin' ? $id . '[admin]' : $id . '[' . $domain . ']';
            }
        );

        $sent = $this->sendNotification($translator);

        $this->assertStringContainsString('submit_label[admin]', $sent[0][2]);
        $this->assertStringNotContainsString('[studio]', $sent[0][2]);
    }

    public function testAdminTranslationEqualToItsKeyWinsOverTheStudioDomain(): void
    {
        $translator = $this->createStubForIntersectionOfInterfaces([TranslatorInterface::class, TranslatorBagInterface::class]);
        $translator->method('trans')->willReturnCallback(
            static function (string $id, array $parameters = [], ?string $domain = null, ?string $locale = null): string {
                if ($id === 'workflow_change_email_notification_text') {
                    return implode('|', $parameters);
                }

                return $domain === 'studio' ? $id . '[studio]' : $id;
            }
        );
        $translator->method('getCatalogue')->willReturn(
            new MessageCatalogue('fr', ['admin' => ['submit_label' => 'submit_label']])
        );

        $sent = $this->sendNotification($translator);

        $this->assertStringContainsString('|42|submit_label|workflow_label[studio]', $sent[0][2]);
    }

    /**
     * @return list<array{int, string, string}>
     */
    private function sendNotification(TranslatorInterface $translator): array
    {
        $recipient = new User();
        $recipient->setId(7);

        $sent = [];
        $notificationService = $this->createStub(NotificationService::class);
        $notificationService->method('sendToUser')->willReturnCallback(
            static function (int $userId, int $fromUser, string $title, string $message) use (&$sent): void {
                $sent[] = [$userId, $title, $message];
            }
        );

        $service = new class($notificationService, $translator, $recipient) extends PimcoreNotificationService {
            public function __construct(
                NotificationService $notificationService,
                TranslatorInterface $translator,
                private readonly User $recipient
            ) {
                parent::__construct($notificationService, $translator);
            }

            protected function getNotificationUsersByName(array $users, array $roles, bool $includeAllUsers = false): array
            {
                return ['fr' => [$this->recipient]];
            }

            protected function getNoteInfo(int $id): string
            {
                return 'The comment';
            }
        };

        $workflow = $this->createStub(WorkflowInterface::class);
        $workflow->method('getName')->willReturn('workflow_label');

        $subject = $this->createStub(Concrete::class);
        $subject->method('getId')->willReturn(42);

        $service->sendPimcoreNotification(
            ['editor'],
            [],
            $workflow,
            'Product',
            $subject,
            new Transition('submit', 'draft', 'review', ['label' => 'submit_label'])
        );

        return $sent;
    }

    public function testNotificationTextsAreReadableInEveryShippedLanguage(): void
    {
        $translator = new Translator('en');
        $translator->addLoader('yaml', new YamlFileLoader());
        $translator->setFallbackLocales(['en']);

        $locales = [];
        foreach (glob(__DIR__ . '/../../../../bundles/CoreBundle/translations/admin.*.yaml') as $file) {
            $locale = substr(basename($file, '.yaml'), strlen('admin.'));
            $translator->addResource('yaml', $file, $locale, 'admin');
            $locales[] = $locale;
        }
        $this->assertContains('en', $locales);

        $keys = [
            'workflow_change_email_notification_subject',
            'workflow_change_email_notification_text',
            'workflow_change_email_notification_deeplink',
            'workflow_change_email_notification_note',
        ];
        foreach ($locales as $locale) {
            foreach ($keys as $key) {
                $this->assertNotSame($key, $translator->trans($key, [], 'admin', $locale), sprintf('"%s" is shown as its key in "%s"', $key, $locale));
            }
        }
    }
}

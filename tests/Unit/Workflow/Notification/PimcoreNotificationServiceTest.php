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
use Symfony\Component\Workflow\WorkflowInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

class PimcoreNotificationServiceTest extends TestCase
{
    public function testNoteHeadingIsTranslatedInTheRecipientLanguage(): void
    {
        $recipient = new User();
        $recipient->setId(7);

        $translator = $this->createStub(TranslatorInterface::class);
        $translator->method('trans')->willReturnCallback(
            static fn (string $id, array $parameters = [], ?string $domain = null, ?string $locale = null): string => $id . '@' . $locale
        );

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

        $subject = $this->createStub(Concrete::class);
        $subject->method('getId')->willReturn(42);

        $service->sendPimcoreNotification(
            ['editor'],
            [],
            $this->createStub(WorkflowInterface::class),
            'Product',
            $subject,
            new Transition('submit', 'draft', 'review')
        );

        $this->assertCount(1, $sent);
        [$userId, $title, $message] = $sent[0];
        $this->assertSame(7, $userId);
        $this->assertSame('workflow_change_email_notification_subject@fr', $title);
        $this->assertStringEndsWith("workflow_change_email_notification_note@fr\nThe comment", $message);
    }
}

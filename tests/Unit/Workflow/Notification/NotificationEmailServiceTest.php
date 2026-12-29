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

use Pimcore;
use Pimcore\Model\DataObject\Concrete;
use Pimcore\Model\Element\ElementInterface;
use Pimcore\Model\User;
use Pimcore\Tests\Support\Test\TestCase;
use Pimcore\Workflow\EventSubscriber\NotificationSubscriber;
use Pimcore\Workflow\Notification\NotificationEmailService;
use Pimcore\Workflow\Transition;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Exception\RouteNotFoundException;
use Symfony\Component\Routing\RouterInterface;
use Symfony\Component\Templating\EngineInterface;
use Symfony\Component\Translation\IdentityTranslator;
use Symfony\Component\Workflow\WorkflowInterface;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;

class NotificationEmailServiceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Pimcore::getContainer()->get('request_stack')->push(Request::create('https://example.com/'));
    }

    protected function tearDown(): void
    {
        Pimcore::getContainer()->get('request_stack')->pop();

        parent::tearDown();
    }

    public function testMailContainsTheAdminDeeplink(): void
    {
        $router = $this->createStub(RouterInterface::class);
        $router->method('generate')->willReturn('/admin/login/deeplink');

        $bodies = $this->sendNotification($router);

        $this->assertCount(1, $bodies);
        $this->assertStringContainsString('<a href="https://example.com/admin/login/deeplink?object_42_object"', $bodies[0]);
    }

    public function testMailIsSentWithoutDeeplinkWhenTheAdminRouteIsMissing(): void
    {
        $router = $this->createStub(RouterInterface::class);
        $router->method('generate')->willThrowException(new RouteNotFoundException());

        $bodies = $this->sendNotification($router);

        $this->assertCount(1, $bodies);
        $this->assertStringContainsString('workflow_change_email_notification_text', $bodies[0]);
        $this->assertStringNotContainsString('<a ', $bodies[0]);
    }

    /**
     * @return string[] the HTML body of every mail sent, rendered with the core template
     */
    private function sendNotification(RouterInterface $router): array
    {
        $loader = new FilesystemLoader();
        $loader->addPath(__DIR__ . '/../../../../bundles/CoreBundle/templates', 'PimcoreCore');
        $twig = new Environment($loader);
        $template = $this->createStub(EngineInterface::class);
        $template->method('render')->willReturnCallback($twig->render(...));

        $service = new class($template, $router, new IdentityTranslator()) extends NotificationEmailService {
            public array $sentBodies = [];

            protected function getNotificationUsersByName(array $users, array $roles, bool $includeAllUsers = false): array
            {
                return ['en' => [new User()]];
            }

            protected function getNoteInfo(int $id): string
            {
                return '';
            }

            protected function sendTemplateMail(
                array $recipients,
                string $subjectType,
                ElementInterface $subject,
                WorkflowInterface $workflow,
                string $action,
                string $language,
                string $mailPath,
                string $deeplink
            ): void {
                $this->sentBodies[] = $this->getHtmlBody($subjectType, $subject, $workflow, $action, $language, $mailPath, $deeplink);
            }
        };

        $subject = $this->createStub(Concrete::class);
        $subject->method('getId')->willReturn(42);

        $service->sendWorkflowEmailNotification(
            ['editor'],
            [],
            $this->createStub(WorkflowInterface::class),
            'Product',
            $subject,
            new Transition('submit', 'draft', 'review'),
            NotificationSubscriber::MAIL_TYPE_TEMPLATE,
            '@PimcoreCore/Workflow/NotificationEmail/notificationEmail.html.twig'
        );

        return $service->sentBodies;
    }
}

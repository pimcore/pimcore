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

use Pimcore\Model\Element\ElementInterface;
use Pimcore\Tests\Support\Test\TestCase;
use Pimcore\Workflow\Notification\NotificationEmailService;
use Symfony\Component\Routing\RouterInterface;
use Symfony\Component\Templating\EngineInterface;
use Symfony\Component\Workflow\WorkflowInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Covers the deprecation emitted for subclasses that override getHtmlBody() or
 * getNotificationEmailParameters() without the `array $recipients = []` parameter,
 * which both methods get in Pimcore 2027.1.
 */
class NotificationEmailServiceDeprecationTest extends TestCase
{
    public function testNoDeprecationWithoutOverride(): void
    {
        $dependencies = $this->createDependencies();
        $deprecations = $this->collectDeprecations(
            fn () => new NotificationEmailService(...$dependencies)
        );

        $this->assertSame([], $deprecations);
    }

    public function testDeprecationWhenOverridingWithoutRecipientsParameter(): void
    {
        $dependencies = $this->createDependencies();
        $deprecations = $this->collectDeprecations(
            fn () => new class(...$dependencies) extends NotificationEmailService {
                protected function getHtmlBody(
                    string $subjectType,
                    ElementInterface $subject,
                    WorkflowInterface $workflow,
                    string $action,
                    string $language,
                    string $mailPath,
                    string $deeplink
                ): string {
                    return '';
                }

                protected function getNotificationEmailParameters(
                    string $subjectType,
                    ElementInterface $subject,
                    WorkflowInterface $workflow,
                    string $action,
                    string $deeplink,
                    string $language
                ): array {
                    return [];
                }
            }
        );

        $this->assertCount(2, $deprecations);
        $this->assertStringContainsString('::getHtmlBody()', $deprecations[0]);
        $this->assertStringContainsString('::getNotificationEmailParameters()', $deprecations[1]);
        foreach ($deprecations as $deprecation) {
            $this->assertStringContainsString('array $recipients = []', $deprecation);
            $this->assertStringContainsString('2027.1', $deprecation);
        }
    }

    public function testNoDeprecationWhenOverridingWithRecipientsParameter(): void
    {
        $dependencies = $this->createDependencies();
        $deprecations = $this->collectDeprecations(
            fn () => new class(...$dependencies) extends NotificationEmailService {
                protected function getHtmlBody(
                    string $subjectType,
                    ElementInterface $subject,
                    WorkflowInterface $workflow,
                    string $action,
                    string $language,
                    string $mailPath,
                    string $deeplink,
                    array $recipients = []
                ): string {
                    return '';
                }

                protected function getNotificationEmailParameters(
                    string $subjectType,
                    ElementInterface $subject,
                    WorkflowInterface $workflow,
                    string $action,
                    string $deeplink,
                    string $language,
                    array $recipients = []
                ): array {
                    return [];
                }
            }
        );

        $this->assertSame([], $deprecations);
    }

    /**
     * A variadic override accepts the additional argument and stays compatible.
     */
    public function testNoDeprecationWhenOverridingWithVariadicParameter(): void
    {
        $dependencies = $this->createDependencies();
        $deprecations = $this->collectDeprecations(
            fn () => new class(...$dependencies) extends NotificationEmailService {
                protected function getHtmlBody(...$arguments): string
                {
                    return '';
                }

                protected function getNotificationEmailParameters(...$arguments): array
                {
                    return [];
                }
            }
        );

        $this->assertSame([], $deprecations);
    }

    /**
     * An additional parameter that does not accept an array is as incompatible as a missing one.
     */
    public function testDeprecationWhenOverridingWithIncompatibleRecipientsParameter(): void
    {
        $dependencies = $this->createDependencies();
        $deprecations = $this->collectDeprecations(
            fn () => new class(...$dependencies) extends NotificationEmailService {
                protected function getHtmlBody(
                    string $subjectType,
                    ElementInterface $subject,
                    WorkflowInterface $workflow,
                    string $action,
                    string $language,
                    string $mailPath,
                    string $deeplink,
                    string $recipients = ''
                ): string {
                    return '';
                }

                protected function getNotificationEmailParameters(
                    string $subjectType,
                    ElementInterface $subject,
                    WorkflowInterface $workflow,
                    string $action,
                    string $deeplink,
                    string $language,
                    ?array $recipients = null,
                ): array {
                    return [];
                }
            }
        );

        $this->assertCount(1, $deprecations);
        $this->assertStringContainsString('::getHtmlBody()', $deprecations[0]);
    }

    /**
     * The upcoming parameter is passed by value, a by-reference parameter is not compatible with it.
     */
    public function testDeprecationWhenOverridingWithByReferenceRecipientsParameter(): void
    {
        $dependencies = $this->createDependencies();
        $deprecations = $this->collectDeprecations(
            fn () => new class(...$dependencies) extends NotificationEmailService {
                protected function getHtmlBody(
                    string $subjectType,
                    ElementInterface $subject,
                    WorkflowInterface $workflow,
                    string $action,
                    string $language,
                    string $mailPath,
                    string $deeplink,
                    array &$recipients = []
                ): string {
                    return '';
                }

                protected function getNotificationEmailParameters(
                    string $subjectType,
                    ElementInterface $subject,
                    WorkflowInterface $workflow,
                    string $action,
                    string $deeplink,
                    string $language,
                    array &$recipients = []
                ): array {
                    return [];
                }
            }
        );

        $this->assertCount(2, $deprecations);
        $this->assertStringContainsString('::getHtmlBody()', $deprecations[0]);
        $this->assertStringContainsString('::getNotificationEmailParameters()', $deprecations[1]);
    }

    /**
     * Created outside of collectDeprecations(): loading the deprecated EngineInterface
     * emits a deprecation of its own.
     *
     * @return array{EngineInterface, RouterInterface, TranslatorInterface}
     */
    private function createDependencies(): array
    {
        return [
            $this->createStub(EngineInterface::class),
            $this->createStub(RouterInterface::class),
            $this->createStub(TranslatorInterface::class),
        ];
    }

    /**
     * @return string[]
     */
    private function collectDeprecations(callable $callback): array
    {
        $deprecations = [];
        set_error_handler(static function (int $errno, string $errstr) use (&$deprecations): bool {
            $deprecations[] = $errstr;

            return true;
        }, E_USER_DEPRECATED);

        try {
            $callback();
        } finally {
            restore_error_handler();
        }

        return $deprecations;
    }
}

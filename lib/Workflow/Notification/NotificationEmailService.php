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

namespace Pimcore\Workflow\Notification;

use Exception;
use Pimcore\Logger;
use Pimcore\Mail;
use Pimcore\Model\Asset;
use Pimcore\Model\DataObject;
use Pimcore\Model\Document;
use Pimcore\Model\Element\ElementInterface;
use Pimcore\Model\User;
use Pimcore\Tool;
use Pimcore\Workflow\EventSubscriber\NotificationSubscriber;
use Pimcore\Workflow\Transition;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionUnionType;
use Symfony\Component\Routing\Exception\RouteNotFoundException;
use Symfony\Component\Routing\RouterInterface;
use Symfony\Component\Templating\EngineInterface;
use Symfony\Component\Workflow\WorkflowInterface;
use Symfony\Contracts\Translation\LocaleAwareInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

class NotificationEmailService extends AbstractNotificationService
{
    const MAIL_PATH_LANGUAGE_PLACEHOLDER = '%_locale%';

    /**
     * @deprecated since 12.3, will be removed in 13.0. Use Twig\Environment instead.
     */
    private EngineInterface $template;

    private RouterInterface $router;

    protected TranslatorInterface $translator;

    public function __construct(EngineInterface $template, RouterInterface $router, TranslatorInterface $translator)
    {
        $this->template = $template;
        $this->translator = $translator;
        $this->router = $router;

        $this->triggerRecipientsParameterDeprecations();
    }

    /**
     * Emits deprecation notices when subclasses override getHtmlBody() or
     * getNotificationEmailParameters() without the `array $recipients = []` parameter.
     * Both methods get this parameter in Pimcore 2027.1, an override with the current
     * signature is then no longer compatible and fails with a fatal error.
     */
    private function triggerRecipientsParameterDeprecations(): void
    {
        foreach (['getHtmlBody' => 7, 'getNotificationEmailParameters' => 6] as $method => $position) {
            $reflectionMethod = new ReflectionMethod($this, $method);
            $declaringClass = $reflectionMethod->getDeclaringClass()->getName();

            if ($declaringClass === self::class || $this->acceptsRecipientsParameter($reflectionMethod, $position)) {
                continue;
            }

            trigger_deprecation(
                'pimcore/pimcore',
                '2026.4',
                'Overriding %s::%s() without the "array $recipients = []" parameter is deprecated since Pimcore 2026.4 ' .
                'and will fail with a fatal error in 2027.1, where the parameter is added to %s::%s(). ' .
                'Add it as last parameter to the signature of the overriding method.',
                $declaringClass,
                $method,
                self::class,
                $method
            );
        }
    }

    /**
     * Checks if the parameter at the given position (or a variadic parameter covering it)
     * is compatible with the upcoming `array $recipients = []` parameter.
     */
    private function acceptsRecipientsParameter(ReflectionMethod $method, int $position): bool
    {
        $parameter = null;
        foreach ($method->getParameters() as $candidate) {
            if ($candidate->getPosition() === $position || ($candidate->isVariadic() && $candidate->getPosition() < $position)) {
                $parameter = $candidate;

                break;
            }
        }

        if ($parameter === null || !$parameter->isOptional() || $parameter->isPassedByReference()) {
            return false;
        }

        $type = $parameter->getType();
        if ($type === null) {
            return true;
        }

        $types = match (true) {
            $type instanceof ReflectionNamedType => [$type],
            $type instanceof ReflectionUnionType => $type->getTypes(),
            default => [],
        };

        foreach ($types as $namedType) {
            if ($namedType instanceof ReflectionNamedType && in_array($namedType->getName(), ['array', 'iterable', 'mixed'], true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Sends an Mail
     *
     */
    public function sendWorkflowEmailNotification(
        array $users,
        array $roles,
        WorkflowInterface $workflow,
        string $subjectType,
        ElementInterface $subject,
        Transition $transition,
        string $mailType,
        string $mailPath
    ): void {
        try {
            $recipients = $this->getNotificationUsersByName($users, $roles);
            if (!count($recipients)) {
                return;
            }

            $deeplink = '';
            $hostUrl = Tool::getHostUrl();
            if ($hostUrl !== '') {
                // Decide what kind of link to create
                $objectType = $type = 'object';
                if ($subject instanceof Document) {
                    $objectType = 'document';
                    $type = $subject->getType();
                }
                if ($subject instanceof Asset) {
                    $objectType = 'asset';
                    $type = $subject->getType();
                }

                try {
                    $deeplink = $hostUrl . $this->router->generate('pimcore_admin_login_deeplink');
                    $deeplink .= '?'.$objectType.'_' . $subject->getId() . '_'. $type;
                } catch (RouteNotFoundException) {
                    // The route is only registered by the classic admin UI: send the mail without the link.
                }
            }

            foreach ($recipients as $language => $recipientsPerLanguage) {
                $localizedMailPath = str_replace(self::MAIL_PATH_LANGUAGE_PLACEHOLDER, $language, $mailPath);

                switch ($mailType) {
                    case NotificationSubscriber::MAIL_TYPE_TEMPLATE:

                        $this->sendTemplateMail(
                            $recipientsPerLanguage,
                            $subjectType,
                            $subject,
                            $workflow,
                            $transition->getLabel(),
                            $language,
                            $localizedMailPath,
                            $deeplink
                        );

                        break;

                    case NotificationSubscriber::MAIL_TYPE_DOCUMENT:

                        $this->sendPimcoreDocumentMail(
                            $recipientsPerLanguage,
                            $subjectType,
                            $subject,
                            $workflow,
                            $transition->getLabel(),
                            $language,
                            $localizedMailPath,
                            $deeplink
                        );

                        break;
                }
            }
        } catch (Exception $e) {
            Logger::error('Error sending Workflow change notification email: ' . (string)$e);
        }
    }

    /**
     * @param User[] $recipients
     */
    protected function sendPimcoreDocumentMail(
        array $recipients,
        string $subjectType,
        ElementInterface $subject,
        WorkflowInterface $workflow,
        string $action,
        string $language,
        string $mailPath,
        string $deeplink
    ): void {
        $mail = new Mail(
            [
                'document' => $mailPath,
                'params' => $this->getNotificationEmailParameters(
                    $subjectType,
                    $subject,
                    $workflow,
                    $action,
                    $deeplink,
                    $language
                ),
            ]
        );

        foreach ($recipients as $user) {
            $mail->addTo($user->getEmail(), $user->getName());
        }

        $mail->send();
    }

    /**
     * @param User[] $recipients
     */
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
        $mail = new Mail();

        foreach ($recipients as $user) {
            $mail->addTo($user->getEmail(), $user->getName());
        }

        $mail->subject(
            $this->translator->trans(
                'workflow_change_email_notification_subject',
                [
                    $subjectType . ' ' . $subject->getFullPath(),
                    $this->translateLabel($this->translator, $workflow->getName(), $language),
                ],
                'admin',
                $language
            )
        );

        $mail->html($this->getHtmlBody($subjectType, $subject, $workflow, $action, $language, $mailPath, $deeplink));

        // subject and body are already rendered and contain element data, they must be sent as they are
        $mail->disableTwigRendering();

        $mail->send();
    }

    protected function getHtmlBody(
        string $subjectType,
        ElementInterface $subject,
        WorkflowInterface $workflow,
        string $action,
        string $language,
        string $mailPath,
        string $deeplink
    ): string {
        $translatorLocaleBackup = null;
        if ($this->translator instanceof LocaleAwareInterface) {
            $translatorLocaleBackup = $this->translator->getLocale();
            $this->translator->setLocale($language);
        }

        try {
            // allow retrieval of inherited values
            return DataObject\Service::useInheritedValues(true, fn () => $this->template->render(
                $mailPath,
                $this->getNotificationEmailParameters($subjectType, $subject, $workflow, $action, $deeplink, $language),
            ));
        } finally {
            if ($this->translator instanceof LocaleAwareInterface) {
                //reset translation locale
                $this->translator->setLocale($translatorLocaleBackup);
            }
        }
    }

    protected function getNotificationEmailParameters(
        string $subjectType,
        ElementInterface $subject,
        WorkflowInterface $workflow,
        string $action,
        string $deeplink,
        string $language
    ): array {
        $noteDescription = $this->getNoteInfo($subject->getId());

        return [
            'subjectType' => $subjectType,
            'subject' => $subject,
            'action' => $action,
            'actionLabel' => $this->translateLabel($this->translator, $action, $language),
            'workflow' => $workflow,
            'workflowName' => $workflow->getName(),
            'workflowLabel' => $this->translateLabel($this->translator, $workflow->getName(), $language),
            'deeplink' => $deeplink,
            'note_description' => $noteDescription,
            'translator' => $this->translator,
            'lang' => $language,
        ];
    }
}

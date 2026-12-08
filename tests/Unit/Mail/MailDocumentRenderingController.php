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

namespace Pimcore\Tests\Unit\Mail;

use Pimcore\Model\Document\Editable\Input;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Test controller of an Email document: prints a param directly and renders an editable containing a placeholder
 */
#[AsController]
class MailDocumentRenderingController
{
    public function renderAction(Request $request): Response
    {
        $editable = new Input();
        $editable->setName('greeting');
        $editable->setDataFromResource('Hi {{ name }}');
        $editable->setEditmode(false);

        $note = (string) $request->attributes->get('note');

        return new Response(
            '<html><body><p>Note: ' . htmlspecialchars($note) . '</p><p>' . $editable->render() . '</p></body></html>'
        );
    }
}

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

namespace Pimcore\Event;

final class DocumentEvents
{
    /**
     * @Event("Pimcore\Event\Model\DocumentEvent")
     *
     * @var string
     */
    const PRE_ADD = 'pimcore.document.preAdd';

    /**
     * @Event("Pimcore\Event\Model\DocumentEvent")
     *
     * @var string
     */
    const POST_ADD = 'pimcore.document.postAdd';

    /**
     * Arguments:
     *  - exception | exception object
     *
     * @Event("Pimcore\Event\Model\DocumentEvent")
     *
     * @var string
     */
    const POST_ADD_FAILURE = 'pimcore.document.postAddFailure';

    /**
     * Not dispatched for auto-saves (drafts), see PRE_AUTO_SAVE / POST_AUTO_SAVE / POST_AUTO_SAVE_FAILURE.
     *
     * Arguments:
     *  - saveVersionOnly | is set if method saveVersion() was called instead of save()
     *
     * @Event("Pimcore\Event\Model\DocumentEvent")
     *
     * @var string
     */
    const PRE_UPDATE = 'pimcore.document.preUpdate';

    /**
     * Not dispatched for auto-saves (drafts), see PRE_AUTO_SAVE / POST_AUTO_SAVE / POST_AUTO_SAVE_FAILURE.
     *
     * Arguments:
     *  - saveVersionOnly | is set if method saveVersion() was called instead of save()
     *  - oldPath | the old full path in case the path has changed
     *
     * @Event("Pimcore\Event\Model\DocumentEvent")
     *
     * @var string
     */
    const POST_UPDATE = 'pimcore.document.postUpdate';

    /**
     * Not dispatched for auto-saves (drafts), see PRE_AUTO_SAVE / POST_AUTO_SAVE / POST_AUTO_SAVE_FAILURE.
     *
     * Arguments:
     *  - saveVersionOnly | is set if method saveVersion() was called instead of save()
     *  - exception | exception object
     *
     * @Event("Pimcore\Event\Model\DocumentEvent")
     *
     * @var string
     */
    const POST_UPDATE_FAILURE = 'pimcore.document.postUpdateFailure';

    /**
     * Dispatched before an auto-save (draft) version of the document is written, i.e. when saveVersion() is called with
     * $isAutoSave = true. It replaces PRE_UPDATE for auto-saves: PRE_UPDATE is not dispatched for them any more.
     *
     * Arguments:
     *  - saveVersionOnly | always set, as only a version is saved
     *  - isAutoSave | always true
     *
     * @Event("Pimcore\Event\Model\DocumentEvent")
     *
     * @var string
     */
    const PRE_AUTO_SAVE = 'pimcore.document.preAutoSave';

    /**
     * Dispatched after an auto-save (draft) version of the document was written. It replaces POST_UPDATE for
     * auto-saves: POST_UPDATE is not dispatched for them any more.
     *
     * Arguments:
     *  - saveVersionOnly | always set, as only a version is saved
     *  - isAutoSave | always true
     *
     * @Event("Pimcore\Event\Model\DocumentEvent")
     *
     * @var string
     */
    const POST_AUTO_SAVE = 'pimcore.document.postAutoSave';

    /**
     * Dispatched when writing an auto-save (draft) version of the document failed. It replaces POST_UPDATE_FAILURE
     * for auto-saves: POST_UPDATE_FAILURE is not dispatched for them any more.
     *
     * Arguments:
     *  - saveVersionOnly | always set, as only a version is saved
     *  - isAutoSave | always true
     *  - exception | exception object
     *
     * @Event("Pimcore\Event\Model\DocumentEvent")
     *
     * @var string
     */
    const POST_AUTO_SAVE_FAILURE = 'pimcore.document.postAutoSaveFailure';

    /**
     * @Event("Pimcore\Event\Model\DocumentDeleteInfoEvent")
     *
     * @var string
     */
    const DELETE_INFO = 'pimcore.document.deleteInfo';

    /**
     * @Event("Pimcore\Event\Model\DocumentEvent")
     *
     * @var string
     */
    const PRE_DELETE = 'pimcore.document.preDelete';

    /**
     * @Event("Pimcore\Event\Model\DocumentEvent")
     *
     * @var string
     */
    const POST_DELETE = 'pimcore.document.postDelete';

    /**
     * Arguments:
     *  - exception | exception object
     *
     * @Event("Pimcore\Event\Model\DocumentEvent")
     *
     * @var string
     */
    const POST_DELETE_FAILURE = 'pimcore.document.postDeleteFailure';

    /**
     * Arguments:
     *  - params | array | contains the values that were passed to getById() as the second parameter
     *
     * @Event("Pimcore\Event\Model\DocumentEvent")
     *
     * @var string
     */
    const POST_LOAD = 'pimcore.document.postLoad';

    /**
     * Arguments:
     *  - target_element | Pimcore\Model\Document | contains the target document used in copying process
     *
     * @Event("Pimcore\Event\Model\DocumentEvent")
     *
     * @var string
     */
    const PRE_COPY = 'pimcore.document.preCopy';

    /**
     * Arguments:
     *  - base_element | Pimcore\Model\Document | contains the base document used in copying process
     *
     * @Event("Pimcore\Event\Model\DocumentEvent")
     *
     * @var string
     */
    const POST_COPY = 'pimcore.document.postCopy';

    /**
     * The EDITABLE_NAME event is triggered when a document editable name is built.
     *
     * @Event("Pimcore\Event\Model\Document\EditableNameEvent")
     *
     */
    const EDITABLE_NAME = 'pimcore.document.editable.name';

    /**
     * The RENDERER_PRE_RENDER event is triggered before the DocumentRenderer renders a document
     *
     * @Event("Pimcore\Event\Model\DocumentEvent")
     *
     * @var string
     */
    const RENDERER_PRE_RENDER = 'pimcore.document.renderer.pre_render';

    /**
     * The RENDERER_POST_RENDER event is triggered after the DocumentRenderer rendered a document
     *
     * @Event("Pimcore\Event\Model\DocumentEvent")
     *
     * @var string
     */
    const RENDERER_POST_RENDER = 'pimcore.document.renderer.post_render';

    /**
     * The INCLUDERENDERER_PRE_RENDER event is triggered before the IncludeRenderer renders an include
     *
     * @Event("Pimcore\Event\Model\DocumentEvent")
     *
     * @var string
     */
    const INCLUDERENDERER_PRE_RENDER = 'pimcore.document.IncludeRenderer.pre_render';

    /**
     * Arguments:
     *  - element | \Pimcore\Mail | the pimcore mail instance
     *  - requestParams | contains the request parameters
     *
     * @Event("Symfony\Component\EventDispatcher\GenericEvent")
     *
     * @var string
     */
    const EDITABLE_RENDERLET_PRE_RENDER = 'pimcore.document.editable.renderlet.pre_render';

    /**
     *
     * @Event("Pimcore\Event\Model\DocumentEvent")
     *
     * @var string
     */
    const PAGE_POST_SAVE_ACTION = 'pimcore.document.page.post_save_action';

    /**
     *
     * @Event("Pimcore\Event\Model\DocumentEvent")
     *
     * @var string
     */
    const POST_MOVE_ACTION = 'pimcore.document.post_move_action';
}

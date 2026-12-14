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

final class DataObjectEvents
{
    /**
     * @Event("Pimcore\Event\Model\DataObjectEvent")
     *
     * @var string
     */
    const PRE_ADD = 'pimcore.dataobject.preAdd';

    /**
     * @Event("Pimcore\Event\Model\DataObjectEvent")
     *
     * @var string
     */
    const POST_ADD = 'pimcore.dataobject.postAdd';

    /**
     * Arguments:
     *  - exception | exception object
     *
     * @Event("Pimcore\Event\Model\DataObjectEvent")
     *
     * @var string
     */
    const POST_ADD_FAILURE = 'pimcore.dataobject.postAddFailure';

    /**
     * Not dispatched for auto-saves (drafts), see PRE_AUTO_SAVE / POST_AUTO_SAVE / POST_AUTO_SAVE_FAILURE.
     *
     * Arguments:
     *  - saveVersionOnly | is set if method saveVersion() was called instead of save()
     *
     * @Event("Pimcore\Event\Model\DataObjectEvent")
     *
     * @var string
     */
    const PRE_UPDATE = 'pimcore.dataobject.preUpdate';

    /**
     * Arguments:
     *  - validationExceptions | ValidationException[] | Validation exceptions from field definition validation.
     *  - message | string | Prefix before validation messages. Defaults to 'Validation failed: '.
     *  - separator | string | Separator between validation messages. Defaults to ' / '.
     *
     * @Event("Pimcore\Event\Model\DataObjectEvent")
     *
     * @var string
     */
    const PRE_UPDATE_VALIDATION_EXCEPTION = 'pimcore.dataobject.preUpdateValidationException';

    /**
     * Not dispatched for auto-saves (drafts), see PRE_AUTO_SAVE / POST_AUTO_SAVE / POST_AUTO_SAVE_FAILURE.
     *
     * Arguments:
     *  - saveVersionOnly | is set if method saveVersion() was called instead of save()
     *  - oldPath | the old full path in case the path has changed
     *
     * @Event("Pimcore\Event\Model\DataObjectEvent")
     *
     * @var string
     */
    const POST_UPDATE = 'pimcore.dataobject.postUpdate';

    /**
     * Not dispatched for auto-saves (drafts), see PRE_AUTO_SAVE / POST_AUTO_SAVE / POST_AUTO_SAVE_FAILURE.
     *
     * Arguments:
     *  - saveVersionOnly | is set if method saveVersion() was called instead of save()
     *  - exception | exception object
     *
     * @Event("Pimcore\Event\Model\DataObjectEvent")
     *
     * @var string
     */
    const POST_UPDATE_FAILURE = 'pimcore.dataobject.postUpdateFailure';

    /**
     * Dispatched before an auto-save (draft) version of the object is written, i.e. when saveVersion() is called with
     * $isAutoSave = true. It replaces PRE_UPDATE for auto-saves: PRE_UPDATE is not dispatched for them any more.
     *
     * Arguments:
     *  - saveVersionOnly | always set, as only a version is saved
     *  - isAutoSave | always true
     *
     * @Event("Pimcore\Event\Model\DataObjectEvent")
     *
     * @var string
     */
    const PRE_AUTO_SAVE = 'pimcore.dataobject.preAutoSave';

    /**
     * Dispatched after an auto-save (draft) version of the object was written. It replaces POST_UPDATE for
     * auto-saves: POST_UPDATE is not dispatched for them any more.
     *
     * Arguments:
     *  - saveVersionOnly | always set, as only a version is saved
     *  - isAutoSave | always true
     *
     * @Event("Pimcore\Event\Model\DataObjectEvent")
     *
     * @var string
     */
    const POST_AUTO_SAVE = 'pimcore.dataobject.postAutoSave';

    /**
     * Dispatched when writing an auto-save (draft) version of the object failed. It replaces POST_UPDATE_FAILURE
     * for auto-saves: POST_UPDATE_FAILURE is not dispatched for them any more.
     *
     * Arguments:
     *  - saveVersionOnly | always set, as only a version is saved
     *  - isAutoSave | always true
     *  - exception | exception object
     *
     * @Event("Pimcore\Event\Model\DataObjectEvent")
     *
     * @var string
     */
    const POST_AUTO_SAVE_FAILURE = 'pimcore.dataobject.postAutoSaveFailure';

    /**
     * @Event("Pimcore\Event\Model\DataObjectDeleteInfoEvent")
     *
     * @var string
     */
    const DELETE_INFO = 'pimcore.dataobject.deleteInfo';

    /**
     * @Event("Pimcore\Event\Model\DataObjectEvent")
     *
     * @var string
     */
    const PRE_DELETE = 'pimcore.dataobject.preDelete';

    /**
     * @Event("Pimcore\Event\Model\DataObjectEvent")
     *
     * @var string
     */
    const POST_DELETE = 'pimcore.dataobject.postDelete';

    /**
     * Arguments:
     *  - exception | exception object
     *
     * @Event("Pimcore\Event\Model\DataObjectEvent")
     *
     * @var string
     */
    const POST_DELETE_FAILURE = 'pimcore.dataobject.postDeleteFailure';

    /**
     * Arguments:
     *  - params | array | contains the values that were passed to getById() as the second parameter
     *
     * @Event("Pimcore\Event\Model\DataObjectEvent")
     *
     * @var string
     */
    const POST_LOAD = 'pimcore.dataobject.postLoad';

    /**
     * Arguments:
     *  - target_element | Pimcore\Model\AbstractObject | contains the target object used in copying process
     *
     * @Event("Pimcore\Event\Model\DataObjectEvent")
     *
     * @var string
     */
    const PRE_COPY = 'pimcore.dataobject.preCopy';

    /**
     * Arguments:
     *  - base_element | Pimcore\Model\AbstractObject | contains the base object used in copying process
     *
     * @Event("Pimcore\Event\Model\DataObjectEvent")
     *
     * @var string
     */
    const POST_COPY = 'pimcore.dataobject.postCopy';

    /**
     * Arguments:
     *  - objectData | array | contains the export data of the object
     *  - context | array | context information - default ['source' => 'pimcore-export']
     *  - requestedLanguage | string | requested language
     *  - helperDefinitions | array | containing the column definition from the grid view
     *  - localeService | \Pimcore\Localization\LocaleService
     *  - returnMappedFieldNames | bool | if "true" the objectData is an associative array, otherwise it is an indexed array
     *
     * @Event("Pimcore\Event\Model\DataObjectEvent")
     *
     * @var string
     */
    const POST_CSV_ITEM_EXPORT = 'pimcore.dataobject.postCsvItemExport';
}

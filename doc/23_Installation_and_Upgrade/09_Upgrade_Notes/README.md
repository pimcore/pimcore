# Upgrade Notes

## Pimcore 2026.4.1

### [Translations] Invalid translation domains are rejected

`Translation::setDomain()`, `Translation::getByKey()` and `Translation::getByKeyLocalized()` now throw an
`\InvalidArgumentException` for a domain that is not a registered translation domain (`messages`, `admin` or one of
`pimcore.translations.domains`) or that contains characters other than letters, digits and underscores. No database
query runs for such a domain, and the translation table name is now always quoted in the queries. Configured domains
with other characters (for example a hyphen) have to be renamed.

### [Twig] Sandboxed templates cannot call static model methods

Sandboxed templates (for example mail subjects and bodies) can no longer call static methods of models on a model
instance, such as `getList()`, `getById()` or `getByPath()` on a document, asset or data object, also in allowlist
mode. `getValueFromParent()` and `getRelationData()` of `Pimcore\Model\DataObject\Concrete` and of object brick data
(`Pimcore\Model\DataObject\Objectbrick\Data\AbstractData`) are now hard-blocked as well. Templates that used these calls fail with a sandbox security error; pass the needed elements or listings as
template parameters instead. See [Twig Sandbox Object & Function Access](../../09_Development_Tools/03_Security_and_Authentication/07_Twig_Sandbox_Object_Access.md).

The object types passed to data object listings (`getChildren()`, `getSiblings()`) and to `hasSiblings()` are now
always treated as literal values in the database query.

### [Twig] Sandboxed templates cannot call closures or methods taking callables

Sandboxed templates (for example mail subjects and bodies) can no longer call methods of a `Closure` (such as an
arrow function written in the template), methods that declare a `callable` parameter (for example `macro()` and
`serializeUsing()` of Carbon dates), `mixin()` of Carbon dates, `unserialize()` of `ArrayObject`, `ArrayIterator` and
placeholder containers, the magic methods `__unserialize`, `__wakeup`, `__set_state`, `__call` and `__callStatic`,
or `getObjectVar()` / `getObjectVars()` of models and data object values. Method names that an object only serves
through its `__call()` are refused as well, except on models, Carbon dates, navigation containers, the navigation and
placeholder helpers, `StructuredTable` values and block items. These checks are always on, also in
allowlist mode. Arrow functions passed to filters such as `filter`, `map` or `sort` keep working. The shipped
`blocked_classes` now also lists `Closure`, `Pimcore\Model\Version\Adapter\VersionStorageAdapterInterface`,
`Psr\EventDispatcher\EventDispatcherInterface` and `Symfony\Contracts\EventDispatcher\EventDispatcherInterface`; the
entries are merged with a site's own list. Templates that used these calls fail with a sandbox security error.

### [Data Objects] Backslashes in paths of data object subtree queries

The `LIKE` patterns that match the subtree of a data object (updating child paths after a rename or move,
`isLocked()`, `unlockPropagate()`, `getClasses()`, the workspace permission reads in the data object DAO and in
`Element\PermissionChecker`) now escape backslashes in the path. Before, the subtree of a folder whose path contains a
backslash was not matched: renaming or moving such a folder left `objects.path`, `users_workspaces_object.cpath` and
`properties.cpath` of its descendants unchanged, so a workspace deny on a descendant could be overridden by the renamed
folder's allow, and permission reads could pick up rights from a similarly named folder without the backslash.

Rows left stale by earlier renames or moves are **not** repaired automatically. Installations that renamed or moved
data object folders whose path contains a backslash should check `objects.path`, `users_workspaces_object.cpath` and
`properties.cpath` of those subtrees and correct the rows that still carry the old path.

### [Assets] WebDAV refuses accounts with two-factor authentication

`/asset/webdav` authenticates with HTTP Basic, which cannot carry a second factor. Accounts with two-factor
authentication enabled or required are therefore now refused with `401 Unauthorized` and a Basic challenge, the same
response as for a wrong password. Use a separate account without two-factor authentication for WebDAV clients.
Service users and users without two-factor authentication are not affected; the admin and Studio logins are
unchanged.

Pimcore does not throttle failed WebDAV logins itself, as the `pimcore_webdav` firewall is defined in the project's
`config/packages/security.yaml`. It is recommended to add `login_throttling` to that firewall, see
[Accessing Assets via WebDAV](../../02_Assets/03_Accessing_Assets_via_WebDAV.md#login-throttling).

### [Assets] Preview images of videos show the exact position

The preview image of a video now shows the frame at the exact position picked in the asset editor. Before, the stored
position (custom setting `image_thumbnail_time`) was cut to the full second. Preview images of videos with a fractional
position therefore change after the update: they are generated again on the next request, and their filename contains
the position in milliseconds (`~-~time-3956ms` instead of `~-~time-3.956789`). Thumbnail URLs already embedded in cached
pages keep working. Clear the full page cache and CDN caches to show the new images everywhere. Positions on a full
second and the `$timeOffset` parameter of `Asset\Video::getImageThumbnail()` are unchanged.

The `$timeOffset` parameter of the internal `Pimcore\Video\AdapterInterface::saveImage()` and
`Pimcore\Video\Adapter\Ffmpeg::saveImage()` is now `int|float|null` instead of `?int`. If you implement or override this
method, adapt the parameter type.

### [Documents] Translation lookup keeps the translations of every linked document

`Document\Service::getTranslations()` (and with it the translations list in Studio and the classic admin) returns the
translations of every linked translation document. Before, a document that is linked to several documents (for example
a source `en` that is linked to `de` and `fr`) only returned the translations that the last linked row has of its own
(for example `it` of `de`), so a language was missing or not, depending on the order of the linked rows (sorted by
language). All of them are returned. Only languages that were missing are added; no data is changed.

### [Workflow] Notification labels fall back to the `studio` domain

The transition and workflow labels of workflow notifications (in-app notification, mail subject and the bundled mail
template) are translated in the `admin` domain first and fall back to the `studio` domain, so Studio-only installs can
define them in `studio.<locale>.yaml`. An `admin` translation still wins. Mail templates and mail documents receive the
translated labels as the new parameters `actionLabel` and `workflowLabel`; the existing parameters are unchanged. A
custom `NotificationEmailService::getNotificationEmailParameters()` override that omits the new parameters keeps the
previous `admin`-only translation in the bundled template.

### [Workflow] Notification mails without the classic admin UI

A workflow transition with `notificationSettings` and the `mail` channel now sends its notification mail in an
installation without the classic admin UI (`pimcore/admin-ui-classic-bundle`). The link to the element uses the route
`pimcore_admin_login_deeplink`, which only the classic admin UI registers; without it, no mail was sent at all. The mail
is now sent without the link in that case. Installations with the classic admin UI are unaffected.

## Pimcore 2026.4.0

### [Assets] Image thumbnail callback options only accept closures

The `pictureCallback` and `sourceCallback` options of `Pimcore\Model\Asset\Image\Thumbnail::getHtml()` and the
`imgCallback` option of `getHtml()` and `getImageTag()` are now only applied when their value is a `Closure`. String
callables (e.g. `'my_function'` or `'MyClass::method'`) and array callables are ignored. Use a closure or the first-class callable syntax
(e.g. `my_function(...)`) instead.

### [Mail] Twig rendering of mail content

- When an Email document is rendered, the `{` character in string params (also in nested arrays) is replaced by an
  internal placeholder for the document template, so values printed by the template are not evaluated as Twig
  afterwards; the placeholder is turned back into `{` after that second pass. A document template that compares or
  measures such values sees the placeholder, not the original string. Placeholders in the document's editables still
  receive the original params.
- New methods `Pimcore\Mail::disableTwigRendering()`, `enableTwigRendering()` and `isTwigRenderingEnabled()`: when
  disabled, the subject, html and text are used exactly as set. By default the rendering stays enabled.
  The workflow notification mail and the application logger error mail now use it.
- The subject, html and text set on `Pimcore\Mail` are still evaluated as Twig templates by default. Do not
  concatenate untrusted input into them; pass it via `setParams()` or disable the Twig rendering.
  See [Pimcore Mail](../../09_Development_Tools/05_Email_Framework/01_Pimcore_Mail.md#twig-rendering-and-untrusted-input).

### [DataObjects] Change token and opting out of the hydration row lock

The `objects` table has a new column `changeToken` (`DATETIME(6)`, migration `Version20261109120000`). The database
sets a new value on every `UPDATE` that changes the row, and every save of a data object renews it. On save, the token
an object was loaded with is compared against the row:

- By default nothing changes: data objects are still loaded with `FOR UPDATE`, and a save based on outdated data
  still overwrites the concurrent change. Pimcore now logs a warning when this happens.
- For classes opted out of the row lock with `Pimcore\Model\DataObject\HydrationLock::disable()` or the config
  `pimcore.objects.hydration_lock.disabled_for`, objects are loaded without `FOR UPDATE`, and a save based on
  outdated data throws `Pimcore\Model\Exception\StaleDataException` instead of overwriting the concurrent change.
- `getById()` and `getByPath()` accept `['lock' => false]` to load a single object without the row lock.

Objects that were cached before the migration, or restored from a version, carry no token and are not checked.
Plain SQL writes to `object_store_*`, relation, localized field, brick or field collection tables do not change the
token. See [Working with Objects via PHP API](../../03_Objects/02_Working_with_Objects_via_PHP_API.md#disable-row-locking-on-load).

### [DataObjects] Structured, translatable validation errors

The new `Pimcore\Model\Element\StructuredValidationException` extends `Pimcore\Model\Element\ValidationException`
and carries structured data next to its message, so that clients such as Pimcore Studio can show validation errors
in the language of the user and point to the failed field:

- `setTranslation()`, `getTranslationKey()`, `getTranslationParameters()`: a translation key (a fixed string or a
  case of the `Pimcore\Model\Element\ValidationMessageKey` enum) with scalar parameters.
- `setField()`, `getFieldName()`, `getFieldTitle()`: the field that failed.
- `addPathSegment()`, `getPath()`: the location of the error as a list of
  `Pimcore\Model\Element\ValidationPathSegment` objects (localized field language, object brick, field
  collection or block item, classification store and its group), innermost first.
- `addViolations()`, `getViolations()`: the leaf errors collected by an aggregate exception.
- `removeTranslation()`: removes key and parameters again, so clients show the plain message.
- `withMessage()`: creates an exception of the same class with a new message and the structured data of the
  original one.
- `from()`: converts a plain `ValidationException` into a structured one with the same message, code, context
  stack and sub items, and the original exception as previous exception.

The built-in data types, the containers, `Concrete::save()`, `PageSnippet` and the image size check of `Asset` throw
`StructuredValidationException`. Containers convert a plain `ValidationException` of a child field with `from()`,
so it becomes a violation with field and path as well. `ValidationException` itself is unchanged, and so are the
messages and the aggregated messages. Listeners of `DataObjectEvents::PRE_UPDATE_VALIDATION_EXCEPTION` receive the
exceptions as thrown by the data types.

Code that compares the exact class, for example `$e::class === ValidationException::class` or
`get_class($e) === ValidationException::class`, sees `StructuredValidationException` for these errors.
`catch (ValidationException $e)` and `instanceof ValidationException` keep working.

The `value` of an encrypted field is never a translation parameter. If a validation error of its delegate data type
has to drop a parameter for that reason, the translation of this error is removed as well, so the plain message is
shown instead of a text with a missing `{{value}}`.

`StructuredValidationException` can be extended. `withMessage()` creates the copy with the constructor signature
of `Exception` (message, code, previous), so subclasses must keep it.

### [Maintenance]

-   The housekeeping maintenance task now removes empty directories under the system temp directory (`var/tmp`), not just files. Previously `rmdir()` was never reached for that tree, so every directory ever created below it survived indefinitely.
-   Directories have a retention of their own, configured via the new `pimcore.maintenance.housekeeping.cleanup_tmp_directories_older_than` parameter (default 7 days), separate from `pimcore.maintenance.housekeeping.cleanup_tmp_files_atime_older_than` (which continues to govern files, default 1 day). A directory is removed once it is empty and had been untouched for that long when the run started, so a directory a request is still writing into is not pulled out from under it. A stale directory that the task itself empties is removed in the same run, so a stale empty tree is removed in one run. The profiler directory keeps its single retention (`cleanup_profiler_files_atime_older_than`) for both files and directories.
-   This reaches long-lived directories that a tool manages for itself, not only transient scratch directories. LibreOffice keeps its user profile under `var/tmp/libreoffice`, and empty subdirectories in it that nothing touches are pruned once they pass the retention; LibreOffice rebuilds whatever is missing on its next run. Code that creates a stable directory under `var/tmp` should create it immediately before writing into it, rather than ahead of a long-running operation - otherwise the directory can be pruned in between.

## Pimcore 2026.3.7

### [Documents] Ghostscript is always run in SAFER mode

The Ghostscript document adapter (and the LibreOffice and Gotenberg adapters, which inherit from it) now passes
`-dSAFER` to every Ghostscript call that interprets a document: thumbnail rendering, page counting and the text
extraction fallback.

Ghostscript 9.50 and later already enable SAFER by default, so nothing changes there. Ghostscript versions older than
9.50 do not, and they ran PDF content with unrestricted file and device access. With this change, PDFs that relied on
that unrestricted access no longer render on those versions. Normal PDFs are unaffected, since output files given on
the command line stay writable. Upgrade to Ghostscript 9.50 or later if you see documents that no longer render.

## Pimcore 2026.3.4

### [Data Objects] WYSIWYG: links to unpublished elements are kept in the editor and in the stored value

A WYSIWYG field (data object field and Document editable) no longer reduces `<a pimcore_id=... pimcore_type=...>` links
to unpublished elements, or to objects whose class has no link generator, to their text when it is saved. Only the
frontend rendering still reduces them.

To make this work for every kind of save (Studio editor, batch edit, scheduled publishing, imports, copy and "update
references"), the field getters keep these anchors in the following contexts:

- while an object is saved, copied or has its references updated: validation, version and dao reads, and save
  listeners calling the getters (a listener running outside this scope is not affected),
- in the admin getters, in versions and in exports,
- in the query columns, through `getDataForQueryResource()`.

If your own code renders the value of such a getter publicly in one of these contexts (for example a listener that
outputs getter content during a save, or an integration that publishes the query column), apply
`Pimcore\Tool\Text::wysiwygText()` to it explicitly. Its signature is unchanged; the variant that keeps the anchors is
the new `Text::wysiwygTextKeepingLinks()`.

Known limit: custom code that reads a block field outside a save and then saves the object itself still writes the
reduced text back.

## Pimcore 2026.3.3

### [Core] `schedule_tasks` indexes: the migration waits for open transactions

Migration `Version20261015100000` replaces the single-column `cid` and `ctype` indexes on `schedule_tasks` with a
composite `(cid, ctype)` index. It does this in a single `ALTER TABLE` statement, so the table is never without an
index for lookups by element while the migration runs, and InnoDB performs the change in place without rebuilding
the table.

The statement does need a metadata lock on `schedule_tasks`. It **waits for every open transaction that has used
the table**, and every element save (asset, document, data object) holds such a transaction until it commits.
While the migration waits, new statements on `schedule_tasks`, and with them new element saves, queue behind it.
On an installation with continuous saves (imports, API clients, messenger workers) run the migration while those
are paused, or expect a short stall of element saves until the open transactions have committed. The change itself
takes well under a second once the lock is granted.

If your own code queries `schedule_tasks` by `ctype` alone, note that this index no longer exists; the composite
index serves lookups by `cid` and by `cid` and `ctype`.

Saving an element whose scheduled tasks were neither loaded nor set no longer deletes and rewrites its rows in
`schedule_tasks`. A save that sets the scheduled tasks explicitly, and deleting an element, still remove the
element's rows, including rows another transaction committed in the meantime.

## Pimcore 2026.3.0

### [Documents] Static page generator: frontend requests only store a static page when it is safe to share

When a frontend request renders a document that has the static page generator enabled, the
response is only stored as its static page if all of the following apply:

- the response status is `200` and its `Cache-Control` header has no `no-store` directive,
- the request has neither a query string nor an `Authorization` header,
- the request carries no session data (the same check the full page cache uses; session keys
  can be excluded via the `FullPageCacheEvents::IGNORED_SESSION_KEYS` event),
- the resolved document is the one addressed by the request path. A sub-path that falls back
  to an ancestor document, or a static route rendered with a document, no longer overwrites
  that document's static page.

Requests that do not qualify still render normally; the static page is written by the next
qualifying request, the maintenance job or `pimcore:documents:generate-static-pages`.

If the static page router (`pimcore.documents.static_page_router`) is enabled, requests with
a query string or an `Authorization` header are no longer answered from the stored static pages
and are rendered instead.
Static pages delivered directly by the web server, as configured in the documentation, are not
affected.

## Pimcore 2026.2.11

### [Assets] Storage operation queue: `pimcore:assets:storage-queue:process` now stops at the first failing row

The draining command of the opt-in asset storage operation queue used to log a failing
row and carry on with the rest of the queue. It now **ends the run at the first error**:
it exits non-zero, names the row it stopped on, and leaves every row it had not reached
queued for the next run. Nothing is retried automatically.

The reason is that rows are not independent. A folder move that could not complete still
holds the content its later delete would sweep, and a failure in this job is rarely
row-specific - credentials, a permission the endpoint does not serve, a quota - so the rows
after it would fail the same way. Stopping turns thousands of identical errors into one
diagnosable failure, which suits a command that is meant to run unattended overnight.

If you schedule this command, expect a run that used to finish "with failures" to now fail
early instead; fix the cause and rerun. Existing invocations remain valid as written, but
if yours relied on the rows *after* a failure still being processed in the same run, add
the new `--continue-on-error` option to keep that behaviour. It is also the option to use
for a supervised one-off migration where you want the bulk to proceed and read the errors
afterwards. No option controlled this before, so nothing else in the command line changes.

## Pimcore 2026.2.10

### [Assets]

Image thumbnails using Pimcore's existing non-rasterized SVG source-output route now expose the original SVG consistently through `exists()`, `getStream()` and `getFileSize()`. These calls no longer generate an unused raster thumbnail or dispatch `AssetEvents::IMAGE_THUMBNAIL`; integrations that relied on those low-level side effects should be adjusted.

### [Notifications]

Notification `creationDate` / `modificationDate` are now written in UTC, which is the convention
these columns have used since the `Version20230321133700` migration converted the existing rows,
and which every reader already assumes. Previously they were written in the local timezone, so with
a non-UTC `general.timezone` the notification date shown in Studio and in the Classic UI was shifted
by the zone offset (for example two hours ahead for `Europe/Berlin` during DST).

Rows written before this fix remain in local time and will still be displayed with that offset.
They cannot be corrected automatically, because a local-time row is indistinguishable from a
correctly stored UTC row. If the skew on historical entries matters for your instance, convert the
affected rows manually, for example:

```sql
-- 1. Preflight. This must return a datetime, not NULL. NULL means the named time-zone
--    tables are not loaded (see mysql_tzinfo_to_sql) and CONVERT_TZ() cannot be used -
--    load them first, or convert with a fixed INTERVAL instead.
SELECT CONVERT_TZ('2000-01-01 00:00:00', 'Europe/Berlin', 'UTC');

-- 2. Convert. COALESCE keeps the original value if the conversion yields NULL, so a
--    missing time-zone table makes this a no-op rather than erasing the dates.
UPDATE notifications
SET creationDate = COALESCE(CONVERT_TZ(creationDate, 'Europe/Berlin', 'UTC'), creationDate),
    modificationDate = COALESCE(CONVERT_TZ(modificationDate, 'Europe/Berlin', 'UTC'), modificationDate)
WHERE id > <last id created before the upgrade>;
```

Take a backup first, and note that a single named-zone conversion is only exact if all the rows
you convert fall on the same side of a DST boundary.

Directly after the upgrade, unread notifications created shortly before it may be re-announced by
the Classic UI popup for up to the zone-offset duration - their local-time `creationDate` sits
"in the future" relative to the corrected UTC polling bound. This resolves itself once that
offset has elapsed (or once the rows are converted / marked as read).

## Pimcore 2026.2.9

### Deprecations

#### [Document Editor]

The `height` option of the `multiselect` document editable is deprecated and no longer has any effect.
The Studio UI does not interpret it — the field is sized via `width` only.

## Pimcore 2026.2.8

### [Maintenance]

-   The housekeeping maintenance task no longer removes an empty directory as soon as it finds one. A directory is now removed only once it is also older than the configured retention (`pimcore.maintenance.housekeeping.cleanup_profiler_files_atime_older_than` for the profiler directory, 30 minutes by default). Removing empty directories on sight could delete one that another process had just created and was about to write into, which made the write fail. Expect empty directories to linger for up to the retention period before being cleaned up.
-   Files whose name *begins* with `-low-quality-preview.svg` are now excluded from deletion as intended. The previous check treated a match at position 0 as "no match", so those files were deleted despite the exclusion.

## Pimcore 2026.2.7

### Possible data loss on 11.5.21, 12.3.12, 12.3.13, 2026.2.5 and 2026.2.6

Those releases restricted object deserialization for two stores that legitimately contain PHP
objects, so affected values were read back empty:

- **`block` fields** — the child types `externalImage`, `consent`, `date`, `datetime`,
  `structuredTable`, `hotspotimage`, `imageGallery` and `dateRange`, including inside a block
  nested in `localizedfields`. A `dateRange` child raised
  `Carbon\Exceptions\InvalidPeriodParameterException` on save.
- **Document `image` editables** — hotspot and marker metadata, which made rendering a page with
  such an editable fail with `Cannot use object of type __PHP_Incomplete_Class as array`.

Reading was affected, so **saving an object or document while running one of those versions
persisted the empty value**. A field marked mandatory blocked the save instead, which left the
stored value intact.

If you ran any of those versions, check the affected fields after upgrading. Versioning was not
affected, so earlier values can be recovered from the element's version history.

### WebDAV move failed on 12.3.7 and later

Independently of the above, and over a wider range of releases (**12.3.7** and later, **2026.1.3**
and later), replacing an asset over WebDAV failed when the client deleted the file and then moved
the new one into place — the pattern used by several desktop applications, Photoshop among them.
The move aborted with `The script tried to call a method on an incomplete object`.

No data was lost in this case; the operation simply did not complete.

## Pimcore 12.3.12

### Deprecations

#### [Serialization]

Calling `Pimcore\Tool\Serialize::unserialize()` without the `$allowedClasses` argument is deprecated.
Pass an explicit value: `false` to forbid object deserialization (the safe choice for scalar/array data),
or an array of allowed class names when a trusted stored object graph must be reconstructed.
The default changes from `true` to `false` (object deserialization disabled) in Pimcore 2027.1.

## Pimcore 12.3.10

### Deprecations

#### [Document Editor]

The `width` and `height` options of `Pimcore\Extension\Document\Areabrick\EditableDialogBoxConfiguration` are deprecated and will be removed in 2027.1. 
Editable dialog boxes work differently in the new Studio UI, so these options no longer have any effect.

## Pimcore 12.3.6

### [Assets]

-   The MIME type is now read from the storage adapter after the file is written, with a fallback to stream sniffing and finally `application/octet-stream`. Existing assets (e.g. `.doc`/`.xls`/`.ppt` files previously misdetected as `application/octet-stream`) need to be re-uploaded or have their MIME type rewritten to pick up the corrected MIME type.
-   Added a new command `pimcore:assets:rewrite-mime-type` to rewrite the MIME type of existing assets without re-uploading them.

## Pimcore 12.3.0

### [General]

-   Added a new command `pimcore:classes:changes` to list all Class Definition that have been changed. This command helps in tracking modifications and can be useful for auditing and version control purposes.
-   Added possibility to `pimcore:classificationstore:delete-store` to pass `--inactive-only` flag to only delete inactive (soft deleted from UI) classification stores Keys.
-   Added a new command `pimcore:migrate:mail-logs-folder-structure` to migrate all mail log files to a new folder structure (YYYY/MM/DD/\<log filename\>).
-   Added a thumbnail setting option to use Crop Box (the visible area), instead of Media Box when converting documents via Ghostscript. 
-   Added the Twig function `pimcore_count_block(blockname)` to get the count for `pimcoreblock` editable.
-   Refactored VersionCleanupTask for improved performance and reduced SQL query amounts. Added a new configuration option `disable_events` under each version’s configuration block. When enabled, PRE/POST delete events will be suppressed during the version cleanup process to reduce overhead and speed up execution. 
-   Added a new configuration option for Select and MultiSelect object types to enforce validation when setting values via PHP API.

### Deprecations

#### Deprecated and Discontinued 
The following bundles got deprecated and won't be migrated to Pimcore Studio
- Glossary Bundle
- Simple Backend Search Bundle
- Static Routes Bundle
- Parts of SeoBundle - All functionality except of the redirects and sitemaps won't be migrated to Pimcore Studio
- WordExport Bundle
- XliffBundle Export Bundle

#### Deprecated because directly integrated into Studio 
- SimpleBackendSearch Bundle

#### [Symfony 6.x Components Support]

Support for all Symfony 6.x components will be removed in next major version.
This is part of the migration to Symfony 7, which requires updating all Symfony dependencies to version 7.3 or higher.

**Action Required:**
Update all Symfony components to version 7.3 or higher before upgrading to Pimcore 2026.1.

**Note:**
If you want to stay on Symfony 6.x after updating to this version, you can use the `pimcore/symfony-freeze` metapackage to prevent 
automatic upgrades to Symfony 7.x:

```bash
composer require pimcore/symfony-freeze:^6.0
```

Alternatively, you can add explicit version constraints to your composer.json manually. If not, version 7.3 or later will be installed automatically.

To ensure all core Symfony components are on version 7.x minimum (recommended for new projects):

```bash
composer require pimcore/symfony-freeze:^7.0
```

**Note:** The `pimcore/symfony-freeze` package is only intended for Pimcore 12.3 and 12.x development versions. It will not be needed for Pimcore 2026, as Symfony 6 support will be removed entirely.


#### [Doctrine Annotations]

The `doctrine/annotations` package has been removed as it's no longer needed with modern PHP 8+ attributes.
This is part of the migration to Symfony 7 and modern PHP practices.

**Action Required:**
No action required for most users. If your custom code relies on `doctrine/annotations` directly, update to use PHP 8+ attributes or add the dependency to your own composer.json if still needed.

#### [Symfony Templating Component]

The `Symfony\Component\Templating\EngineInterface` and related templating services are deprecated and will be removed in version 2026.1.
This is part of the migration to Symfony 7, which no longer includes the `symfony/templating` component.

**What's Deprecated:**

1. **Service**: `pimcore.templating.engine.delegating` and `Symfony\Component\Templating\EngineInterface`
    - Use `Twig\Environment` service directly instead
2. **Classes** using `EngineInterface`:
    - `Pimcore\Templating\TwigDefaultDelegatingEngine`
    - `Pimcore\Navigation\Renderer\AbstractRenderer`
    - `Pimcore\Document\Editable\EditableHandler`
    - `Pimcore\Controller\Controller`
    - `Pimcore\Workflow\Notification\NotificationEmailService`
    - `Pimcore\Bundle\GoogleMarketingBundle\EventListener\Frontend\GoogleTagManagerListener`
    - `Pimcore\Bundle\HeadlessDocumentsBundle\Headless\LayoutManager`
    - `Pimcore\Bundle\PersonalizationBundle\Targeting\Code\TargetingCodeGenerator`
    - `Pimcore\Bundle\PersonalizationBundle\Targeting\EventListener\ToolbarListener`
    - `Pimcore\Bundle\EcommerceFrameworkBundle\FilterService\FilterType\AbstractFilterType`
3. **Container Lookups**:
    - Retrieving `pimcore.templating.engine.delegating` directly from the container

**Action Required:**
Update your code to use `Twig\Environment` directly instead of `Symfony\Component\Templating\EngineInterface`.
All functionality remains the same, but the interface changes from the Symfony templating abstraction to Twig directly.

#### Folder structure for email logs

The command `pimcore:migrate:mail-logs-folder-structure` and supporting the old structure are deprecated and will be removed in version 2026.1.

**Action Required:**
Execute the command `pimcore:migrate:mail-logs-folder-structure` or move the files manually to YYYY/MM/DD/\<log filename\>.

## Pimcore 12.2.0

#### [Security]

-   Implemented a feature that automatically invalidates existing sessions and requires users to re-authenticate whenever their password is updated.

#### [Configuration]

-   The `pimcore.maintenance.housekeeping.cleanup_tmp_files_atime_older_than` parameter which was previously unused is now used to delete system temp files (var/tmp), with the default retention period of 1 day.
-   Introduced `pimcore.applicationlog.archive_db_table_storage_engine` configuration parameter to define the default engine for the `application_log_archive_x` tables. The default value is `Archive`, which have some limitation in clustered environment, please adapt according to your needs. Set it to empty string to auto-detect the engine.
-   Added `--perIteration` and `--timoutBetweenIteration` flags to `pimcore:cache:warming` which control the rate as which the cache is warmed.
-   Introduced `pimcore.assets.image.thumbnails.max_srcset_dpi_factor` configuration parameter to define the maximum automatic DPI scaling factor for image thumbnails source set.

#### [Translation]

-   Added the possibility to pass parameters to `TranslationEvents::PRE_SAVE` and `TranslationEvents::POST_SAVE` on the `save()` function.

#### [QueryBuilder]

-   Deprecated `onCreateQueryBuilderCallback` property in `QueryBuilderHelperTrait`, please use `queryBuilderProcessors` instead.
-   Introduced the feature to add multiple callback processors on query build create by `addQueryBuilderProcessor`, and reset them by `discardQueryBuilderProcessors`.

#### [Elements]

-   Added the feature of retrying the transaction when RetryableException is thrown during an element deletion.

## Pimcore 12.1.0

### [Requirements]

-   Added optional requirements for v7 of certain symfony packages. Version 6.4 is still supported, please make sure to use this version if you encounter any problems with v7 of symfony packages.

### [SEO Bundle]

#### [Redirects]

-   Source site is now optional. Redirects without source site get applied for all domains. Previously, redirects without source site did not get applied at all.

## Pimcore 12.0.0

## IMPORTANT: License change! Please read the following information carefully:

With the release of Pimcore Platform Version 2025.1, Pimcore has transitioned its
Community Edition from the GNU General Public License v3 (GPLv3) to the new
Pimcore Open Core License (POCL). Platform version 2024.4 marks the final release under
GPLv3.

This licensing change only affects users of the free and open-source Pimcore
Community Edition previously licensed under GPLv3. If you're already using a Pimcore Professional
Edition or Enterprise/PaaS Edition under a commercial agreement, nothing changes for you. Your
existing contracts, rights, and usage terms remain fully intact — POCL has no impact on your
deployment or support.

Please read the [Pimcore Open Core License](https://github.com/pimcore/pimcore/blob/12.x/LICENSE.md) carefully
and check whether you can continue to use the free Pimcore Community edition.
**If you continue to use the Community Edition with the Admin UI Classic bundle, [you need to purchase an
additional perpetual license at a price of €1,480 at our store](https://store.pimcore.com/shop/admin-ui-classic-bundle-for-community-edition-pocl-license-134) because of ExtJS licencing limitations.**

#### [System Requirements]

-   ext-openssl is now required.

#### [GenericExecutionEngineBundle]

-   Added `executionContext` parameter to `JobRunRepositoryInterface` / `JobRunRepository`. You need to adapt your implementations according, if necessary.

#### [Documents]

-   Removed deprecated Headless Chrome Processor.
-   Dropped support of `gotenberg/gotenberg-php` `v1.1` in favor of just supporting `v2` which bundles Chromium functionalities that refrain from requiring a standalone chromium binary.

#### [Doctrine]

-   Bundles now need to use the default EntityManager (name: 'default') with the default connection (name: 'default') or use another EntityManager with an additional connection.
-   Added support of `doctrine/dbal` `v4`
-   Dropped support of `doctrine/dbal` `v3`
-   Changed signature of `Pimcore\Db\Helper::quoteInto()`, passing `$type` is not supported anymore to match the changes in `DBAL` about `quote()` working only with strings.
-   Tweaked the way the `Listing/Dao::getTotalCount()` is used to enable support with DBAL `v4`, please check the latest docs.

#### [ApplicationLoggerBundle]

-   Log levels can be translated now. The keys are based on the integer representation of the log level:
    `application_logger_log_level_1` = Emergency,
    `application_logger_log_level_2` = Alert,
    `application_logger_log_level_3` = Critical,
    `application_logger_log_level_4` = Error,
    `application_logger_log_level_5` = Warning,
    `application_logger_log_level_6` = Notice,
    `application_logger_log_level_7` = Info,
    `application_logger_log_level_8` = Debug,  
    Please make sure to add translations for log levels.

-   `filter_priority` configuration changed. LogLevels now start at 1 (emergency) - 8 (debug) instead of 0 (emergency) - 7 (debug). Please adjust your configuration accordingly.

#### [Assets]

-   `customSettings` column in `assets` table is now a JSON column.

#### [Bundle]

-   Removed compatibility layer static `$bundleManager`

#### [Commands]

-   Removed deprecated option `generator` from `Pimcore\Bundle\CoreBundle\Command\LowQualityImagePreviewCommand`.

#### [Documents]

-   Date Editable: Removed deprecated outputFormat config. Use outputIsoFormat config instead.
-   Video Editable: Passing an invalid allowedTypes config will throw an exception.

#### [Database]

-   Change of default collation to `utf8mb4_unicode_520_ci` from `utf8mb4_general_ci`.
-   Make sure to update your database accordingly but be careful which tables you adapt. You can use the following statements to generate the `ALTER TABLE` statements for all tables. Please exclude tables you do not want to update.

```sql
-- Change database collation
ALTER DATABASE `your_database_name` COLLATE utf8mb4_unicode_520_ci;
-- For tables
SELECT CONCAT('ALTER TABLE `', TABLE_NAME, '` COLLATE utf8mb4_unicode_520_ci;')
FROM INFORMATION_SCHEMA.TABLES
WHERE TABLE_SCHEMA = 'your_database_name'
  AND TABLE_COLLATION = 'utf8mb4_general_ci'
ORDER BY TABLE_NAME;
-- For columns
SELECT CONCAT('ALTER TABLE `', TABLE_NAME, '` CHANGE `', COLUMN_NAME, '` `', COLUMN_NAME, '` ', COLUMN_TYPE, ' CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_520_ci;')
FROM INFORMATION_SCHEMA.COLUMNS
WHERE TABLE_SCHEMA = 'your_database_name'
  AND COLLATION_NAME = 'utf8mb4_general_ci'
ORDER BY TABLE_NAME;
```

#### [DataObjects]

-   Removed deprecated `unserialize()` method from `Pimcore\Model\DataObject\Data\Link`. If not the data is not migrated to the new format, to the new default values, please execute a simple script to resave all links.
-   Parameter `$index` of method `setIndex` is not nullable anymore in `Pimcore\Model\DataObject\ClassDefinition\Data`.
-   Removed deprecated `getThumbnailConfig()` method from `Pimcore\Model\Asset\Image`.
-   Removed deprecated hashing algorithms from `Pimcore\Model\DataObject\Data\Password`. `password_hash` is the only supported hashing algorithm now.
-   Removed deprecated `getVersionDependentDatabaseColumnName` method. You can use the column name directly now.
-   UrlSlug fields can return null and array values now.
-   Refactored the `getRange($step)` method in `Pimcore/Model/DataObject/Data/QuantityValueRange` and `Pimcore/Model/DataObject/Data/NumericRange` to delegate its implementation to `Pimcore/Model/DataObject/Data/Traits/RangeTrait`. This refactoring now handles cases where `abs($step)` is greater than `abs($max - $min)`.
-   Updated the `getRange($step)` method signature in `Pimcore/Model/DataObject/Data/QuantityValueRange` to support both `int` and `float` step values.
-   Removed the `step` parameter and return `minimum` and `maximum` from the `getValue()` method in `Pimcore/Model/DataObject/Data/QuantityValueRange`.

#### [Events]

-   Removed `context` property of `ResolveUploadTargetEvent`.

#### [Lib]

-   The method `Pimcore\Db\Helper::upsert()` now returns the last insert id instead of the number of affected rows.
-   Removed deprecated class `Pimcore\Helper\CsvFormulaFormatter`. Use `\League\Csv\EscapeFormula` instead.
-   Removed deprecated `getCachedSymfonyEnvironments()` method from `Pimcore\Tool`.

#### [Mail]

-   If sender is not set in the mail, instead of setting a default `from` address, an exception is now thrown.

#### [Models]

-   Method `getById()` now only accepts `int` as the first parameter.
-   Interface `ElementInterface` now has `array $params = []` as the second parameter for `getById()`.

#### [Navigation]

-   Remove deprecated `$_defaultPageType` from `Pimcore\Navigation\Page`.

#### [Select Options]

-   Add 'Admin only' configuration to restrict access to admin users

#### [Templates]

-   Removed `key_value_table.html.twig` from `CoreBundle`

#### [Workflow]

-   Method `getWorkflowByName()` now returns `?WorkflowInterface` instead of `?object`. This also affected the `lib/Workflow/Notification/NotificationEmailService.php` and `lib/Workflow/Notification/PimcoreNotificationService.php`.
-   Methods `sendPimcoreNotification` and `sendWorkflowEmailNotification` in `lib/Workflow/Notification/NotificationEmailService.php` and `lib/Workflow/Notification/PimcoreNotificationService.php` now accept the `Transition` itself, rather than the `string` label.

#### [Installer]

-   From now on, installer will generate a `pimcore.encryption.secret` and a `pimcore.product_registration.instance_identifier` and
    puts it into the `config/local/product_registration.yaml` file besides the provided product registration key.

### Custom Reports

-   add function `getColumnsWithMetadata` to `bundles/CustomReportsBundle/src/Tool/Adapter/CustomReportAdapterInterface.php`
-   add function `getPagination` to `bundles/CustomReportsBundle/src/Tool/Adapter/CustomReportAdapterInterface.php`
-   change parameter types of `getData` in `bundles/CustomReportsBundle/src/Tool/Adapter/AbstractAdapter.php`

## Pimcore 11.5.9

### Security

#### [Twig]

-   Bumped minimum requirement of `twig/twig` to `^3.21.0` to fix security and issues with `pimcoremanualblock`

## Pimcore 11.5.5

### General

#### [Database]

-   Add index to `public` column in `versions` table

## Pimcore 11.5.0

### General

#### [Database]

-   Adding index to `users_workspaces_asset`, `users_workspaces_document` and `users_workspaces_object` tables on `userId`, `cpath` and `list` to improve permission checks.  
    Make sure to run the migration `bin/console doctrine:migrations:execute Pimcore\\Bundle\\CoreBundle\\Migrations\\Version20241114142759`.
-   Added an index on `versionCount` columns

#### [Events]

-   `context` property of `ResolveUploadTargetEvent` is deprecated. Use `setArgument()` method instead.

#### [Twig Extension Deprecations]

-   `pimcore_block` Twig extension is deprecated. Use `pimcoreblock` or `pimcoremanualblock` instead.

#### [Controllers]

-   Replaced all `$request->get()` with their explicit input source.

#### [Dependencies]

-   Added support to `doctrine/orm` `v3` and `symfony/webpack-encore-bundle` `v2`.

#### [WYSIWYG-Editor]

-   `TinyMCE` is deprecated for Pimcore Community edition. Use `Quill` (`pimcore/quill-bundle`) instead.
### Elements

#### [Assets]

-   Introduced `pimcore.assets.metadata.alt`, `pimcore.assets.metadata.copyright`, `pimcore.assets.metadata.title` configuration to allow defining which metadata should be used when rending the image tag.

#### [DataObjects]

-   Passing an non-existing or invalid unit when programmatically setting QuantityValue related object types will throw an exception.

## Pimcore 11.4.0

### General

#### [Logging]

-   Changed log file names. In the `dev` environment, the file names are now `dev-debug.log` and `dev-error.log`. In the `prod` environment, only `prod-error.log` is written.

#### [Twig Deferred Extension]

-   Removed `rybakit/twig-deferred-extension` dependency and `Twig\DeferredExtension\DeferredExtension` service.
    If you use deferred twig blocks, please add the dependency to your own `composer.json` and the service to your own `service.yaml`.

#### [Twig Extension Deprecations]

-   `pimcore_cache` Twig extension is deprecated. Use `pimcorecache` twig tag instead.
-   `pimcore_placeholder`, `pimcore_head_script`, `pimcore_head_style`
    -   `captureStart()` and `captureEnd()` methods are deprecated. Use native twig `set` tag instead. Take a look at the related docs of each twig extension for an example.

#### [Notification]

-   Extending notifications for studio adding flag `isStudio` column and a `payload` column with according getters and setters.
    Make sure to run the migration `bin/console doctrine:migrations:execute Pimcore\\Bundle\\CoreBundle\\Migrations\\Version20240813085200`.

## Pimcore 11.3.0

### General

#### [System Settings]

-   Unused setting `general.language` has been deprecated.

#### [Listing]

-   The methods `setOrder()` and `setOrderKey()` throw an `InvalidArgumentException` if the parameters are invalid now.

#### [Html to Image]

-   [Gotenberg] Bumped the lowest requirement of `gotenberg-php` from `^2.0` to `^2.4` to add support of passing screenshot size

#### [Assets]

-   MIME type of uploaded assets get determined by `symfony/mime`, before in some cases Flysystem got used which resulted in different MIME types for some rarely used file extensions (e.g. STEP).

#### [Grid]:

-   Moved grid data related function to `admin-classic-ui-bundle` `v1.5`.
-   Method `Service::getHelperDefinitions()` is deprecated here and moved to `admin-classic-ui-bundle`.

#### [Simple Backend Search]

-   Due to grid data refactoring, please note that in order to run this optional bundle correctly, it is required to install `admin-classic-ui-bundle` `v1.5`

#### [DBAL]

-   Bumped minimum requirement of `doctrine/dbal` to `^3.8` and replaced deprecated/unused methods to get closer to support `v4`.

#### [Composer]

-   Removed requirement of "phpoffice/phpspreadsheet" due it being not in used, more specifically moved it to the specific bundle who actually use it. Please check and adapt your project's composer requirement accordingly.

#### [Dependency]

-   Dependencies are now resolved by messenger queue and can be turned off. By default, it is done synchronously, but it's possible to make it async by add the following config:

```yaml
framework:
    messenger:
        transports:
            pimcore_dependencies: "doctrine://default?queue_name=pimcore_dependencies"
        routing:
            'Pimcore\Messenger\ElementDependenciesMessage': pimcore_dependencies
```

and disable it by:

```yaml
pimcore:
    dependency:
        enabled: false
```

## Pimcore 11.2.4 / 11.2.3.1 / 11.1.6.5

### Assets Thumbnails

-   Thumbnail generation for Assets, Documents and Videos now only support the following formats out of the box: `'avif', 'eps', 'gif', 'jpeg', 'jpg', 'pjpeg', 'png', 'svg', 'tiff', 'webm', 'webp'`.
-   You can extend this list by adding your formats on the bottom:

```yaml
pimcore:
    assets:
        thumbnails:
            allowed_formats:
                - "avif"
                - "eps"
                - "gif"
                - "jpeg"
                - "jpg"
                - "pjpeg"
                - "png"
                - "svg"
                - "tiff"
                - "webm"
                - "webp"
                - "pdf" # Add your desired format here
```

-   High resolution scaling factor for image thumbnails has now been limited to a maximum of `5.0`. If you need to scale an image more than that, you can use the `max_scaling_factor` option in the configuration.

```yaml
pimcore:
    assets:
        thumbnails:
            max_scaling_factor: 6.0
```

## Pimcore 11.2.0

### Elements

#### [Documents]:

-   Using `outputFormat` config for `Pimcore\Model\Document\Editable\Date` editable is deprecated, use `outputIsoFormat` config instead.
-   Service `Pimcore\Document\Renderer\DocumentRenderer` is deprecated, use `Pimcore\Document\Renderer\DocumentRendererInterface` instead.
-   Page previews and version comparisons can now be rendered using Gotenberg v8.
    To replace Headless Chrome, upgrade to Gotenberg v8 and upgrade the client library: `composer require gotenberg/gotenberg-php:^2`

#### [Data Objects]:

-   Methods `getAsIntegerCast()` and `getAsFloatCast()` of the `Pimcore\Model\DataObject\Data` class are deprecated now.
-   All algorithms other than`password_hash` used in Password Data Type are now deprecated, please use `password_hash` instead.
-   `MultiSelectOptionsProviderInterface` is deprecated, please use `SelectOptionsProviderInterface` instead.

---

### General

#### [Localization]

-   Services `Pimcore\Localization\LocaleService` and `pimcore.locale` are deprecated, use `Pimcore\Localization\LocaleServiceInterface` instead.

#### [Navigation]

-   Add rootCallback option to `Pimcore\Navigation\Builder::getNavigation()`

#### [Symfony]

-   Bumped Symfony packages to "^6.4".

#### [Value Objects]

-   Added new self validating Value Objects:
    -   `Pimcore\ValueObject\String\Path`
    -   `Pimcore\ValueObject\Integer\PositiveInteger`
    -   `Pimcore\ValueObject\Collection\ArrayOfBoolean`
    -   `Pimcore\ValueObject\Collection\ArrayOfIntegers`
    -   `Pimcore\ValueObject\Collection\ArrayOfPositiveIntegers`
    -   `Pimcore\ValueObject\Collection\ArrayOfStrings`

> [!WARNING]  
> For [environment variable consistency purposes](https://github.com/pimcore/pimcore/issues/16638) in boostrap, please fix `public/index.php` in project root by moving `Bootstrap::bootstrap();` just above `$kernel = Bootstrap::kernel()` line instead of outside the closure.
> Alternatively can be fixed by appling this [patch](https://patch-diff.githubusercontent.com/raw/pimcore/skeleton/pull/183.patch)
>
> You may also need to adjust your `bin/console` to the latest version of the skeleton: https://github.com/pimcore/skeleton/blob/2025.x/bin/console

## Pimcore 11.1.0

### Elements

#### [All]:

-   Properties are now only updated in the database with dirty state (when calling `setProperties` or `setProperty`).
-   Added hint for second parameter `array $params = []` to `Element/ElementInterface::getById`
-   `Pimcore\Helper\CsvFormulaFormatter` has been deprecated. Use `League\Csv\EscapeFormula` instead.

#### [Assets]:

-   Asset Documents background processing (e.g. page count, thumbnails & search text) can be disabled with config:
    ```yaml
    pimcore:
        assets:
            document:
                thumbnails:
                    enabled: false #disable generating thumbnail for Asset Documents
                process_page_count: false #disable processing page count
                process_text: false #disable processing text extraction
                scan_pdf: false #disable scanning PDF documents for unsafe JavaScript.
    ```
-   Video Assets spherical metadata is now calculated in the backfground instead of on load.

#### [Data Objects]:

-   Property `$fieldtype` of the `Pimcore\Model\DataObject\Data` class is deprecated now. Use the `getFieldType()` method instead.
-   Method `getSiblings()` output is now sorted based on the parent sorting parameters (same as `getChildren`) instead of alphabetical.
-   Input fields `CheckValidity` checks the column length.

#### [Documents]:

-   Removed `allow list` filter from `Pimcore\Model\Document\Editable\Link` to allow passing any valid attributes in the config.
-   Property `Pimcore\Navigation\Page::$_defaultPageType` is deprecated.

---

### General

#### [Authentication]:

The tokens for password reset are now stored in the DB and are one time use only (gets expired whenever a new one is generated or when consumed).

-   [Static Page Generator]: Static pages can be generated based on sub-sites main domain using below config:
    ```yaml
    pimcore:
        documents:
            static_page_router:
                use_main_domain: true #generates pages in path /public/var/tmp/pages/my-domain.com/en.html
    ```
    and adapting NGINX config:
    ```nginx
    map $args $static_page_root {
        default                                 /var/tmp/pages/$host;
        "~*(^|&)pimcore_editmode=true(&|$)"     /var/nonexistent;
        "~*(^|&)pimcore_preview=true(&|$)"      /var/nonexistent;
        "~*(^|&)pimcore_version=[^&]+(&|$)"     /var/nonexistent;
    }
    map $uri $static_page_uri {
        default                                 $uri;
        "/"                                     /%home;
    }
    ```

#### [Core Cache Handler]:

-   Remove redundant cache item tagging with own key.

#### [Installer]:

-   Passing `--install-bundles` as empty option now installs the required bundles.

#### [Maintenance Mode]:

-   Maintenance mode check is handled via `tmp_store` in database. Using maintenance mode files is deprecated.
-   Deprecated following maintenance-mode methods in `Pimcore\Tool\Admin`:
    -   `activateMaintenanceMode`, use `MaintenanceModeHelperInterface::activate` instead.
    -   `deactivateMaintenanceMode`, use `MaintenanceModeHelperInterface::deactivate` instead.
    -   `isInMaintenanceMode`, use `MaintenanceModeHelperInterface::isActive instead.
    -   `isMaintenanceModeScheduledForLogin`, `scheduleMaintenanceModeOnLogin`, `unscheduleMaintenanceModeOnLogin` will be removed in Pimcore 12.

---

## Pimcore 11.0.7

-   Putting `null` to the `Pimcore\Model\DataObject\Data::setIndex()` method is deprecated now. Only booleans are allowed.

---

## Pimcore 11.0.0

### API

#### [General] :

-   **Attention:** Added native php types for argument types, property types, return types and strict type declaration where possible. Double check your classes which are extending from Pimcore classes and adapt if necessary.

#### [Bootstrap] :

-   Relying on `Pimcore\Bootstrap::bootstrap()` for autoloading classes will not work anymore.
-   Removed unused constant `PIMCORE_APP_BUNDLE_CLASS_FILE`

#### [Events] :

-   Event `pimcore.element.note.postAdd` has been removed. Use `pimcore.note.postAdd` instead. Note: The event type changed from `ElementEvent` to `ModelEvent`.
-   Report Event `pimcore.admin.reports.save_settings` has been renamed to `pimcore.reports.save_settings`.
-   Moved `SEARCH_LIST_BEFORE_FILTER_PREPARE`, `SEARCH_LIST_BEFORE_LIST_LOAD`, `SEARCH_LIST_AFTER_LIST_LOAD`, `QUICKSEARCH_LIST_BEFORE_LIST_LOAD` and `QUICKSEARCH_LIST_AFTER_LIST_LOAD` events from `Pimcore\Bundle\AdminBundle\Event\AdminEvents` to `Pimcore\Bundle\SimpleBackendSearchBundle\Event\AdminSearchEvents`.
-   `AdminEvents::ELEMENT_PERMISSION_IS_ALLOWED` has been renamed to `Pimcore\Event\ElementEvents::ELEMENT_PERMISSION_IS_ALLOWED`.

#### [Installer] :

-   Removed `--ignore-existing-config` option from the `pimcore:install` command. The `system.yaml` file is not used anymore and therefore this flag became obsolete.
-   Changed the return type of `Pimcore\Extension\Bundle\Installer\InstallerInterface::getOutput` to `BufferedOutput | NullOutput`.
-   Adding `BundleSetupEvent` Event. Bundles that are available for installation can be customized in the installing process via an Eventlistener or EventSubscriber.
-   Bundles can be added and removed. You can set a flag if you want to recommend the bundle.

#### [Logging] :

-   Removed constant `PIMCORE_PHP_ERROR_LOG`
-   Bumped `monolog/monolog` to [^3.2](https://github.com/Seldaek/monolog/blob/main/UPGRADE.md#300) and `symfony/monolog-bundle` to [^3.8](https://github.com/symfony/monolog-bundle/blob/master/CHANGELOG.md#380-2022-05-10) (which adds support for monolog v3). Please adapt your custom implementation accordingly, eg. log records are now `LogRecord` Objects instead of array.
-   Removed the ability to use the `pimcore_log` GET parameter.

#### [Miscellaneous] :

-   Marked `Pimcore\Model\User\AbstractUser` and `Pimcore\Model\User\UserRole` classes as abstract.
-   Marked `Pimcore\File` as internal. This class shouldn't be used anymore, use `Symfony\Component\Filesystem` instead.

#### [Further Removed API Features] :

-   Removed `getChilds`, `setChilds` and `hasChild` use `getChildren`, `setChildren` and `hasChildren` instead.
-   Removed PhpArrayTable class
-   Removed deprecated `PhpArrayFileTable`.
-   Removed `Pimcore\Db\Helper::insertOrUpdate()` method, please use `Pimcore\Db\Helper::upsert()` instead.
-   Removed deprecated `Pimcore\Db\ConnectionInterface` interface, `Pimcore\Db\Connection` class and `Pimcore\Db\PimcoreExtensionsTrait` trait.
-   Removed `JsonListing`, please see [#12877](https://github.com/pimcore/pimcore/pull/12877) for details.
-   Deprecated MissingDependencyException has been removed.
-   Removed deprecated getMasterRequest() in favor of getMainRequest().
-   Removed the deprecated method `Kernel::getRootDir()`, use `Kernel::getProjectDir()` instead.
-   Removed methods `Pimcore\Tool\Admin::isExtJS6()`, `\Pimcore\Tool\Admin::getLanguageFile()`, `\Pimcore\Tool::exitWithError()`.
-   Removed the following methods from `Pimcore\File`: `mkdir`, `put`, `getFileExtension`, `setDefaultMode`, `getDefaultMode`, `setDefaultFlags` and `rename`.

#### [Further relevant Third Party Dependency Upgrades] :

-   Bumped `friendsofsymfony/jsrouting-bundle` to version `^3.2.1`
-   Bumped Symfony packages to "^6.2".
-   Cleanup unused Symfony packages from composer.json, eg. `form`, `web-link`, see also [#13097](https://github.com/pimcore/pimcore/pull/13097)
-   Bumped `mjaschen/phpgeo` to "^4.0".
-   Bumped `codeception/codeception` version to ^5.0. Now, Pimcore is using a new directory structure for tests (Codeception 5 directory structure). For details, please see [#13415](https://github.com/pimcore/pimcore/pull/13415)
-   Bumped `matomo/device-detector` to ^6.0.
-   Bumped minimum requirement of `presta\sitemap-bundle` to `^3.3`, dropped support for `v2` and removed related BC Layer.
-   Bumped `league/flysystem-bundle` minimum requirement to ^3.0 (which introduces `directoryExists()`,`has()` methods and fixes support for `directory_visibility` configuration option). Please bump the Flysystem Adapters requirement accordingly to `^3.0` in your project `composer.json`.

---

### Admin UI

#### [General] :

-   Removed `adminer` as built-in database management tool.
-   Removed deprecated Admin Event classes: `Pimcore\Event\Admin\*`, `Pimcore\Event\AdminEvents`, `Pimcore\Event\Model\*`.
-   Changed the navigation building process. It is easier to add main and submenus. For details please see [Adding Custom Main Navigation Items](https://pimcore.com/docs/platform/Pimcore/Extending_Pimcore/Bundle_Developers_Guide/Event_Listener_UI#adding-custom-main-navigation-items)

#### [Authentication] :

-   Removed support old authentication system
-   Removed BruteforceProtection, use Symfony defaults now
-   Removed PreAuthenticatedAdminToken
-   Admin Login Events
    -   Removed `AdminEvents::LOGIN_CREDENTIALS` (`pimcore.admin.login.credentials`) event. Use `Pimcore\Bundle\AdminBundle\Event\Login\LoginCredentialsEvent` instead.
    -   Removed `AdminEvents::LOGIN_FAILED` (`pimcore.admin.login.failed`) event. Use `Symfony\Component\HttpFoundation\Request\LoginFailureEvent` instead.
-   Removed Pimcore Password Encoder factory, `pimcore_admin.security.password_encoder_factory` service and `pimcore.security.factory_type` config.
-   Removed deprecated method `Pimcore\Bundle\AdminBundle\Security\User::getUsername()`, use `getIdentifier()` instead.
-   Deprecated method `Pimcore\Tool\Authentication::authenticateHttpBasic()` has been removed.
-   Deprecated method `Pimcore\Tool\Authentication::authenticatePlaintext()` has been removed.

#### [JS] :

-   Packaged some JS libraries with encore
-   Removed deprecated JS functions (`ts()` and `pimcore.helpers.addCsrfTokenToUrl()`)
-   Removed Plugin Broker BC layer for JS events

#### [Security] :

-   Enabled Content Security Policy by default.
-   Implemented Symfony HTML sanitizer for WYSIWYG editors. Please make sure to sanitize your persisted data with help of this [script](https://gist.github.com/dvesh3/0e585a16dfbf546bc17a9eef1c5640b3).
    Also, when using API to set WYSIWYG data, please pass encoded characters for html entities `<`,`>`, `&` etc.
    The data is encoded by the sanitizer before persisting into db and the same encoded data will be returned by the API. For configuration details see also [WYSIWYG config](../../01_Documents/02_Templates/03_Editables/40_WYSIWYG.md#extending-symfony-html-sanitizer-configuration)

---

### Bundles

#### [Bundles General] :

-   Removed support for loading bundles through `extensions.php`.
-   Removed Extension Manager(`Tools -> Bundles & Bricks` option) from Admin UI.
-   Removed commands: `pimcore:bundle:enable`, `pimcore:bundle:disable`.
-   Removed `dontCheckEnabled` config support from Areablock editable.
-   The default behaviour of asset install and `Composer::installAssets` is changed, which means that the files (like css, js) will be copied instead of symlinked. So, you have to run the command `bin/console assets:install` for every change. Behavior can be adapted in `composer.json` as follows:

```json
"extra": {
  "symfony-assets-install": "relative"
}
```

#### [Extracted Core Functionality] :

-   Functionality that was moved into its own bundle inside pimcore/pimcore repository and needs to be enabled during Pimcore install or in `config/bundles.php`:

    -   [Application Logger] Application logger has been moved into `PimcoreApplicationLoggerBundle`. Please pay attention to the new namespaces for the classes from this bundle.
    -   [CustomReports] have been moved into PimcoreCustomReportsBundle
        -   Config `pimcore:custom_reports` has been removed, please use `pimcore_custom_reports:` in the PimcoreCustomReportsBundle insteand.
    -   [Glossary] has been moved into PimcoreGlossaryBundle
        -   `pimcoreglossary()` tag has been removed, please use the `pimcore_glossary` twig filter.
            -   Config `pimcore:glossary` has been removed, please use `pimcore_glossary:` in the PimcoreGlossaryBundle instead.
    -   [Search] has been moved into PimcoreSimpleBackendSearchBundle

        -   The search functionality has been extracted to its own bundle (`PimcoreSimpleBackendSearchBundle`)
        -   The `pimcore:search-backend-reindex` command has been moved to the search bundle
        -   Search icons all over Pimcore won't be available without the search bundle
        -   The inline search feature for some relations won't be available without the search bundle
        -   The "advanced" GDPR search has also been moved. We provide a basic search to cover the fundamental functionality if the search bundle isn't available.
        -   The asset, object, document and quick search have been moved to the search bundle
        -   All backend-search related files have been moved to the search bundle (please check custom implementations if you rely on any backend-search component!)
        -   Added additional messenger transport for backend search (`pimcore_search_backend_message`)
        -   Moved `FullTextIndexOptimizeTask` command to SimpleBackendSearchBundle. According to that the namespace changed from `Pimcore\Maintenance\Tasks\FullTextIndexOptimizeTask` to `Pimcore\Bundle\SimpleBackendSearchBundle\Task\Maintenance\FullTextIndexOptimizeTask`.

    -   [SEO] Document Editor, Redirects, Sitemaps, robots.txt and HTTP Errors has been moved into PimcoreSeoBundle
    -   [Staticroutes] has been moved into PimcoreStaticRoutesBundle - Config `pimcore:staticroutes:` has been removed, please use `pimcore_static_routes:` in the PimcoreStaticRoutesBundle instead.

        -   [UUID] has been moved into PimcoreUuidBundle

            -   Config `pimcore:general:instance_identifier` has been removed, please use `pimcore_uuid:instance_identifier` in the PimcoreUuidBundle instead. Please run `bin/console config:dump pimcore_uuid` to see more about the instance identifier config after installing the bundle.

        -   [WordExport] has been moved into PimcoreWordExportBundle

    -   [Xliff Translation] Import/Export and related Events have been moved into PimcoreXliffBundle. Please check and adapt the Events' namespaces.
    -   [WYSIWYG-Editor] The default editor changed from `CKEditor` to `TinyMCE` and has been moved into PimcoreTinymceBundle. Please adapt custom configuration and [extend](https://pimcore.com/docs/platform/Pimcore/Documents/Editables/WYSIWYG#extending-symfony-html-sanitizer-configuration) the html sanitizer for supporting the required html elements in wysiwyg editor.

-   Functionality that was moved into its own bundle and own repository and needs to installed via composer as well as activated in `config/bundles.php`:
    -   [AdminBundle] Admin Bundle has been moved to `pimcore/admin-ui-classic-bundle` package.
        -   Please require in your project composer.json file and register the bundle in Kernel:
            ```php
            public function registerBundlesToCollection(BundleCollection $collection): void
            {
                // pimcore bundles
                $collection->addBundle(new \Pimcore\Bundle\AdminBundle\PimcoreAdminBundle\PimcoreAdminBundle(), 60);
            }
            ```
            -   Removed deprecated methods `getTranslator()`, `getBundleManager()` and `getTokenResolver()` from the `Pimcore\Bundle\AdminBundle\Controller\AdminController`
    -   [System Info & Tools] Php Info and Opcache Status has been moved into `pimcore/system-info-bundle` package.
    -   [File Explorer] System File explorer has been moved to `pimcore/file-explorer-bundle` package.
    -   [Web2Print] has been moved to `pimcore/web-to-print-bundle` package.
        -   Config `pimcore:documents:web_to_print` has been removed, please use `pimcore_web_to_print` in the PimcoreWebToPrintBundle instead.
        -   Print related Events have been moved into PimcoreWebToPrintBundle. Please check and adapt the Events' namespaces.
        -   Deprecated HeadlessChrome Processor has been removed. Please use Chromium Processor instead.
        -   Deprecated WkHtmlToPdf Processor has been removed.
        -   Introducing Web2print processor `Chromium` that use `chrome-php/chrome` (same as the page previews), as replacement of HeadlessChrome processor which required NodeJS.
    -   [Personalization and targeting] has been moved to `pimcore/personalization` package.
        -   Config `pimcore:targeting:` has been removed, please use `pimcore_personalization.targeting` in the PimcorePersonalizationBundle instead.
        -   Targeting is now using the opt-in approach and will not be enabled by default. Add following config to enable it:
        ```yaml
        pimcore_personalization:
            targeting:
                enabled: true
        ```
    -   [Google Marketing] has been moved to `pimcore/google-marketing-bundle` package.
        -   Config `pimcore:services:google` has been removed, please use `pimcore_google_marketing` in the PimcoreGoogleMarketingBundle instead.
        -   [Google] Classes Google\Cse and Google\Cse\Item have been removed.
    -   [Newsletter] has been moved to `pimcore/newsletter-bundle` package.
        -   Config `pimcore:newsletter` has been removed, please use `pimcore_newsletter` in the PimcoreNewsletterBundle instead.
        -   Newsletter related Events have been moved into PimcoreNewsletterBundle. Please check and adapt the Events' namespaces.
        -   Service ids changed from `pimcore.newsletter` to `pimcore_newsletter` e.g. `pimcore_newsletter.document.newsletter.factory.default`

### Core

#### [Commands] :

-   Removed `webmozarts/console-parallelization` dependency to make parallelization optional. If you still want to use parallelization for console commands, please add the dependency to your own `composer.json`.
-   Removed the deprecated `Parallelization::configureParallelization()` method.
-   Removed the deprecated trait `ConsoleCommandPluginTrait`.

#### [Configuration] :

-   `Pimcore\Config\Config` has been removed, see [#12477](https://github.com/pimcore/pimcore/issues/12477). Please use the returned array instead, e.g.
    ```php
    $web2printConfig = Config::getWeb2PrintConfig();
    $web2printConfig = $web2printConfig['chromiumSettings'];
    ```
-   Removed legacy callback from LocationAwareConfigRepository. Therefore, configurations in the old php file format are not supported anymore.
-   Removed setting write targets and storage directory in the environment file. Instead, use the symfony config.
-   Renamed default directories from `image-thumbnails` and `video-thumbnails` to `image_thumbnails` and `video_thumbnails`.
-   Removed deprecated services/aliases: `Pimcore\Templating\Renderer\TagRenderer`, `pimcore.cache.adapter.pdo`, `pimcore.cache.adapter.pdo_tag_aware`
-   Rename config files from `*.yml` to `*.yaml`. Note that we now use `system_settings.yaml` as config file and not `system.yml`
-   System Settings are now implementing the LocationAwareConfigRepository.
-   The config node `pimcore.admin` and related parameters are moved to AdminBundle directly under `pimcore_admin` node. Please adapt your parameter usage accordingly eg. instead of `pimcore.admin.unauthenticated_routes`, it should be `pimcore_admin.unauthenticated_routes`
-   The deprecated config node `pimcore.error_handling` and the related parameter `pimcore.response_exception_listener.render_error_document` was removed.
-   Moved `hide_edit_image` & `disable_tree_preview` configs from `pimcore` to `pimcore_admin` section.
-   Recommended and default format for storing the valid languages in `system_settings.yaml` is now an array, for example:
    -   en
    -   de

```yaml
pimcore:
    general:
        valid_languages:
            - en
            - de
```

#### [CoreBundle] :

-   Please update CoreBundle config resource path from `@PimcoreCoreBundle/Resources/config/...` to `@PimcoreCoreBundle/config/..` in your project configurations.
-   Priority of `PimcoreCoreBundle` has been changed to `-10` to make sure that it is loaded after default bundles.

#### [Environment] :

-   Removed `symfony/dotenv` dependency to make loading of `.env` files optional. please add the requirement to your composer.json, if you still want to use `.env` files.
-   Removed `PIMCORE_SKIP_DOTENV_FILE` environment var support. You still can use environment specific file like `.env.test` or `.env.prod` for environment specific environment variables.

#### [Gotenberg] :

-   Introducing support for [Gotenberg](https://gotenberg.dev/) as PDF generation, conversion, merge etc.. tool
-   [Asset] Added adapter (as alternative to LibreOffice) for preview generation of supported document type assets and set it as default adapter.
-   [Web2Print] Added settings option, configuration and processor for PDF preview and generation

#### [Maintenance] :

-   Removed `--async` & `--force` option from `pimcore:maintenance` command. Please make sure to setup to `messenger:consume pimcore_maintenance` independent

#### [Migrations] :

-   Removed `executeMigrationsUp` from `Pimcore\Composer`.
-   Pimcore does not run core migrations after `composer` update automatically anymore.
    Make sure that migrations are executed by running the command `bin/console doctrine:migrations:migrate --prefix=Pimcore\\Bundle\\CoreBundle`.

#### [Naming] :

-   Renamed master, blacklist and whitelist to main, blocklist, allowlist

#### [Permissions] :

-   Permission for DataObjects Classes has been structured in a more granular way to have more control. Field collections, objects bricks, classification stores and quantity value units now have their own permission.

#### [Sessions] :

-   Removed AdminSessionHandler and AdminSessionListener. The session is now handled by Symfony.
-   Removed `SessionConfiguratorInterface` & `SessionConfigurator` so services with tag `pimcore.session.configurator` will not register session bags anymore.
-   Removed parameter `pimcore.admin.session.attribute_bags`
-   TargetingSessionBagListener - changed the signature of `__construct`.
-   `AdminSessionHandler` requires session from request stack.
-   `EcommerceFrameworkBundle\SessionEnvironment` not loading from or storing into session in cli mode anymore.
-   `EcommerceFrameworkBundle\Tracking\TrackingManager` requires session from request stack.

---

### Ecommerce

#### [Ecommerce General] :

-   Ecommerce bundle has been moved into a package `pimcore/ecommerce-bundle`. If you wish to continue using the ecommerce framework, then please require the package in your composer.json and install it after enabling in `config/bundles.php`.
-   The constructor of the following services has been changed, please adapt your custom implementation accordingly:
    -   `IndexService\ProductList\DefaultMysql`, `IndexService\ProductList\DefaultFindologic`
    -   `IndexService\Worker\AbstractElasticSearch`, `IndexService\Worker\DefaultFindologic`, `IndexService\Worker\DefaultMysql`, `IndexService\Worker\OptimizedMysql`
    -   `IndexService\Config\AbstractConfig` and it's sub-classes.
    -   `Tracking\Tracker\Analytics\AbstractAnalyticsTracker` and it's sub-classes.
-   Ecommerce related Events have been moved. Please check and adapt the Events' namespaces.
-   [ClassDefinition\LinkGeneratorInterface] method signature has changed, instead of `Pimcore\Model\DataObject\Concrete` a `object` is used.
-   Elasticsearch 7 support was removed
-   Config option `es_client_params` in `index_service` was removed
-   Remove deprecated methods `check()` and `exists()` from class `Pimcore\Bundle\EcommerceFrameworkBundle\VoucherService\Reservation`

#### [IndexService] :

-   Please make sure to rebuild your product index to make sure changes apply accordingly (this is relevant for mysql and elasticsearch indices). As an alternative you could manually rename and remove `o_` from all index columns/fields.

#### [Product Interfaces] :

-   Changed return type-hints of `CheckoutableInterface` methods `getOSPrice`, `getOSPriceInfo`, `getOSAvailabilityInfo`, `getPriceSystemName`, `getAvailabilitySystemName`, `getPriceSystemImplementation`, `getAvailabilitySystemImplementation` to be non-nullable.

---

### Elements

#### [All] :

-   Added `setParentId`, `setType` and `setParent` methods to `Pimcore\Model\Element\ElementInterface`
-   Removed fallback to parent id 1, when an element with a non-existing parent id gets created.
-   Passing $force parameter as boolean is not valid anymore in `getById`, `getByPath`, `getElementById` methods. Instead, please pass it as an associative array ( eg.`['force' => true]`).
-   Changed method signature on `Pimcore\Model\Element\ElementInterface::save()`, this changes the `::save()` method on all classes (e.g. DataObjects and Pages) implementing the interface, including those inheriting from `Concrete`/`AbstractObject`, see [#13207](https://github.com/pimcore/pimcore/issues/13207)
-   Removed deprecated `getTotalCount()` method
-   Removed the deprecated `Pimcore\Model\Element\Service::getType()`, use `Pimcore\Model\Element\Service::getElementType()` instead.
-   `Element\Service::getValidKey()` strips all control/unassigned, invalid and some more special (e.g. tabs, line-breaks, form-feed & vertical whitespace) characters.
-   Removed deprecated `Pimcore\Model\Element\Service::getSaveCopyName()` method, please use the `Pimcore\Model\Element\Service::getSafeCopyName()` method instead.

#### [DataObjects][Assets][Documents] :

-   Datetime values for scheduled tasks, application logger and notifications are now displayed in the local timezone.

#### [DataObjects][Documents] :

-   Calling `getChildren/getSiblings` on `AbstractObject`, `Document` and `Asset` now returns unloaded listing. If the list is not traveresed immediately, then it is required to call `load()` explicitily.
-   Removed deprecated methods `getObject()` and `setObject()` on the classes `Pimcore\Model\Document\Link` and `Pimcore\Model\DataObject\Data\Link`, please use `getElement()` and `setElement()` instead.

---

### Assets

-   Refactored `Pimcore\Model\Asset::getMetadata` method to allow listing of all metadata entries filtered by a specific language. Prior this version, the language filter was only available when a specific metadata name was defined in the parameters. Added native type hints and related tests.
-   Removed the deprecated `marshal()/unmarshal()` methods for metadata, use `normalize()/denormalize()` methods instead.
-   Removed the deprecated `Import from Server` and `Import from URL` options.
-   Asset/Asset Thumbnail Update messages are now routed to different queue
-   Removed VR Preview. For details please see [#14111](https://github.com/pimcore/pimcore/issues/14111)
-   Image thumbnails: Removed support for using custom callbacks for thumbnail transformations.
-   Removed loading assets via fixed namespace only. Custom Asset Types can be configured.
-   Thumbnails: improved method signature for `$thumbnail->getPath()`. You may now pass options as array `$thumbnail->getPath(["deferredAllowed" => true, "frontend" => false]);`
-   Removed deprecated property `Pimcore\Model\Asset::$types`, use `getTypes()` instead

#### [Image Optimizer] :

-   Removed all the Image Optimizer services (e.g. PngCrushOptimizer, JpegoptimOptimizer etc.) as image optimization is done by the new package spatie/image-optimizer.

#### [WebDAV] :

-   WebDAV url has been changed from `https://YOUR-DOMAIN/admin/asset/webdav` to `https://YOUR-DOMAIN/asset/webdav`

    As result of this change, the following changes are required in your nginx configuration:

    ```
    # Assets
    ....
    location ~* ^(?!/admin)(.+?)....
    ```

    New:

    ```
    # Assets
    ....
    location ~* ^(?!/admin|/asset/webdav)(.+?)....
    ```

---

### Data Objects

-   Remove "generate type declarations" in class definitions
-   Removed method_exists bc layer, please use the corresponding interfaces instead. For details please see [#9571](https://github.com/pimcore/pimcore/issues/9571)
-   `isEqual()` for advanced relational field types does not check for type equality of meta fields anymore, see [#12595](https://github.com/pimcore/pimcore/pull/12595)
-   Added return types to setter methods. For details see [#12185](https://github.com/pimcore/pimcore/issues/12185)
-   Alias `ReverseManyToManyObjectRelation` removed, please use `ReverseObjectRelation` instead.
-   Changed default behaviour: getByXXX methods on `Concrete` class now returns objects and variants if nothing else is specified.
-   Changed `$objectTypes` default value to include variants in certain scenarios.
-   Removed deprecated preview url in class editor.
-   Removed sql filter functionality for data object grid
-   Loading non-Concrete objects with the Concrete class is no longer possible
-   Removed setter functions for calculated values, since they weren´t used anyway.
-   Removed `o_` prefix for data object properties and database columns.
-   Due to the removal of the `o_` prefix the property names `classTitle`, `hasChildren`, `siblings`, `hasSiblings`, `childrenSortBy`, `childrenSortOrder`, `versionCount`, `dirtyLanguages` and `dirtyFields`
-   Text data types now set their corresponding database columns to `null` instead of `''` (empty string) when empty.
-   Method `Concrete::getClass()` throws NotFoundException if class is not found for an object.
-   Change type hints of `Pimcore\Model\DataObject\QuantityValue\QuantityValueConverterInterface::convert()`:
    ```php
    public function convert(QuantityValue $quantityValue, Unit $toUnit): QuantityValue;
    ```
    ```php
    public function convert(AbstractQuantityValue $quantityValue, Unit $toUnit): AbstractQuantityValue;
    ```
-   Added global language switcher for localized fields
-   Added new helper inheritance helper function `DataObject\Service::useInheritedValues`
-   It's now possible to drop a video asset directly into an video editable in class
-   Removed Button control for DataObjects layout definition.

#### [Class Definitions] :

-   Class Resolver does not catch exceptions anymore.

#### [ClassSavedInterface] :

-   Removed `method_exists` bc layer. Please add the corresponding `ClassSavedInterface` interface to your custom field definitions. For more details check the 10.6.0 patch notes.

#### [CSV Export] :

-   Changed encoding of table data-types to `json_encode` from `base64_encoded`.

#### [CustomLayouts] :

-   Removed command `pimcore:deployment:custom-layouts-rebuild` as CustomLayouts are migrated to LocationAwareConfigRepository.

#### [Relations] :

-   Add possibility to inline download asset from relations
-   Add confirm dialog to empty button of relations and add possibility to disable clear relations in the class layout.

#### [UrlSlug] :

-   Removed `index` column and `index` index from `object_url_slugs` table as it was not being used anywhere.
-   Allow processing unpublished fallback document is now default behaviour, removed the related configuration options and usages (`allow_processing_unpublished_fallback_document`, `ElementListener::FORCE_ALLOW_PROCESSING_UNPUBLISHED_ELEMENTS`). For details, please see [#10005](https://github.com/pimcore/pimcore/issues/10005#issuecomment-907007745)

---

### Documents

-   Removed the functionality to input `metadata` html tags in Settings section of the document.
-   Removed `$types` property from `Pimcore\Model\Document`. Use `getTypes` method instead.
-   Removed `pimcore:document:types` from config. The types will be represented by the keys of the `type_definitions:map`
-   Removed deprecated `Pimcore\Routing\Dynamic\DocumentRouteHandler::addDirectRouteDocumentType()` method, please use the `pimcore.documents.type_definitions.map.%document_type%.direct_route` config instead.
-   Added `pimcore:documents:cleanup` command to remove documents with specified types and drop the related document type tables, useful in the cases like the removal of headless documents or web2print page/containers after uninstallation, see [Documents](../../01_Documents/14_Working_with_Documents_via_PHP_API.md#cleanup-document-types)
-   Removed the `attributes` field from the link editable.
-   Deprecated WkHtmlToImage has been removed.
-   Added a second boolean parameter `$validate` to the setContentMainDocumentId() method. This will restrict the option to set pages as content main documents to each other. For details, please see [#12891](https://github.com/pimcore/pimcore/issues/12891)
-   Refactored `pimcore.documents.valid_tables` to be an option under each document type definition (eg. `pimcore.documents.type_definitions.map.%document_type%.valid_table`) instead of an own array node
-   Moving a document in the tree no longer opens the redirect prompt asking to create redirects. Creating a redirect is now configurable with `pimcore:redirects:auto_create_redirects`. This config includes URLSlugs and Pretty URLs.

```yaml
pimcore_seo:
    redirects:
        auto_create_redirects: true
```

-   Configuration of document types has changed. Now it is possible to change the navigational behavior and more of each document type in the configuration.

```yaml
documents:
    type_definitions:
        map:
            page:
                class: \Pimcore\Model\Document\Page
                translatable: true
                valid_table: "page"
                direct_route: true
                translatable_inheritance: true
                children_supported: true
                only_printable_childrens: false
                predefined_document_types: true
```

#### [Areabricks] :

-   The default template location of `AbstractTemplateAreabrick` is now `TEMPLATE_LOCATION_GLOBAL`.

#### [Controllers] :

-   Removed deprecated `SensioFrameworkExtraBundle` which affects the following:
    -   `@Template` annotation must be replaced with `#[Template]` attribute. Template guessing based on controller::action is not supported anymore.
    -   `@ResponseHeader` annotation must be replaced with `#[ResponseHeader]` attribute. Removed deprecated `Pimcore\Controller\Configuration\ResponseHeader`.
    -   `@ParamConverter` annotation must be replaced with `#[DataObjectParam]` attribute.
-   `FrontendController::renderTemplate()`: Changed the visibility to `protected`.

#### [Chromium] :

-   Added support to run chromium in Docker container and work via websocket for web2print and page previews, along of running it by a local binary.

#### [DocType] :

-   staticGeneratorEnabled is now a boolean instead of an integer

#### [Document Editables] :

-   Removed method_exists bc layer for `getDataEditmode()`, `rewriteIds()` & `load()`, please use the corresponding interfaces `EditmodeDataInterface`, `IdRewriterInterface` & `LazyLoadingInterface` instead.

#### [Navigation] :

-   Calling the method `Pimcore\Navigation\Builder::getNavigation()` using extra arguments is
-   Methods `Pimcore\Navigation::setDefaultPageType`, `Pimcore\Navigation::getDefaultPageType`, `Pimcore\Navigation\Container::_sort() and `Pimcore\Navigation\Page::\_normalizePropertyName()` have been marked as internal.

#### [Sites] :

-   Calling absolute path from a site is not possible anymore. If the absolute path is called, a 404 error will be returned instead.
-   Default Site Id has been updated from `default` to `0`. Please update configs using default site id accordingly.

#### [Video Editable] :

-   Removed [deprecated and legacy `<iframe>` attributes](https://developer.mozilla.org/en-US/docs/Web/HTML/Element/iframe): `frameborder`, `webkitAllowFullScreen`, `mozallowfullscreen`, and `allowfullscreen` for YouTube, Vimeo, and DailyMotion embeds.

---

### Infrastructure

#### [PHP Options] :

-   Removed setting following options: `memory_limit`, `max_execution_time`, `max_input_time` and `display_errors`

#### [PHP] :

-   The minimum supported PHP version is now 8.1 and added support for 8.2

#### [Symfony] :

-   Replace deprecated `Symfony\Component\HttpFoundation\RequestMatcher` with `Symfony\Component\HttpFoundation\ChainRequestMatcher`

---

### Tools

#### [Application Logger] :

-   Removed deprecated `PIMCORE_LOG_FILEOBJECT_DIRECTORY` constant, since flysystem is used to save/get fileobjects. Please make sure to adapt your code and migrate your fileobjects manually.
-   Table names of archive tables are now named with year-month rather than month-year see [#8237](https://github.com/pimcore/pimcore/issues/8237).

#### [Cache] :

-   Removed `psr/simple-cache` dependency, due to the lack of usage in the Core.
-   Responses containing a header `Cache-Control: no-store` will no longer be cached by the full page cache.
-   Removed the `Pimcore\Cache\Runtime` cache helper and `Pimcore\Cache\RuntimeCacheTrait`. The runtime cache is now handled by `Pimcore\Cache\RuntimeCache`.

#### [Console] :

-   Methods `execInBackgroundUnix` & `execInBackgroundWindows` visibility changed from `protected` to `private` and for `getSystemEnvironment` from `public` to `private`.

#### [Email] :

-   Removed the deprecated methods setBodyHtml(), setBodyText(), createAttachment() and setSubject(). Use html(),
-   Bumped `league/html-to-markdown` to ^5.1.

#### [Translations] :

-   Translations Domains needs to be registered in order to be considered as valid. If you are using custom domains
    -   site_1
    -   site_2

```yaml
pimcore:
    translations:
        domains:
            - site_1
            - site_2
```

-   Added Symfony's html sanitizer to `\Pimcore\Model\Translation\Dao::save` method.

#### [Workflows] :

-   Removed classes Pimcore\Model\Workflow, Pimcore\Model\Workflow\Dao, Pimcore\Model\Workflow\Listing\Dao and Pimcore\Model\Workflow\Listing.

---

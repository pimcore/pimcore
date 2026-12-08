# Upgrade Notes

## Pimcore 2026.3.9

### [Email]
- [Security] When a `Pimcore\Mail` sends an Email document, the rendered output of the document is now final; it is no longer parsed and rendered as a Twig template again with the mail params. Placeholders like `{{ firstName }}` that editors type into the content of an Email document are still resolved, but only inside `input`, `textarea` and `wysiwyg` editables (also when they are part of snippets or areabricks). Each of these editables is resolved on its own, and the inserted param values are not rendered again. Twig syntax in any other part of the document output is now printed as it is, for example placeholders in link texts or in select, multiselect and table values, and Twig syntax that a document template printed as literal text. In the document template, access the params directly as template variables instead. Strings passed to `Pimcore\Mail::html()`, `text()` and `subject()` are still rendered once as Twig templates with the params; do not concatenate user input into them, pass it with `setParams()` instead.

### [WebDAV]
- [Security] WebDAV `LOCK` requests (new locks and refreshes) on `/asset/webdav` are now authorized. An existing asset requires the `publish` permission; a not yet existing resource (lock-null) requires `create` on its parent folder. Locks on folders (including the root) are only accepted with `Depth: 0`; `Depth: infinity` is refused, as is refreshing an existing recursive lock. Paths that Pimcore would normalize (e.g. containing `#`, `%` or other characters that are not valid in asset keys) cannot be locked. All denials answer `403` with the same message. Clients that lock folders recursively get `403`. Existing locks stay in the `webdav_locks` table; clear it after the update if needed.

### [Twig]
- [Security] Sandboxed templates (for example email bodies and Dynamic Text) can no longer call `uasort()`, `uksort()`, `setIteratorClass()` or `exchangeArray()` on `ArrayObject` / `ArrayIterator` instances. This includes the containers returned by `pimcore_placeholder()` and the `pimcore_head_*` / `pimcore_inline_script` helpers. The check is built into the sandbox security policy and also applies in allowlist mode and when `sandbox_security_policy.hard_blocked_method_patterns` is overridden. Normal use such as `append`, `prepend`, `set`, `toString`, `count` and iteration keeps working. Templates rendered outside the sandbox are not affected.

### [Data Objects]
- WYSIWYG links and images to elements the current backend user may not view are shown without their path.

### [Documents]
- [Security] When the static page router (`pimcore.documents.static_page_router.enabled`) is enabled, it no longer delivers the static page of a site document on a host that does not belong to that site, and no longer delivers request paths with relative segments (`.`, `..`), backslashes or NUL bytes. These requests are passed on to the regular routing, which delivers the main site document or a 404. A web server that delivers the static pages directly does not run this check: when you use sites, restrict the static pages of a site to its hosts as described in [Static Page Generator](../01_Documents/12_Static_Page_Generator.md#keep-the-static-pages-of-a-site-on-the-hosts-of-that-site). The new method `Pimcore\Tool\Frontend::getSiteIdForPath()` returns the id of the site a document path belongs to.
- [Security] With `pimcore.documents.editables.link_sanitizer.strict: true`, the URL policy now also applies to `Pimcore\Model\Document\Link::getHref()` and `getLink()`, and thus to navigations built from Link documents. A direct link with a rejected URL (e.g. `javascript:`) returns an empty href. `getRawHref()` and `getDirect()` still return the stored value. Nothing changes under the default (permissive) policy.

## Pimcore 2026.3.8

### [Assets]
- [Security] [Thumbnails] The file paths of the image thumbnail transformations `setBackgroundImage`, `addOverlay`, `addOverlayFit` and `applyMask` are now confined. Before, the adapters (`Pimcore\Image\Adapter\GD`, `Pimcore\Image\Adapter\Imagick`) read any file that the joined path pointed at, so a thumbnail configuration could draw a file from anywhere on the file system into the (publicly served) thumbnail. Now the file has to be located in the public web root (`PIMCORE_WEB_ROOT`, by default `public/`); anything else is ignored **without an error**, the transformation is skipped and the thumbnail is generated without it:

  | Transformation | Path is relative to | Before | Now |
  |----------------|---------------------|--------|-----|
  | `setBackgroundImage` (GD, Imagick) | the web root | any file, also outside of the web root via `..` | only files in the web root |
  | `addOverlay` (GD), `addOverlay` and `addOverlayFit` with a relative file path (Imagick), `applyMask` (Imagick) | the project root | any file, also outside of the project via `..` | only files in the web root (`public/...` keeps working) |
  | `addOverlay` and `addOverlayFit` with an **asset path** or asset id (Imagick) | the asset tree | works | unchanged |

  What stays the same: the notation of the paths, files below a symlinked directory in the web root (e.g. the bundle assets in `public/bundles/*` installed with `assets:install --symlink`), and a `..` that stays inside the web root (`/static/../img/a.png` is read as `/img/a.png`). The path is normalized before it is used; it is not resolved through symlinks. Details of the change:
  - **Files outside of the web root**, e.g. an overlay or mask in `templates/`, `assets/` or on a file system mounted outside of the project, are no longer applied. Move them into the web root, make them reachable through a symlink in the web root, or - for overlays on Imagick - reference them as assets. GD overlays and masks have no asset alternative.
  - A path that climbs above its root is rejected, a `\` is treated like a `/`, and a `..` is collapsed before the path is used, so `/bundles/foo/../x.png` always means `/bundles/x.png`, also if `bundles/foo` is a symlink (the file system would have resolved the `..` against the symlink's target).
  - `Imagick::addOverlay()` and `Imagick::addOverlayFit()` used to throw an `ImagickException` for a relative file path that could not be opened. For a path outside of the web root the overlay is now skipped silently instead.
  - A project with a `PIMCORE_WEB_ROOT` outside of the project root can no longer use overlays and masks given as relative file paths.
  - `Pimcore\Image\Adapter` has two new protected methods, `resolveConfinedPath()` and `resolvePublicFilePath()`; both are marked `@internal`, but an own adapter subclass that already declares methods with these names has to rename them.

  Before upgrading, review the thumbnail configurations of your project (Studio: *Asset Management > Image Thumbnails*; stored in `var/config/image_thumbnails/` or the settings store) for overlays, masks and background images that point outside of the web root.

### [Email]
- [Security] When a `Pimcore\Mail` sends an Email document, the rendered output of the document is now final; it is no longer parsed and rendered as a Twig template again with the mail params. Placeholders like `{{ firstName }}` that editors type into the content of an Email document are still resolved, but only inside `input`, `textarea` and `wysiwyg` editables (also when they are part of snippets or areabricks). Each of these editables is resolved on its own, and the inserted param values are not rendered again. Twig syntax in any other part of the document output is now printed as it is, for example placeholders in link texts or in select, multiselect and table values, and Twig syntax that a document template printed as literal text. In the document template, access the params directly as template variables instead. Strings passed to `Pimcore\Mail::html()`, `text()` and `subject()` are still rendered once as Twig templates with the params; do not concatenate user input into them, pass it with `setParams()` instead.

### [WebDAV]
- [Security] Requests to `/asset/webdav` by a user whose active flag is false are now rejected. The WebDAV server answers `401` with an HTTP Basic challenge, node lookups and moves fail with `403`. Before, only requests without any authenticated user were rejected, so deactivating a user did not revoke its WebDAV access.
- [Security] Add Pimcore's user checker to the `pimcore_webdav` firewall in your `config/packages/security.yaml`, so the active flag is also enforced during the HTTP Basic authentication itself (as the Studio firewall already does). With the user checker, WebDAV logins also update the user's last login date.
  ```yaml
  pimcore_webdav:
      pattern: ^/asset/webdav
      provider: pimcore_admin
      user_checker: Pimcore\Security\User\UserChecker
      http_basic: ~
  ```

### [Documents]
- [Security] [Static Page Generator] Static pages of documents with a pretty URL are now stored per site. Pretty URLs are relative to the site, so two sites can use the same one, and their static pages used to share one path: generating or removing the page of one site overwrote or deleted the page of the other. `StaticPageGenerator::getStoragePath()` now returns `/%site_<site id>/<pretty URL>.html` for a document with a pretty URL that belongs to a site, or `/<main domain of the site>/<pretty URL>.html` with `static_page_generator.use_main_domain: true` (before: the system main domain for every site). Documents without a pretty URL and documents outside of any site keep their path, so only installations with several sites, pretty URLs and static pages are affected. After the update, delete the old static pages (`public/var/tmp/pages`, or the configured `document_static` storage) and regenerate them (`bin/console pimcore:documents:generate-static-pages`): Pimcore no longer touches the old files, so a web server that delivers static pages directly keeps serving them. The web server rules do not find the new paths until the site prefix is added, Pimcore serves those pages meanwhile, see [Static Page Generator](../01_Documents/12_Static_Page_Generator.md#sites-and-pretty-urls).
- [Security] [Multiselect editable] Printing the editable directly (`{{ pimcore_multiselect("name") }}`, `Multiselect::frontend()`) now HTML-escapes every selected value before joining the values with a comma; before, the stored values were output as raw HTML. Values containing `&`, `<`, `>`, `"` or `'` therefore render as text, and code that splits or compares this string (e.g. `pimcore_multiselect("name")|split(',')`) receives the encoded form (`R&amp;D` instead of `R&D`) - read the values with `getData()` there, which still returns them unchanged. Templates that follow the documented `getData()` loop are unaffected. To get the previous raw output for trusted values, set the editable option `htmlspecialchars` to `false` (the same option the Input and Textarea editables have), see [Multiselect](../01_Documents/02_Templates/03_Editables/22_Multiselect.md#configuration).

### [Data Objects]
- [Security] Password fields inside a Block field (also inside localized fields within a Block) and Password keys of a classification store are now stored as a hash on save, like top-level Password fields. Before, these values were stored as plain text. After the save, the field holds the hash, so code that read the plain value back from such a field gets the hash now; use `password_verify()` to check a value. Values stored before the update stay in plain text until the object is saved again: save the affected objects again (or run a script that loads and saves them). Older versions of these objects keep the plain value; consider deleting those versions.
- [Security] [WYSIWYG data type] The data object `Wysiwyg` field now passes its value through the `pimcore.wysiwyg_sanitizer` HTML sanitizer when it is read, not only when it is saved to the database. Before, a draft version (saved as version or auto-save, which does not call `getDataForResource()`) kept its raw HTML and returned it unsanitized from the getter, e.g. in the Studio preview. This applies to the getters (also of Wysiwyg fields in localized fields, field collections, object bricks, blocks and the classification store), to the data sent to the editor (`getDataForEditmode()`) and to the diff preview in the versions view. What to check after the update:
  - Content that was sanitized by a regular save is returned as before. Content that never went through the current sanitizer configuration - values stored before the sanitizer existed, written directly to the database, set via setters or imports without a save, or saved under a more permissive sanitizer configuration - is now cleaned on output without being re-saved (for example `<script>`, event handler attributes such as `onerror`, and elements or attributes that are not in the allow list disappear). Extend `framework.html_sanitizer.sanitizers.pimcore.wysiwyg_sanitizer` if such markup is intended.
  - A project that replaces or decorates the sanitizer service (`html_sanitizer.sanitizer.pimcore.wysiwyg_sanitizer`) has to make sure it is idempotent (sanitizing already sanitized HTML returns it unchanged), because a saved value is sanitized again on every read.
  - The sanitizer now runs on every getter call of a Wysiwyg field.

### [Supported databases]
- [Supported databases] The minimum supported database server versions are raised to **MariaDB 10.11** (previously 10.3) and **MySQL 8.4** (previously 8.0), because MySQL 8.0 and MariaDB 10.6 and older have reached end of life. Pimcore is now tested against the LTS series MariaDB 10.11, 11.4, 11.8 and 12.3 and MySQL 8.4 and 9.7 (new). MySQL Innovation releases (9.0 - 9.6, 26.x) and MariaDB rolling releases are not tested and not supported. Update the database server before or together with the Pimcore update; see the System Requirements in the platform documentation.
- [Supported databases] `bin/console pimcore:system:requirements:check` now reports a warning (never an error, and the exit code stays `0`) when the database server is older than the minimum supported version. Pimcore does not block such installations, but they are no longer tested.
- [Supported databases] Doctrine DBAL resolves MySQL 9.x to its MySQL 8.4 platform and MariaDB 11.8 / 12.3 to their own platform classes. If the connection sets `serverVersion` (e.g. in `DATABASE_URL`), DBAL does not ask the server and uses that value instead, so keep it in sync with the actual server version after a database upgrade.

### [Transactions]
- [Transactions] `Pimcore\Model\Element\AbstractElement::retryableFunction()`, which `save()` and `delete()` of assets, documents and data objects used to retry on deadlocks, is deprecated and will be removed in Pimcore 2027.1. Core now uses the new `@internal` method `retryableTransaction()`; `retryableFunction()` keeps its signature and its behaviour, but triggers a deprecation. The difference: when such a call runs inside a transaction opened by your own code and the database server rolls that transaction back by itself (deadlock victim, or MariaDB >= 11.6.2 with `innodb_snapshot_isolation`, error 1020), `retryableFunction()` retries the operation outside of any transaction: the writes of the retry cannot be rolled back, the earlier writes of your transaction are lost, and the error that reaches your code is a confusing `SAVEPOINT ... does not exist`. `retryableTransaction()` does not retry then, restores DBAL's transaction nesting level and throws the original exception (e.g. `Doctrine\DBAL\Exception\DeadlockException`), so that your code can roll back and retry its own transaction. If a class extends an element class and overrides or calls `retryableFunction()`, migrate it to `retryableTransaction()`; note that `save()` and `delete()` of core no longer call `retryableFunction()`, so an override of it is not invoked by them anymore. Code which catches the exception and then commits anyway still loses the earlier writes of its transaction without an error, because the server has already rolled them back: roll back and retry the whole transaction instead.

### [Twig sandbox]
- [Security] Sandboxed renders can now be nested: when a sandboxed render (Dynamic Text layout, email subject or body) runs inside another one, the Twig sandbox stays enabled until the outermost render has finished. Before, the inner render disabled the sandbox for the rest of the outer template.
- [Security] `Pimcore\Model\DataObject\ClassDefinition\Layout` is now on the default `hard_blocked_method_patterns` of the Twig sandbox: sandboxed templates can no longer call methods starting with `set`, `enrich`, `render`, `add`, `remove`, `clear`, `delete`, `save`, `dump`, `update`, `create`, `trigger`, `rename`, `generate`, `rewrite`, `enable`, `disable`, `batch`, `import`, `lock`, `restore` or `flush` on layout elements (e.g. `layout.setHtml()` or `layout.enrichLayoutDefinition()` in a Dynamic Text template). Read-only getters such as `layout.getName()` keep working. Code that builds `Pimcore\Twig\Sandbox\SecurityPolicy` with an explicit `hardBlockedMethodPatterns` list should add this entry. See [Twig Sandbox Object & Function Access](../09_Development_Tools/03_Security_and_Authentication/07_Twig_Sandbox_Object_Access.md#content-model-mutation-methods).

### [Generic Execution Engine]

- **Faster and exact last job run lookup, new migration.** `JobRunRepositoryInterface::getLastJobRunByName()` read every job run with a pattern match on the serialized job,
  which became slow on tables with several hundred thousand job runs. It now uses a new column
  `generic_execution_engine_job_run.jobName` and an index on it. The column is not mapped in Doctrine; the new getter
  `JobRun::getJobName()` returns the name of the job.

  Migration `Pimcore\Bundle\GenericExecutionEngineBundle\Migrations\Version20261201000000` adds the column, fills it
  for existing job runs and adds the indexes `idx_gee_jobrun_jobname_moddate` and `idx_gee_jobrun_moddate`. Adding the
  column is instant, the indexes are created online and the fill runs in batches of 10 000 job runs. Measured on
  MariaDB 10.11, it takes about two minutes per 500 000 job runs. Fresh installations get the column and the indexes
  from the installer.

  Any DDL on this table waits for the lookups that are running and holds back writes of the Generic Execution Engine
  behind it (metadata lock). On large tables, pause the Copilot scheduler cron
  (`copilot:automation-action:scheduled-actions`) while the migration runs.

  Code that is deployed before the migration has run keeps working: the lookup falls back to the previous, slower
  query on the serialized job. Job runs created before the migration are filled by it; job names longer than 255
  characters are not stored and are always found through the slower query. The same applies to job runs written by code
  that was not yet updated while the migration ran.

  Behavior change: the lookup now matches the job's own name only. It no longer matches step names or the wildcards
  `%` and `_`, and names containing characters that are escaped in the stored job (for example `Feed/Sync` or `Äpfel`)
  are now found. For job runs with a stored `jobName`, the comparison is byte for byte, so names that differ in case,
  accents or trailing spaces are different names. Before the migration, and for job runs without a stored name, the lookup
  matches the serialized job with the table collation, which ignores case, accents and trailing spaces. Calling code
  that relied on a pattern or step name match gets different results.

- **Opt-in cleanup of old job runs.** Job runs can now be deleted automatically. The cleanup is off by default and changes nothing until you enable it:

  ```yaml
  pimcore_generic_execution_engine:
      cleanup:
          enabled: true
          older_than_days: 90   # integer >= 0 or null, 0 or null = no limit
          max_entries: 100000   # integer >= 0 or null, 0 or null = no limit
  ```

  It runs as the maintenance task `generic_execution_engine_cleanup` (manually:
  `bin/console pimcore:maintenance -j generic_execution_engine_cleanup`) and deletes only job runs in a final state
  (`finished`, `finished_with_errors`, `failed`, `cancelled`). The newest job run of every job name is always kept, as
  are job runs without a stored job name. Deleting a job run also deletes its error log entries and Studio's hidden
  job markers. The cleanup needs the migration above and skips until it has run.

  The task holds a lock (stored in the database by default), so overlapping maintenance runs, also on several hosts, do
  not run the cleanup twice at the same time. See the
  [configuration](../09_Development_Tools/01_Generic_Execution_Engine/02_Configuration.md) for details.

## Pimcore 2026.3.7

### [Documents]
- [Security] [WYSIWYG editable] `Document\Editable\Wysiwyg::frontend()` and `getDataEditmode()` now pass the value through the `pimcore.wysiwyg_sanitizer` HTML sanitizer every time it is rendered. Before, the sanitizer only ran in `save()`, so a draft version (saved as version or auto-save, which does not call `save()`) kept its raw HTML and was rendered unsanitized in the preview and via `?pimcore_version=`. What to check after the update:
  - Content that was sanitized by a regular save is displayed as before. The rendered HTML is identical to the stored value except for three cases that do not change what a browser displays: fallback text inside `<iframe>...</iframe>` is escaped once more, an attribute value that contains a backtick gets one more trailing space, and a text that consists only of whitespace is rendered as an empty string. Content that never went through the current sanitizer configuration - texts stored before the sanitizer existed, written directly to the database, or saved under a more permissive sanitizer configuration - is now cleaned on output without being re-saved (for example `<script>`, event handler attributes such as `onerror`, and elements or attributes that are not in the allow list disappear from the rendered page). An element that is not in the allow list is removed together with its content, so the text inside for example `<pre>`, `<code>`, `<small>`, `<figure>` or `<video>` is no longer rendered. Extend `framework.html_sanitizer.sanitizers.pimcore.wysiwyg_sanitizer` if such markup is intended.
  - A project that replaces or decorates the sanitizer service (`html_sanitizer.sanitizer.pimcore.wysiwyg_sanitizer`) has to make sure it is idempotent (sanitizing already sanitized HTML returns it unchanged), because a saved value is sanitized again on every render.
  - `getData()` and `getText()` still return the stored value as it is. A template that prints them with `|raw` instead of rendering the editable has to sanitize the value itself.
  - The sanitizer now runs on every uncached render of the editable; with the full page cache enabled this only affects the request that fills the cache.

### [Assets]
- [Security] [Thumbnails] `Asset\Service::getStreamedResponseForThumbnail()` (and with it the public helper `Asset\Service::getStreamedResponseByUri()`) now rejects a thumbnail URI whose decoded storage path contains a NUL byte or a `.`/`..` segment. It returns `null` without reading the thumbnail storage and without generating a thumbnail, so the delivery ends in the usual 404/placeholder path. Custom thumbnail delivery integrations that call these methods with such URIs therefore receive `null` instead of a response; regular thumbnail URIs are unaffected.
- [Security] [Thumbnails] Thumbnail responses created by `Asset\Service` (the public thumbnail route, `Asset\Service::getStreamedResponseByUri()` and `Asset\Service::getStreamedResponseFromImageThumbnail()`) now send `X-Content-Type-Options: nosniff`. Responses for SVG content (also XML/HTML content types and `.svg`/`.svgz` files) additionally send `Content-Security-Policy: default-src 'none'; img-src data:; style-src 'unsafe-inline'; font-src data:; sandbox`. Embedding these thumbnails via `<img>` or CSS is unaffected; an SVG thumbnail opened directly in the browser can no longer run scripts or load external resources. If your web server delivers SVG files from `/var/assets` or the thumbnail directory directly, configure the same header there.

### [Documents]
- [Security] The Ghostscript document adapter (and the LibreOffice and Gotenberg adapters, which inherit from it) now passes `-dSAFER` to every Ghostscript call that interprets a document: thumbnail rendering, page counting and the text extraction fallback. Ghostscript 9.50 and later already enable SAFER by default, so nothing changes there. On Ghostscript versions older than 9.50, PDFs that relied on unrestricted file or device access no longer render; normal PDFs are unaffected. Upgrade to Ghostscript 9.50 or later if documents stop rendering.
- [Security] [Embed editable] The Embed editable passes the value an editor enters to Embera, which replaces only the URLs an oEmbed provider recognizes and returns everything else unchanged. A value that is not a URL, or text following a URL, was therefore rendered as-is into the page. New option `pimcore.documents.editables.embed_sanitizer.strict` (default `false`, the rendering is unchanged): when `true`, only a well-formed `http(s)` URL with a host is handed to Embera and any other value renders nothing. Leading and trailing spaces and line breaks around the URL are ignored. Not accepted in strict mode: characters with a meaning in HTML (`<`, `>`, `"`, `'`, `` ` ``), whitespace or control characters inside the value, URLs without a scheme or starting with `//`, several URLs in one value, and non-ASCII characters (percent-encode the path and use the punycode form of an internationalized host name). See [Embed](../01_Documents/02_Templates/03_Editables/25_Embed.md#security-policy-url-validation).
- [Deprecation] [Embed editable] The permissive default of the Embed editable is deprecated since 2026.3 and will be replaced by the strict policy in 2027.1. While the permissive default is active, rendering a value the strict policy would reject triggers a deprecation (`pimcore/pimcore` 2026.3). Set `pimcore.documents.editables.embed_sanitizer.strict: true` to adopt the strict policy now. A fully custom policy can be installed with `Pimcore\Model\Document\Editable\Embed\UrlSanitizer::setInstance()` from a bundle's `boot()` method.
- [Security] [Select and Numeric editables] `Select::frontend()` and `Numeric::frontend()` - and with them `{{ pimcore_select(...) }}`, `{{ pimcore_numeric(...) }}` and every string cast of these editables - now HTML-escape the value by default (`htmlspecialchars()`), like the Input and Textarea editables. A value without `&`, `<`, `>`, `"` or `'` renders as before, which includes every numeric value. A Select value that contains such characters, for example a store value holding an HTML entity or markup, is now output escaped (an entity such as `&euro;` is shown literally), and a comparison of the editable with a string sees the escaped text. An unset editable still returns `null`. `getData()`, `getText()`, `getNumber()` and the stored value are unchanged. To keep the previous raw output for an editable whose value is trusted, set the option `htmlspecialchars` to `false`, e.g. `{{ pimcore_select('mySelect', {htmlspecialchars: false, store: [...]}) }}`. A custom editable that extends `Select` or `Numeric` and escapes the result of `parent::frontend()` itself must drop that escaping or set the option to `false`. See [Select](../01_Documents/02_Templates/03_Editables/30_Select.md) and [Numeric](../01_Documents/02_Templates/03_Editables/24_Numeric.md).

### [Twig sandbox]
- [Security] `pimcore_website_config` is now on the default `blocked_functions` list of the Twig sandbox (`pimcore.templating_engine.twig.sandbox_security_policy`). Templates rendered in the sandbox - the subject and the body of emails and the Dynamic Text layout component of data objects - can no longer call it, with or without a key: rendering such an email fails with `Function "pimcore_website_config" is not allowed`, and the text layout shows the corresponding error message instead of its content. Regular templates are not affected. Pass the needed values as email parameters instead (`$mail->setParam()`), or, if the authors of these templates may read every website setting, allow the function again by adding `pimcore_website_config` to `pimcore.templating_engine.twig.sandbox_security_policy.functions`. See [Twig Sandbox Object & Function Access](../09_Development_Tools/03_Security_and_Authentication/07_Twig_Sandbox_Object_Access.md#function-access).

## Pimcore 2026.3.5

### [Documents]
- [Security] `Document\Editable::getUnserializedData()` no longer unserializes an editable's stored data with every PHP class allowed. Only the classes the core editables store are reconstructed (`MarkerHotspotItem`, found in image hotspot/marker data); any other object in the stored data comes back as `__PHP_Incomplete_Class`. This affects custom editables whose `getDataForResource()` stores objects and that read them back through `getUnserializedData()` (the core editables' `setDataFromResource()` does): register those classes in the new `pimcore.documents.editables.unserialize_allowed_classes` configuration (merged with the built-in list, see [Adding Document Editables](../10_Extending_Pimcore/03_Custom_Extension_Guides/03_Adding_Document_Editables.md#objects-in-the-stored-data)), or store scalars/arrays instead; otherwise that data is lost on the next load and save.
- [Security] The image editable now stores its hotspot and marker metadata as plain arrays with a referenced asset/document/object reduced to its id - the format the editmode and Studio already write. A `MarkerHotspotItem` built through the PHP API with the element object as value is therefore stored by id as well; after reloading, `$item['value']` (array access) still resolves to the element, while `getValue()` returns the id, exactly as for metadata saved through the editmode. Element objects that older versions serialized into existing image data are reduced to their id on load, so nothing needs re-saving.
- [Image editable] Elements referenced by id in hotspot/marker metadata - which includes all metadata saved through the editmode or Studio - are now included in `Image::resolveDependencies()` and `Image::getCacheTags()` (bugfix). Before, only metadata that held the element object itself contributed a dependency and a cache tag.

### [Assets]
- [Security] [WebDAV] The delete-log entry `Asset\WebDAV\File::delete()` writes (used to keep an asset's id when a client saves by deleting and then moving a file onto the same path, e.g. Photoshop) is now signed with a key derived from the application secret (`kernel.secret`), and only a correctly signed entry is unserialized. Entries written before the update - they live for 30 seconds - and entries written without an application secret configured are ignored; the move then falls back to a plain rename, as it does when no entry exists.
- [Videos] Reading the metadata of a video no longer saves the asset (bugfix). When `Video::getDuration()`, `Video::getDimensions()`, `Video::getWidth()` or `Video::getHeight()` had to read a value with the video adapter because it was not cached yet, they called a full `save()`. Every read - in a template, a grid, a listing or the search index - therefore fired the asset update events, advanced `modificationDate`, re-queued the asset and its dependents for indexing, and wrote any other unsaved change of the object. The values are now cached the way `Image::getDimensions()` caches image dimensions: only the custom settings are written, without events and without changing `modificationDate`. Nothing is written for an asset that is not saved yet, or whose data was replaced but not saved yet - the values are read again from the stored file after the next save. Code that relied on these getters dispatching `AssetEvents::PRE_UPDATE`/`POST_UPDATE` has to save the asset itself.
- [Videos] A video is no longer marked as failed (`pimcore-asset-processing-failed`) when no video adapter is available - e.g. ffmpeg not installed in the container that reads the metadata or processes the asset update task. This is an environment problem, not a broken file, and the marker kept duration and dimensions at `null` even after ffmpeg became available. A warning is logged instead; a file the adapter cannot read is still marked as failed. Videos that were marked for this reason can be processed again with `bin/console pimcore:assets:add-to-update-task-queue --retry-failed`.

### [Versions]
- [Publishing a version] Publishing a prepared version - a version newer than the element's persisted state, e.g. a saved draft - through the scheduled `publish-version` task now writes the published state into that version instead of creating a new one (bugfix, pimcore/service-operations#1628). Previously the prepared version stayed an unpublished entry and a copy of its content became the live version, so the version history did not show which version went live. The published version takes the element's new version count and modification date, it keeps its id, its author, its note and its position in the history (ordered by id). Scheduling an older version (a rollback) or an auto-save version still publishes it as a new version, the history keeps the older version as it was. The step-based versions cleanup (`steps`) ranks the versions by their version count (the order their states were saved in) instead of their id and always keeps the version of the element's current state.
- [Publishing a version] Internally, this uses the `existingVersion` save parameter (`$element->save(['existingVersion' => $version])`), which Pimcore Studio uses for "Publish" on a version as well. It is not part of the public API yet: the version must belong to the element and must not be an auto-save version (`InvalidArgumentException` otherwise), and for an asset its binary data must be the one of the version. `Document\PageSnippet::saveVersion()` accepts it, like `Asset::saveVersion()`, as an additional optional `array $parameters` argument (read via `func_get_arg()`, a regular parameter in the next major version).

### [Expressions]
- [Security] Expressions that are stored as configuration or data are now evaluated against **read-only stand-ins** of their variables (GHSA-93jv-p24f-gcpp). Symfony's ExpressionLanguage is not a sandbox: an expression could call every public method of the objects it got, e.g. reach the database connection through `object.getDao()`, save or delete elements, or change the current user. This applies to calculated values of type **Expression** (`object`, `data`), to the workflow expression language `workflow.security.expression_language` (transition and global-action guards, place permissions, notification conditions, also used by bundles) and to `ExpressionServiceInterface` (Generic Execution Engine step conditions). What an expression can still do:

  | Expression part | Example | Now |
  |-----------------|---------|-----|
  | Field getters, also of related elements, object bricks, field collections, localized fields (`getName("de")`, `getLocalizedfields().getLocalizedValue(...)`) and classification stores (`getLocalizedKeyValue(...)`) | `object.getMybricks().getMyBrick().getPrice()` | allowed (unchanged) |
  | Element getters: `getId()`, `getKey()`, `getFullPath()`, `getParent()`, `getType()`, dates, `isPublished()`, `getProperty()`, asset `getFilename()`/`getMimeType()`/`getMetadata()`, … | `object.getParent().getKey()` | allowed (unchanged) |
  | Getters of field values: the data the field type stores (e.g. `getValue()` and `getUnit()` of a quantity value, `getHref()`/`getText()` of a link, `getLatitude()` of a geopoint, relation metadata columns, `getRow__col()` of a structured table), array access and `in` on lists | `object.getPrice().getUnit().getAbbreviation()` | allowed (unchanged) |
  | Dates | `object.getDate().format("Y")` | allowed; the expression gets a `DateTimeImmutable` copy, so Carbon-only methods are not available |
  | Workflow `user` and `token` | `user.getUser().isAdmin()`, `token.getRoleNames()` | read-only getters only; `is_granted()` and the other functions are unchanged |
  | Any other method, property access, setters, `save()`, `delete()`, `getDao()`, `getClass()`, `getChildren()`, static methods, `getThumbnail()` | `object.getChildren()` | **rejected** (`SyntaxError`) |

  A rejected call makes a calculated value show the error message, as a syntax error always did; in a workflow guard it is an exception. Expression functions (`pimcore.calculated_value.expression_language_provider`, Security's `is_granted()` etc.) get the original objects, and the result of an expression is the original value. These expression languages no longer support `compile()` (`LogicException`): compiled code would call methods on the original objects. Review the expression calculators and workflow expressions of your project before upgrading; an expression that needs more should move to a calculator class or a custom expression function.
- [Expressions] New public API for bundles and projects that evaluate stored expressions: the service `Pimcore\Helper\SymfonyExpression\ReadOnlyExpressionLanguage` (or `new ReadOnlyExpressionLanguage($providers)`) evaluates with read-only stand-ins and without `constant()`. Implement `Pimcore\Helper\SymfonyExpression\ReadOnlyValueAdapterInterface` (autoconfigured) to make getters of your own value types available to expressions.

### [Messenger]
- [Sanity check] The `SanityCheckHandler` (`pimcore_core` transport) no longer saves an element whose row, or whose parent's row, was deleted after the `SanityCheckMessage` was queued. `save()` re-inserted such an element (`Helper::updateOrInsert()`), so a bulk deletion with a running worker could leave orphaned objects with a broken path behind, followed by "ParentID not found" retries. The message is acknowledged and the element is skipped instead.

## Pimcore 2026.3.4

### [Assets]
- [Thumbnails] Images with an embedded Photoshop clipping path are now clipped by that clipping path (bugfix). An image can carry any number of saved paths; the one designated as clipping path is named by the 'Name of clipping path' resource (8BIM 2999). The automatic clipping (`pimcore.assets.image.thumbnails.clip_auto_support`, enabled by default) always used the first saved path instead, so images whose clipping path is not the first path were cut along the wrong outline - e.g. a product photo whose first path outlines only part of the product lost the rest of it in every thumbnail. When the named clipping path cannot be found in the image, the first path is still used, as before, and a warning is logged. Thumbnails only change for images whose clipping path is not their first path:

  | Image | Before | Now |
  |-------|--------|-----|
  | No clipping path | not clipped | not clipped (unchanged) |
  | Clipping path is the only or the first saved path | clipped by the first path | clipped by the same path (unchanged) |
  | Clipping path name that matches none of the saved paths | clipped by the first path | clipped by the first path (unchanged), warning logged |
  | Clipping path is not the first saved path | clipped by the first path | **clipped by the clipping path** |

  Existing thumbnails are not regenerated automatically. To apply the fix to affected images, clear their thumbnails - per asset with `Asset::clearThumbnails(true)`, or per thumbnail configuration with `bin/console pimcore:thumbnails:clear --type=image --name=<thumbnail config>`.

### [DataObjects]
- [Security] `Block::getDataFromResource()` no longer unserializes the block's stored data with every PHP class allowed (GHSA-6324-x2cv-h975). Only the value objects a block legitimately stores are reconstructed: `Consent`, `ExternalImage`, `StructuredTable`, `MarkerHotspotItem` and `Carbon`/`CarbonImmutable`. Any other object in the stored data comes back as `__PHP_Incomplete_Class`. This affects custom field definitions used inside a block whose `normalize()` output - or whose registered `block_<fieldtype>` marshaller - stores other objects: register those classes in the new `pimcore.objects.block.unserialize_allowed_classes` configuration (merged with the built-in list, see [Blocks](../03_Objects/01_Object_Classes/01_Data_Types/05_Blocks.md#custom-field-types-and-block-marshallers)), or switch them to scalars/arrays as the core marshallers do; otherwise that data is lost on the next load and save.
- [Security] Hotspot images and image galleries inside a block now have block marshallers, so hotspot/marker metadata is stored as plain arrays with a referenced asset/document/object reduced to its id - the format the editmode and Studio already write. A `MarkerHotspotItem` built through the PHP API with the element object as value is therefore stored by id as well; after reloading, `$item['value']` (array access) still resolves to the element, while `getValue()` returns the id, exactly as for metadata saved through the admin UI. Element objects that older versions serialized into existing block data are reduced to their id on load, so nothing needs re-saving.

### [Documents]
- [Page previews] `documents.preview_url_prefix` is now honoured for the page previews shown in the document tree, as it already was for version previews. `Document\Page::save()` and `pimcore:documents:generate-page-previews` (without `--urlPrefix`) used the host of the current request / the main domain for the URL Gotenberg's Chromium loads, so the setting - made for setups where Chromium cannot reach the admin hostname - had no effect there. Precedence is now: explicit `--urlPrefix` (CLI), then `documents.preview_url_prefix`, then the request host / main domain.

## Pimcore 2026.3.3

### [Assets]
- [Thumbnails] `Asset\Service::getStreamedResponseByUri()` no longer lets a `League\Flysystem\FilesystemException` escape when the thumbnail resolves but the thumbnail storage cannot serve it - a permission or I/O problem, a briefly unavailable remote adapter, or the file disappearing between two storage calls. The helper is public API for custom asset delivery (see [Restricting Public Asset Access](../02_Assets/02_Restricting_Public_Asset_Access.md)) and is typed `?StreamedResponse`; it now returns `null` for that case as well, the same way it already does when the thumbnail cannot be resolved at all, so a project delivery controller renders its own 404 or placeholder instead of failing with a 500. The failure is logged at **error** level, because a plain cache miss is already absorbed inside `getStreamedResponseForThumbnail()` and everything reaching this point is a real storage fault. Two things are deliberately unchanged: the `@internal` `Asset\Service::getStreamedResponseForThumbnail()` still lets the exception through (its `@throws \League\Flysystem\FilesystemException` covers it), and with it the public thumbnail route, which calls that method directly.

### [Generic Execution Engine]
- [Job runs] The processed elements of a job step are now counted with an atomic database update (new `@internal` service `JobRunElementCounterInterface`) instead of a read-modify-write on the `JobRun` entity, and the error bookkeeping of a failed element is persisted before the element is counted. With more than one `messenger:consume` worker on the `pimcore_generic_execution_engine` transport, concurrent increments were lost, so a job run with several selected elements (e.g. a Studio batch edit) never reached its element count, stayed `running` forever and never published its finished state, although every element had been processed. `JobRunRepositoryInterface` is unchanged.

## Pimcore 2026.3.2

### [Assets]
- [Storage operation queue] New config option `pimcore.assets.storage_operation_queue.resolve_frontend_paths` (default `true`, i.e. no behavior change). With the queue enabled and `pimcore.assets.frontend_prefixes.source` configured, `Asset::getFrontendFullPath()` (and `Asset::getFullPath()` in a frontend context) builds URLs of assets under a pending folder move from the pre-move physical path, which is correct for a prefix pointing straight at the storage (CDN, bucket) but wrong for a prefix served through Pimcore (e.g. a route resolving the asset via `Asset::getByPath()`), where such URLs returned a 404 and stayed broken once the queue was processed. Set the option to `false` in that case so URLs always carry the current logical path. See [Frontend URLs](../02_Assets/05_Asset_Storage_Operation_Queue.md#frontend-urls).
- `Asset::getFrontendFullPath()` is no longer marked `@internal`: it is the supported way to obtain the prefixed, `FrontendEvents::ASSET_PATH`-aware frontend path of an asset from any context (CLI, workers, admin), where `getFullPath()` returns the plain path.

### [Security]
- [Documents] Controllers used by documents, snippets, `pimcore_inc`, the `renderlet` editable and the action of `urlslug` data object fields must now be registered controllers. The controller reference is document, template or class definition data, so Pimcore asks Symfony's controller resolver to only accept registered controllers there (the `_check_controller_is_allowed` request attribute). Previously any public `Class::method` was resolved, including static methods that run shell commands (pimcore/pimcore#19477, follow-up to GHSA-hf99-42jw-j5hp). Registered means: a service tagged `controller.service_arguments` (the default for `App\Controller\` in the Symfony skeleton), a subclass of `Symfony\Bundle\FrameworkBundle\Controller\AbstractController` (which includes `Pimcore\Controller\FrontendController`), or a class with the `#[AsController]` attribute. Any other class now fails with a `400 Bad Request`; tag the service, add `#[AsController]`, or register the type via `ControllerResolver::allowControllers()`. Sub-requests rendered inline from a document page inherit the check, so `render(controller(...))` calls in document templates that point to such a class are affected as well. This is a compatibility note, not a protection for template code: templates are still trusted, and a `controller()` reference in a template can set the attribute itself.

### [Users]
- [Users] User and role **folder** names are now unique per parent folder instead of globally, consistent with folder behavior for assets, documents and data objects. User and role names themselves remain globally unique (they are login/security identifiers) — this is still enforced on database level. Technically, the `UNIQUE KEY type_name` on the `users` table is replaced by a unique index over a new stored generated column `uniqueName` (migration `Version20261008090000`). The migration cannot fail on existing data, as the new constraint is identical for users/roles and strictly weaker for folders. Note: `\Pimcore\Model\User\Folder::getByName()` / `\Pimcore\Model\User\Role\Folder::getByName()` return the oldest match (lowest id) if multiple folders with the same name exist under different parents.

### [DataObjects]
- [Object Bricks] Localized relations, relation metadata and URL slugs inside object bricks are read, written and deleted per brick, and `_` in brick keys and field names no longer acts as a wildcard. Two bricks in the same container whose localized fields share a field name no longer show or overwrite each other's values ([#9701](https://github.com/pimcore/pimcore/issues/9701)). On an affected installation, a brick that showed the relations of another brick before the upgrade shows only its own relations after it. The stored relations are not changed, but relations that a brick lost by being overwritten cannot be restored automatically.
- [Object Bricks] Removing a brick also removes the relation metadata and URL slugs of its localized fields. Such slugs no longer keep routing to the object and no longer come back when the brick is added again. URL slugs of localized fields in bricks resolve their action from their own brick, so resolving such a slug no longer deletes it when the first allowed brick has no field of that name.
- [Object Bricks] Removing a brick only removes the metadata of the advanced many-to-many relations placed directly in that brick. Before, it removed the metadata of all advanced many-to-many relations with the same field name on the object, also in other bricks and on the object itself.
- [Object Bricks] The migration `Version20261007120000` adds the brick type to URL slugs of localized fields in bricks that were stored without it (before Pimcore 11). A slug is left unchanged, and reported by the migration, when more than one brick of the object has a localized URL slug field with that name, or when the brick already has a current slug for that field.
- [Select] An empty default value of a select field is now stored as `null` instead of an empty string. This also applies to an empty default returned by a dynamic options provider. `Select::getDefaultValue()` and exported class definitions therefore show `null` for such fields, and code that compares the default strictly against `''` needs adjusting. Definitions that already contain an empty default are normalized when they are loaded.

## Pimcore 2026.3.1

### [Assets]
- [Versions] New opt-in config option `pimcore.assets.versions.skip_initial_version` (default `false`): when enabled, no version is created when an asset is added (uploaded). Instead, the persisted state of the asset is versioned lazily right before its first modification is applied, followed by the regular version of the modification, so the upload state of edited assets remains restorable while assets that are never modified don't occupy any version storage. Assets added while the option is enabled carry the custom setting `pimcore-asset-initial-version-skipped` until they have a version, so disabling the option later doesn't lose their upload state. Folders are not affected (they are never versioned), `Asset::saveVersion()` called directly still always creates a version (preceded by the version of the persisted state for an asset without versions). The persisted state is also versioned when the binary data is replaced with versioning disabled (`Version::disable()`), and the save is aborted if the persisted binary data cannot be read. The `@internal` helpers `Asset::isInitialVersionSkipped()`, `Asset::isVersionCreationEnabledByConfig()`, `Asset::saveVersionOfPersistedState()` and `Asset\Dao::hasVersionsForUpdate()` were added. See [Versioning](../05_Content_Management_Features/01_Versioning.md#skip-the-initial-asset-version).
- [Thumbnails] A `cover` transformation now applies the asset's focal point even when the transformation has no `positioning` argument configured at all. Previously the focal point was only injected while iterating the *configured* arguments, so it was silently dropped for thumbnail definitions that omit `positioning` (common in hand-written config files) and the image was cropped centered instead. Both focal point coordinates are now required and `0` is treated as a valid coordinate (left/top edge) rather than as "no focal point"; the new `Pimcore\Model\Asset\Image::getFocalPoint()` is the single source of truth for that rule and is used by both the thumbnail processor and the CDN URL listener. **Operational note:** the name of a generated rendition is derived from the thumbnail configuration and the asset checksum only, so renditions that were generated before this fix stay valid cache hits and keep their centered crop. Installations with focal points on already-thumbnailed assets have to clear the affected renditions once after the upgrade, e.g. with `bin/console pimcore:thumbnails:clear`.

### [Versioning]
- New `Pimcore\Model\Version\Adapter\ElementDelegateVersionStorageAdapter` to store version data in a different storage per element type (asset, document, object), e.g. asset versions on S3 and document and object versions on the local filesystem. `FileSystemVersionStorageAdapter` accepts an optional Flysystem storage as constructor argument (default: `pimcore.version.storage`) and is no longer marked `@internal`, and adapters can implement the new optional `ElementTypeAwareStorageTypeInterface`, which `Version::save()` uses to determine the storage type. Nothing changes unless the new adapter is configured. See [Versioning](../05_Content_Management_Features/01_Versioning.md#element-type-delegate).

## Pimcore 2026.3.0

### [General]
- [DataObject] Class definition files are now cached in-process by `Pimcore\Model\DataObject\ClassDefinition\DefinitionFileCache` (`@internal`), so clearing the runtime cache in long-running scripts no longer re-includes the definition file on every `ClassDefinition::getById()` call (previously very slow and eventually failing with "Too many open files"). The cache is validated against the definition file's modification time and is invalidated whenever Pimcore writes or deletes a definition file. Behavioral note: after `RuntimeCache::clear()` (or `Pimcore::collectGarbage()`), `getById()`/`getByName()` may now return the same `ClassDefinition` instance as before the clear (instead of a freshly included copy) as long as the definition file is unchanged — unsaved in-memory modifications of a class definition are therefore no longer discarded by a runtime cache clear. Use `ClassDefinition::getById($id, force: true)` to force a fresh include from disk.
- [Legacy Admin UI] The legacy admin controllers of the bundled `ApplicationLogger`, `CustomReports` and `SEO` bundles have been **removed**, together with their `/admin/bundle/*` routes, those bundles' `config/pimcore/routing.yaml` files and the `controller.service_arguments` service registrations. They were only ever called by `pimcore/admin-ui-classic-bundle`, which is archived and requires `pimcore/pimcore: ^12.3`, so it cannot be installed on the 2026 line at all. All of their functionality is available through the Studio backend API (`pimcore/studio-backend-bundle`). This continues the removal of legacy admin controllers started in 2026.1.0.
  - `Pimcore\Bundle\ApplicationLoggerBundle\Controller\LogController` (`/admin/bundle/applicationlogger/log/{show,priority-json,component-json,show-file-object}`) — replaced by `Pimcore\Bundle\StudioBackendBundle\Bundle\ApplicationLogger\Controller\{Collection,ListPriorities,ListComponents,FileObject}Controller`.
  - `Pimcore\Bundle\CustomReportsBundle\Controller\Reports\CustomReportController` (`/admin/bundle/customreports/custom-report/*`) — replaced by `Pimcore\Bundle\StudioBackendBundle\Bundle\CustomReport\Controller\*`.
  - `Pimcore\Bundle\SeoBundle\Controller\RedirectsController` (`/admin/bundle/seo/redirects/*`) — replaced by `Pimcore\Bundle\StudioBackendBundle\Bundle\Seo\Controller\Redirect\*`.
  - `Pimcore\Bundle\SeoBundle\Controller\SettingsController` (`/admin/bundle/seo/robots-txt`) — replaced by `Pimcore\Bundle\StudioBackendBundle\Bundle\Seo\Controller\RobotsTxt\{Get,Update}Controller`.

  Also removed: `Pimcore\Bundle\ApplicationLoggerBundle\Service\TranslationService` / `TranslationServiceInterface` and their service definition. They existed only to give `LogController` its log-level labels and translated into the legacy `admin` translation domain; Studio resolves those labels itself. If a project injected `TranslationServiceInterface` somewhere, drop the dependency — with `LogController` gone there is nothing left for it to serve.

  With this, no bundled Pimcore controller is mounted under `/admin` any more, and none extends `Pimcore\Controller\UserAwareController` or uses `Pimcore\Controller\Traits\JsonHelperTrait`. Both, along with the services the removed controllers used (`Pimcore\Bundle\SeoBundle\Redirect\Csv`, `Pimcore\Bundle\SeoBundle\Redirect\RedirectHandler`, `Pimcore\Bundle\ApplicationLoggerBundle\Handler\ApplicationLoggerDb`, …), are **kept** and remain available for custom controllers.
- [Composer] Bumped minimum requirements of `scheb/2fa-bundle` and `scheb/2fa-google-authenticator` to `8.6.1` and of `phpdocumentor/reflection-docblock` to `5.6.7` (5.x line) / `6.0.3` (6.x line). These are floor raises within the majors already required since 2026.1.0 and carry no BC impact of their own (see the 2026.1.0 notes below for the major-version upgrade guidance).

### [Console]
- [Commands] `pimcore:bundle:install` and `pimcore:bundle:uninstall` now provide shell completion for the `bundle` argument, suggesting the names of the active Pimcore bundles (bundles loaded by the kernel; registered-but-disabled bundles are not included). Completion requires a one-time setup for your shell — see [Console Completion](../08_Development_Details/09_CLI_and_Pimcore_Console.md#console-completion).
- [Commands] The `pimcore:bundle:*` commands were refactored to the `#[AsCommand]` attribute. The `@internal` `AbstractBundleCommand` changed accordingly: `buildName()` was removed and `configureDescriptionAndHelp()` was replaced by `configureBundleHelp()`, which derives the help text from the attribute description; `completeBundleArgument()` was added. The `@internal` helper `Pimcore\Bundle\CoreBundle\Command\Bundle\Helper\PostStateChange` is now a `readonly` class; a subclass must itself be declared `readonly`.
- [Commands] The table output of `pimcore:bundle:list` uses the narrow `I?` / `UI?` column headers (with an explaining legend) again instead of `Installable` / `Uninstallable`. The `--json` output keeps the full key names. With `--details`, the description is now truncated to 30 characters including the `...` ellipsis (previously 30 bytes plus `...`), in both the table and the JSON output.

### [Maintenance]
- [DataObjects] The `cleanupBrickTables` and `cleanupFieldcollectionTables` maintenance tasks now **drop orphaned `object_brick_*` / `object_collection_*` tables** (including their data) when no existing brick/fieldcollection definition owns them - previously such tables were only reported as an error on every maintenance run. This affects installations where definitions were removed on the filesystem (e.g. by deleting `var/classes/*.php` files during a deployment) instead of through the regular delete path. A table is only dropped when no candidate parse of its name resolves to a live definition, and the tasks do nothing when the class definition directory itself is unavailable; still, make sure the definitions in `var/classes/` are in sync with your database before running maintenance. See [Cleanup Data Storage](../11_Deployment_Recommendations/04_Cleanup_Data_Storage.md).
- The `@internal` `Pimcore\Maintenance\Tasks\DataObject\DataObjectTaskHelperInterface` changed: `getCollectionNames(string $dir)` was replaced by `getObjectBrickCollectionNames()` / `getFieldcollectionCollectionNames()`, and `matchCollectionKeys()`, `dropOrphanedTable()` were added; `cleanupTable()` now returns `bool`.

### [GenericExecutionEngine]
- [JobRun] Log entries stored in the `generic_execution_engine_job_run.log` column are now delimited by a short versioned frame (a version token wrapped in ASCII record separators, `0x1E`) instead of a newline, so a newline that belongs to a single (multi-line) log message is no longer mistaken for an entry boundary. The version token is framed rather than using a bare `0x1E` so that legacy payloads, which were stored verbatim and may already contain a stray `0x1E`, are never split on such a byte. Logs written in the previous newline-delimited format are still read on a best-effort basis, so no migration is required. The parsing of the column has moved from `JobRun::getLogs()` into the new `@internal` `Pimcore\Bundle\GenericExecutionEngineBundle\Utils\LogParser`, and the `@internal` value object `LogLine` now takes the timestamp and message as separate constructor arguments and no longer exposes `appendLogLine()`.

### [Assets]
- [Thumbnails] The cache lifetime used for the `Cache-Control` and `Expires` HTTP headers when a thumbnail is delivered on-the-fly through the thumbnail service is now configurable via `pimcore.assets.thumbnails.cache_lifetime` (in seconds). It defaults to `604800` (one week), which preserves the previous hard-coded behavior.
- Added a new optional `$parameters` argument to `Asset::saveVersion()` to allow passing custom arguments to the `PRE_UPDATE` / `POST_UPDATE` / `POST_UPDATE_FAILURE` versioning events, analogous to `Concrete::saveVersion()`. To stay backwards-compatible for classes overriding `saveVersion()`, the argument is documented in the docblock but not yet part of the method signature (it is read via `func_get_arg()`); it will become a regular signature parameter in the next major version.
- [Security] `Asset::correctPath()` now also renames an asset filename ending in `.html`, `.htm`, `.xhtml`, `.xht`, `.shtml`, `.js` or `.mjs` by appending a `.txt` suffix whenever that filename itself is newly set or changed (creation or rename), the same way it has always done for PHP-family extensions and `.htaccess` - these extensions would otherwise be served with an executable/active content-type (`text/html`, `application/xhtml+xml`, `application/javascript`, ...) and could be used for stored XSS, e.g. via a WebDAV upload/rename from a user with only create/rename permission on an asset folder (GHSA-4xrp-5ggg-fg5p). An **existing** asset already stored under one of these extensions keeps its filename on a save that doesn't change it, including moving it to a different folder (which changes only its path, not its filename), so no existing installation loses access to already-referenced `.html`/`.js` assets. `.svg` is intentionally not covered by this change - see the PR description of the fix for GHSA-4xrp-5ggg-fg5p for why.
- [Security] [Thumbnails] `Asset\Service::getStreamedResponseFromImageThumbnail()` only mirrors a thumbnail under the extension requested in the URL (e.g. an auto-optimized `jpeg` thumbnail requested as `foo.png`) when that extension is one of the configured `pimcore.assets.thumbnails.allowed_formats` and the path reference is a generated thumbnail. A path reference that passes the original asset through unchanged (`type` is `asset`, e.g. an SVG asset with a scale-only thumbnail configuration) and a requested extension outside `allowed_formats` are now streamed as before, but no copy is written to the thumbnail storage under the requested extension anymore, so a request can no longer create files with an arbitrary extension in the public thumbnail directory. The extension used to derive the mirrored file name is lowercased and escaped before it is used in the replacement. No code or configuration changes are required unless a project relied on thumbnail files being created under an extension that is not in `allowed_formats`; add the format there if it is meant to be supported.
  - **Action required after upgrading:** the fix only prevents *new* files from being written. Files created under an arbitrary extension before the upgrade stay in the thumbnail storage, which by default is the public web root directory `public/var/tmp/thumbnails` (`pimcore.thumbnail.storage`), and a file with an executable extension (e.g. `.php`) is served and executed by the web server. Because the extension was freely chosen by the requester, a list of known-dangerous extensions is not sufficient; list every file whose extension is *not* an expected thumbnail format instead, e.g. `find public/var/tmp/thumbnails -type f -regextype posix-extended \( -not -iregex '.*\.(avif|eps|gif|jpe?g|pjpeg|png|svg|tiff?|webm|webp|mp4|print)$' -o -iname '*.php*' -o -iname '*.pht*' \)` (the second and third conditions also catch double extensions such as `foo.php.png`; adapt the path if you configured a different directory or a non-local adapter for `pimcore.thumbnail.storage`, and the extensions if you configured additional `allowed_formats` or video formats). Review the list, then delete every file you did not create deliberately (add `-delete` to the command only after reviewing it); real thumbnails are regenerated on demand, so removing a file is safe. Also review your web server access logs for requests to such files, and treat a hit as a possible compromise.

### [Documents]
- [Renderlets] Custom renderlet configuration parameters are now passed to renderlet controllers as query parameters. Accessing these custom parameters via request attributes is deprecated and will be removed in Pimcore 2027. Update custom renderlet controllers from `$request->attributes->get('myParam')` to `$request->query->get('myParam')`.

### [DataObject]
- [Deployment] `pimcore:deployment:classes-rebuild` now regenerates missing or outdated node-local PHP class files (`var/classes/DataObject/<Class>.php` and the corresponding `Listing.php`) even when the database is already up-to-date, so secondary nodes in a shared-database cluster no longer require `--force`. Affected classes are reported as `saved` instead of `skipped` in verbose output. `Pimcore\Model\DataObject\ClassDefinition\ClassDefinitionManager` gained the public method `hasStalePhpClassFiles()`.
- [Relations] The `ownername` column has been widened from `VARCHAR(70)` to `VARCHAR(190)` in the per-class relation tables (`object_relations_*`), the advanced-relation metadata tables (`object_metadata_*`) and `object_url_slugs`. The generated `ownername` for a localized field nested inside an object brick or field collection (e.g. `/objectbrick~<field>/<brickKey>/localizedfield~localizedfield`) can exceed 70 characters, which caused "Data too long for column 'ownername'" on save under strict SQL mode. Existing installations are updated automatically by the migration `Version20260721000000`; no code or configuration changes are required.

### [Database]
- Added `Pimcore\Db\Helper::updateOrInsert()` next to `Helper::upsert()`, which itself is unchanged. It addresses exactly the rows `upsert()` does (an `UPDATE ... WHERE $keys`, no other row is ever touched, no trigger runs on a row the criteria do not match) and has the same return value (last insert id on insert, `null` on update), but runs the `UPDATE` first. That `UPDATE` also records whether it matched a row (through `LAST_INSERT_ID(<random token>)` in one of its assignments, read back only when no row changed), so a row that matched but did not change - it already holds the values, or a `BEFORE UPDATE` trigger reset them - is done after that one statement and its triggers run once; only a missing row goes through `upsert()`, whose duplicate handling also covers a row inserted concurrently. After such an `UPDATE` the connection's last insert id holds that token. The core DAOs use it wherever the row exists at save time: `objects`, `assets`, `documents`, `tags`, and the class store, query, localized and brick tables on an update; every other core write is a plain insert or a cold path and stays on `upsert()`. Two differences to `upsert()` are observable, both only by custom triggers: on the update of a row whose values change, `upsert()`'s `INSERT` failed on the duplicate and ran the table's `BEFORE INSERT` triggers first (rolled back with the failed statement), while `updateOrInsert()` runs them only when it actually tries to insert; and the `UPDATE` sets `LAST_INSERT_ID()` to the match token before the row's `BEFORE UPDATE` and `AFTER UPDATE` triggers run, so a trigger reading `LAST_INSERT_ID()` sees the token rather than the id of an earlier insert (a trigger's own inserts do not disturb the match detection, the server restores the value when a trigger ends). No upgrade changes are needed unless custom triggers rely on `BEFORE INSERT` being invoked for existing rows or on `LAST_INSERT_ID()` inside an update trigger.
- Several columns using the deprecated, ambiguous `utf8`/`utf8_bin`/`utf8_general_ci` charset/collation names have been modernized in `install.sql`: `lock_keys`, `assets_image_thumbnail_cache.filename`, `search_backend_data.key`, `tags.name`, `properties.cpath` and `users_workspaces_asset/document/object.cpath` now use real `utf8mb4`. `assets.filename`/`path` and `documents.key`/`path` move to the explicit `utf8mb3` name instead (their composite `fullpath` index already uses the full 3072-byte InnoDB index-prefix budget at 3 bytes/char and would overflow it at 4 bytes/char) - note MySQL has deprecated `utf8mb3` itself too, so this remains a known limitation pending a future index/schema redesign, not a fully modernized state. Existing installations are updated automatically by the migration `Version20260729120000`; no code or configuration changes are required.
  - This migration only touches a column when its current collation and length still match the stock legacy definition; a column a project has already widened or otherwise customized is left untouched (a notice is logged) instead of being silently reset.
  - The migration is **irreversible** (`down()` throws) — reverting `utf8mb4` columns back to `utf8`/`utf8mb3` could silently replace stored 4-byte characters (e.g. emoji) with `?` given this application's intentionally permissive `sql_mode=''`. Restore from a backup if you need to roll back.
  - The `ALTER TABLE`/`CONVERT TO CHARACTER SET` statements rewrite the affected columns' storage and typically run as full table rebuilds, which can take time and hold locks on `assets`, `documents`, `objects` and `properties` on large installations — plan to run this migration during a maintenance window on such installs.

## Pimcore 2026.2.14

### [Assets]
- [Thumbnails] `ImageThumbnailTrait::getStream()` (used by `Asset\Image\Thumbnail`, `Asset\Video\ImageThumbnail` and `Asset\Document\ImageThumbnail`) now returns `null` as documented instead of letting `League\Flysystem\UnableToReadFile` escape when the thumbnail file no longer exists on the thumbnail storage, e.g. because of a stale entry in the thumbnail status cache. The stale status cache entry is invalidated in that case, so the thumbnail is regenerated on the next request instead of failing again. A read failure for a file that still exists on the storage (or whose existence cannot be determined) is still thrown as before. `Asset\Service::getStreamedResponseFromImageThumbnail()` accordingly returns `null` for a missing stream and for a failed generation (previously a `TypeError` from writing a `null` stream to the storage) instead of throwing.

### [Database]
- [Doctrine] The shipped `doctrine.dbal.connections.default.default_table_options` used the key `collate`, which Doctrine DBAL 4 (in use since Pimcore 12.0) silently ignores in favour of `collation`. As a result, every table created through the Doctrine schema API - bundle installers and migrations working on the `Schema` object, the ORM schema tool - was created with `DEFAULT CHARSET=utf8mb4` but **without** a `COLLATE` clause, so MySQL/MariaDB applied the charset's built-in default collation (`utf8mb4_general_ci` on MariaDB / MySQL 5.7, `utf8mb4_0900_ai_ci` on MySQL 8) instead of the configured `utf8mb4_unicode_520_ci`. The key is now `collation`, so newly created tables get the configured collation again. The `webdav_locks` table in `install.sql` also received the missing `COLLATE` clause.
  Existing tables are **not** changed automatically. Known affected tables on installations set up or upgraded since Pimcore 12.0 are the ones created by bundle installers, e.g. `bundle_studio_*` and `translations_studio` (Studio backend), `generic_execution_engine_*`, the Generic Data Index, Backend Power Tools and Portal Engine tables, as well as `webdav_locks`. A mismatch only matters when string columns of differently collated tables are compared directly (`Illegal mix of collations`) or when consistent sorting across tables is required; adapting existing tables is therefore optional. Use the detection queries from the [2026.1.0 "Tasks to Do Prior the Update"](#tasks-to-do-prior-the-update) section to list tables and columns still using the charset default collation, and the queries below to generate the `ALTER TABLE` statements. Do **not** convert columns that intentionally use a different collation (e.g. `utf8mb4_bin` for case-sensitive keys and JSON data - the Studio grid and saved-search configuration tables contain such columns); the generators below exclude them by only matching the default collations and by handling mixed tables column by column. Review the generated statements before running them in a maintenance window; `CONVERT TO` and `MODIFY` rewrite the table.
    ```sql
    -- 1) Table default collation (metadata only, affects columns added later)
    SELECT CONCAT('ALTER TABLE `', TABLE_NAME, '` DEFAULT COLLATE utf8mb4_unicode_520_ci;')
    FROM INFORMATION_SCHEMA.TABLES
    WHERE TABLE_SCHEMA = 'your_database_name' AND TABLE_TYPE = 'BASE TABLE'
      AND TABLE_COLLATION IN ('utf8mb4_general_ci', 'utf8mb4_0900_ai_ci')
    ORDER BY TABLE_NAME;

    -- 2) Whole-table conversion, only for tables where every string column uses a default collation
    SELECT CONCAT('ALTER TABLE `', t.TABLE_NAME, '` CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_520_ci;')
    FROM INFORMATION_SCHEMA.TABLES t
    WHERE t.TABLE_SCHEMA = 'your_database_name' AND t.TABLE_TYPE = 'BASE TABLE'
      AND t.TABLE_COLLATION IN ('utf8mb4_general_ci', 'utf8mb4_0900_ai_ci')
      AND NOT EXISTS (
          SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS c
          WHERE c.TABLE_SCHEMA = t.TABLE_SCHEMA AND c.TABLE_NAME = t.TABLE_NAME
            AND c.COLLATION_NAME IS NOT NULL
            AND c.COLLATION_NAME NOT IN ('utf8mb4_general_ci', 'utf8mb4_0900_ai_ci')
      )
    ORDER BY t.TABLE_NAME;

    -- 3) Column-level statements for the remaining tables that also contain intentionally different collations.
    --    DEFAULT / ON UPDATE / COMMENT clauses are not reproduced: check COLUMN_DEFAULT and EXTRA and add them manually.
    SELECT CONCAT('ALTER TABLE `', c.TABLE_NAME, '` MODIFY `', c.COLUMN_NAME, '` ', c.COLUMN_TYPE,
                  ' CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_520_ci',
                  IF(c.IS_NULLABLE = 'NO', ' NOT NULL', ' NULL'), ';') AS statement,
           c.COLUMN_DEFAULT, c.EXTRA
    FROM INFORMATION_SCHEMA.COLUMNS c
    JOIN INFORMATION_SCHEMA.TABLES t ON t.TABLE_SCHEMA = c.TABLE_SCHEMA AND t.TABLE_NAME = c.TABLE_NAME AND t.TABLE_TYPE = 'BASE TABLE'
    WHERE c.TABLE_SCHEMA = 'your_database_name'
      AND c.COLLATION_NAME IN ('utf8mb4_general_ci', 'utf8mb4_0900_ai_ci')
      AND EXISTS (
          SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS o
          WHERE o.TABLE_SCHEMA = c.TABLE_SCHEMA AND o.TABLE_NAME = c.TABLE_NAME
            AND o.COLLATION_NAME IS NOT NULL
            AND o.COLLATION_NAME NOT IN ('utf8mb4_general_ci', 'utf8mb4_0900_ai_ci')
      )
    ORDER BY c.TABLE_NAME, c.ORDINAL_POSITION;
    ```

## Pimcore 2026.2.12

### [Documents]
- [Areabricks] In editmode, areabrick names and descriptions are now translated via the `studio` translation domain whenever that domain is registered (i.e. Pimcore Studio is installed), so these UI labels show up in Studio's translations instead of the website's `messages` domain. Labels that were already translated in the `messages` domain keep working as a read-only fallback, but missing keys are no longer auto-created there - they are created in the `studio` domain instead. Installations without the `studio` domain keep translating them via `messages` as before.

### [Routing]
- [Pimcore Context] The `route` matcher is no longer accepted under `pimcore.context.<name>.routes` (e.g. `{ route: my_api }`); config using it now fails with `Unrecognized option "route" under "pimcore.context.<name>.routes.0". Available options are "host", "methods", "path".` Matching a Pimcore context by route name never actually worked: the context is resolved (and cached on the request) by several `kernel.request` listeners - `CustomAdminEntryPointCheckListener`, `RoutingListener`, `FullPageCacheListener` - that all run before Symfony's own `RouterListener` populates the request's `_route` attribute, so a `route:` entry could never match and the request silently fell back to the `default` context. If you have such a config, switch to a `path:` (optionally combined with `host:`/`methods:`) matcher instead:
    ```yaml
    pimcore:
        context:
            api:
                routes:
                    - { path: ^/my/api/ }
    ```
  This does not affect `pimcore.web_profiler.toolbar.excluded_routes`, which still supports `route:`.

## Pimcore 2026.2.5

### [Custom Reports]
- Added a `pimcore_custom_reports.enabled_adapters` config option to enable/disable individual Custom Report data-source adapters (e.g. the built-in `sql` adapter) per project. Adapters not listed default to enabled; a disabled adapter is removed from the shared `pimcore.custom_report.adapter.factories` service locator, so it becomes unavailable to every consumer (the classic admin controller and the Studio backend bundle alike).
    ```yaml
    pimcore_custom_reports:
        enabled_adapters:
            sql: false
    ```
  We recommend disabling the built-in `sql` adapter unless specifically needed: any user with the `reports_config` permission can otherwise define arbitrary `SELECT` statements against the application's database, including tables never intended to be exposed. See [Custom Reports](../06_Reporting/01_Custom_Reports.md)  for details.

### [Assets]
- [Assets] New opt-in **asset storage operation queue** (`pimcore.assets.storage_operation_queue.enabled`, default `false`): when enabled, moving or deleting asset folders no longer performs the physical per-object storage operations synchronously. Instead the operation is recorded and the storage adapter transparently resolves reads until the new `pimcore:assets:storage-queue:process` command (which **must be scheduled**, e.g. as a nightly cron) applies it. Backends with native directory rename (local filesystem, SFTP) keep renaming natively — including their thumbnails and asset_cache renditions, for free; object storages (S3, Azure, GCS) get O(1) folder moves for originals, while their derived content (thumbnails, asset_cache) is instead cleaned up and regenerated on demand rather than moved. `pimcore:assets:storage-queue:status` reports pending operations and warns about stale rows. See [Asset Storage Operation Queue](../02_Assets/05_Asset_Storage_Operation_Queue.md) for semantics and caveats. Disabled by default — no behavior change unless enabled.
- [Thumbnails] Automatic clipping (`pimcore.assets.image.thumbnails.clip_auto_support`) is only applied again when the image actually carries a clipping path, i.e. the Photoshop image resource `8BIM 2999` ('Name of clipping path'). Images that only contain saved Photoshop paths (`8BIM 2000` - `2998`) are no longer clipped, since clipping them by an arbitrary path removed their whole content and resulted in empty thumbnails. Existing thumbnails of such images have to be cleared to be re-generated.

## Pimcore 2026.2.0

### [General]
- [Assets][Thumbnails][CDN] New core events for thumbnail-config lifecycle were introduced to support CDN purge integration:
    - `Pimcore\Event\ImageThumbnailConfigEvents::POST_UPDATE` and `POST_DELETE`
    - `Pimcore\Event\VideoThumbnailConfigEvents::POST_UPDATE` and `POST_DELETE`
    - Payload classes: `Pimcore\Event\Model\Asset\Image\Thumbnail\ConfigEvent` and `Pimcore\Event\Model\Asset\Video\Thumbnail\ConfigEvent` (both expose `getConfig(): Config`).
    - The events are dispatched from `Asset\Image\Thumbnail\Config\Dao::save()/delete()` and `Asset\Video\Thumbnail\Config\Dao::save()/delete()` after the underlying settings store and cache writes succeed. They fire on every save/delete path, including admin UI, API and programmatic changes (the magic `__call` delegation also routes through the Dao). Subscribers can use them to react to thumbnail-pipeline changes — Pimcore's bundled `CdnPurgeListener` uses them to dispatch `thumb-{configName}` CDN purges.

- [Composer] Bumped minimum requirement of `friendsofsymfony/jsrouting-bundle` to `3.6.0`.

### [Maintenance Mode]
- The legacy file-based maintenance mode backward-compatibility layer has been fully removed. The following deprecated static methods have been deleted from `Pimcore\Tool\Admin`:
    - `getMaintenanceModeFile()`
    - `getMaintenanceModeScheduleLoginFile()`
    - `activateMaintenanceMode()`
    - `deactivateMaintenanceMode()`
    - `isInMaintenanceMode()`
    - `isMaintenanceModeScheduledForLogin()`
    - `scheduleMaintenanceModeOnLogin()`
    - `unscheduleMaintenanceModeOnLogin()`

  If you are still using any of these methods, replace them with the `Pimcore\Maintenance\Mode\MaintenanceModeHelperInterface` service. Inject it via the service container and use `activate()`, `deactivate()`, and `isActive()` instead.

- The BC fallback that read the legacy `maintenance.php` configuration file has also been removed from `MaintenanceModeCommand`, `MaintenancePageListener`, `Bootstrap`, and `Console\Application`. Any existing `var/config/maintenance.php` file will be ignored. Ensure maintenance mode is managed exclusively through `MaintenanceModeHelperInterface`.

- `Admin::getMinimizedScriptPath()` has been removed from `Pimcore\Tool\Admin`.

### [Translations]
- `Translation::DOMAIN_ADMIN` constant is deprecated since 2026.2 and will be removed in a future release. Avoid referencing the `admin` translation domain directly.
- `Translator::$adminPath` and `Translator::$adminTranslationMapping` properties are deprecated since 2026.2.

## Pimcore 2026.1.0

### Tasks to Do Prior the Update

#### Symfony 7.3+ Required

Pimcore 13 requires **Symfony 7.3 or higher**. All Symfony 6.x components are no longer supported.

1. Update all Symfony components to version 7.3 or higher
2. Test your application thoroughly with Symfony 7.x
3. Remove any explicit Symfony 6.x version constraints from your `composer.json`

#### Migrate Folder structure for email logs
The folder structure for email logs has changed to YYYY/MM/DD/\<log filename\>.
Please execute the command `pimcore:migrate:mail-logs-folder-structure` to move the files into the new folder structure or move the files manually.


#### Database Collation: utf8mb4_unicode_520_ci

Pimcore 2026.1 now explicitly uses `utf8mb4_unicode_520_ci` as the collation for all `utf8mb4` tables and columns. Previous versions specified `DEFAULT CHARSET=utf8mb4` without an explicit `COLLATE` clause in `install.sql` and Dao `CREATE TABLE` statements. Due to MySQL/MariaDB behavior, this caused the charset's built-in default collation (for example `utf8mb4_general_ci` on MySQL 5.7 / MariaDB or `utf8mb4_0900_ai_ci` on MySQL 8) to be used instead of the database-level default (`utf8mb4_unicode_520_ci`).

This mismatch can cause issues with foreign key constraints between tables that have different collations and may lead to unexpected sorting behavior.

**Important:** Some columns intentionally use a different collation (e.g. `utf8mb4_bin` for case-sensitive keys and JSON data). These columns must **not** be changed. The queries below only target columns that use the typical default, non-binary `utf8mb4` collations (`utf8mb4_general_ci` and `utf8mb4_0900_ai_ci`); adjust this list if your server uses a different default.

Use the following SQL to identify all affected tables and columns in your database:

```sql
-- List all tables with default non-binary utf8mb4 table collations
SELECT TABLE_NAME, TABLE_COLLATION
FROM INFORMATION_SCHEMA.TABLES
WHERE TABLE_SCHEMA = 'your_database_name'
  AND TABLE_TYPE = 'BASE TABLE'
  AND TABLE_COLLATION IN ('utf8mb4_general_ci', 'utf8mb4_0900_ai_ci')
ORDER BY TABLE_NAME;

-- List all columns with default non-binary utf8mb4 collations
SELECT TABLE_NAME, COLUMN_NAME, COLUMN_TYPE, COLLATION_NAME
FROM INFORMATION_SCHEMA.COLUMNS
WHERE TABLE_SCHEMA = 'your_database_name'
  AND COLLATION_NAME IN ('utf8mb4_general_ci', 'utf8mb4_0900_ai_ci')
ORDER BY TABLE_NAME, COLUMN_NAME;
```

### [General]
- Thumbnail generation adapters now implement `Video\AdapterInterface` and `Document\AdapterInterface` and improved adapters' initialization.
- The abstract class `Pimcore\Video\Adapter` has been removed. `Pimcore\Video\Adapter\Ffmpeg` now directly implements `Pimcore\Video\AdapterInterface`. If you extended `Pimcore\Video\Adapter`, update your class to implement `Pimcore\Video\AdapterInterface` directly.
- The hard-coded space between quantity value and unit has been removed for class definition quantity fields (e.g. `AbstractQuantityValue`, `QuantityValueRange`). Spacing and formatting between value and unit is now controlled by locale- and translation-based formatting instead of being fixed in the code.
- The `reset_password` rate limiter configuration has been moved to the studio-backend bundle and is no longer part of Pimcore's core configuration.
- Removed legacy Admin UI (Classic UI) `EditmodeListener`.
- Added support for PHP `8.5` and bumped minimum requirement of Symfony to `7.4`.
- Dropped support for PHP `8.3` and Symfony `6`.
- [QuantityValue] Introduced foreign key constraints on `__unit` columns in object store, query, localized, objectbrick and fieldcollection tables for `QuantityValue`, `InputQuantityValue` and `QuantityValueRange` fields. These constraints reference `quantityvalue_units(id)` with `ON DELETE SET NULL` and `ON UPDATE CASCADE`, ensuring referential integrity. The migration automatically cleans up orphaned unit references (setting them to `NULL`) and changes the `__unit` column type from `varchar(64)` to `varchar(50)` to match the referenced `quantityvalue_units.id` column. If you have custom unit IDs longer than 50 characters, they will be truncated.

#### Composer Dependency Majors: `scheb/2fa` 8.x and `phpdocumentor/reflection-docblock` 6.x

- [Composer] The constraint for `scheb/2fa-bundle` and `scheb/2fa-google-authenticator` has been raised from `^6.0 || ^7.5` to `^8.4`. Projects still on scheb/2fa 6.x/7.x are forced onto 8.x when upgrading. Pimcore's own integration (`Pimcore\Security\User\User`, the `scheb_two_factor.security.google_authenticator` service and the admin 2FA flow) is fully compatible — no action is needed for standard setups. Review the following if your project extends 2FA (see also the [official upgrade guide](https://github.com/scheb/2fa/blob/8.x/UPGRADE.md)):
    - The priority of the two-factor authenticator has changed from `0` to `-100`. If you register custom security authenticators on a 2FA-protected firewall and rely on their order relative to the two-factor authenticator, re-check and adjust their priority.
    - With Symfony 7.4, passing an associative options array to the `UserTotpCode` and `UserGoogleTotpCode` validator constraints is deprecated; Symfony 8 no longer accepts it. Pass named constructor arguments instead (e.g. `new UserTotpCode(message: '...')`).
    - `getGoogleAuthenticatorUsername()` and `getTotpAuthenticationUsername()` on the scheb model interfaces may now return `null`; code consuming these values should handle it.
    - scheb/2fa 8.x requires PHP >= 8.4, which matches Pimcore's platform requirement, and pulls in `spomky-labs/otphp` 11.x transitively.
- [Composer] The constraint for `phpdocumentor/reflection-docblock` has been widened from `^5.2` to `^5.6 || ^6.0`, so a `composer update` may resolve to 6.x. Pimcore does not use this library directly (it is a transitive dependency of the Symfony PropertyInfo/Serializer components, which support 6.x), so no action is needed unless your own code parses docblocks with it. In that case, note for 6.x (see the [upgrade guide](https://docs.phpdoc.org/components/reflection-docblock/guides/upgrade-to-v6.html)):
    - The static `::create()` factory methods on tag classes (e.g. `Param::create()`, `Method::create()`) have been removed; create tags through `StandardTagFactory::createInstance()` instead. `StandardTagFactory` can no longer be instantiated directly with `new`.
    - `Method::getArguments()` has been removed.
    - `phpdocumentor/type-resolver` is bumped to 2.0, which replaces the legacy `Collection` type handling with real generics support (e.g. `Collection<MyClass>`).
    - If your project is not ready for 6.x, you can keep the 5.x line by requiring `"phpdocumentor/reflection-docblock": "^5.6"` in your project's `composer.json`.

#### Removed deprecated and discontinued bundles
The following bundles have been removed:
- GlossaryBundle
- SimpleBackendSearchBundle
- SeoBundle: dropped `http_error_log` feature and DB Table, and removed Document SEO Editor
- StaticRouteBundle
- WordExportBundle
- XliffBundle

### [DataObjects]

- Add a new optional `$parameters` argument to `Concrete::saveVersion()` to allow passing of arguments to events.
- Removed the following methods from `Pimcore\Model\DataObject\Service` as part of the Admin UI removal:
    - `calculateCellValue()`
    - `mapFieldname()`
    - `getDataForEditmode()` in `ManyToManyObjectRelation` and `AdvancedManyToManyObjectRelation` now uses `Element\Service::gridElementData()` instead of the removed `Service::gridObjectData()`. As a result, the returned data for each related object no longer includes computed grid columns (e.g. brick fields, localized fields, classification store values, or helper columns). Only the base element data (id, type, path, etc.) is returned. If you rely on additional field data being present in the editmode payload of these relations, you need to fetch it separately.


### [Database]
- All `utf8mb4` tables now use `utf8mb4_unicode_520_ci` as their default collation to match Doctrine's `default_table_options`
  configuration. Columns inherit this collation unless a different one is explicitly defined (for example `utf8mb4_bin`
  for case-sensitive keys). Previously, `install.sql` and Dao `CREATE TABLE` statements specified `DEFAULT CHARSET=utf8mb4`
  without an explicit `COLLATE` clause, which caused MySQL/MariaDB to assign the charset's built-in default collation
  (`utf8mb4_general_ci`) instead of the intended `utf8mb4_unicode_520_ci`.
  Existing installations need to update the collation of their tables and columns manually, details see
  'Tasks to Do Prior the Update' chapter above.

### [Models]
- Added a new optional `$parameters` argument to `AbstractUser::save()` and `AbstractUser::delete()`, as well as their interface methods, to allow passing of arguments to `UserRoleEvent`.

### [Generic Execution Engine]
- Added an `$offset` parameter to support paging in `getRunningJobsByUserId()` in `JobRunRepositoryInterface`.
- Added the possibility to pass an optional `$criteria` array to `getTotalCount()`, `getJobRunById()`, `getJobRunsByUserId()` and `getRunningJobsByUserId()` in `JobRunRepositoryInterface`.
- Added the possibility to pass optional `$ownerId` and `$executionContext` parameters to `getTotalCount()`.

### [Installer]

The installer has been completely redesigned with a **profile-based architecture**. The old individual CLI options for `pimcore:install` have been removed, and the command now uses a profile-driven setup via `--install-profile`.

#### New Command Invocation

The installer is now invoked with:

```bash
vendor/bin/pimcore-install --install-profile=App\\Install\\MyProfile
```

If you have scripts or CI pipelines that invoke `pimcore:install` with the old options, update them to use `--install-profile` with a profile class. Create an install profile implementing `InstallProfileInterface` for your project.

Please see the documentation for further information: https://docs.pimcore.com/platform/

#### Removed CLI Options

The following CLI options have been **removed**:

| Old Option | Replacement |
|---|---|
| `--mysql-host-socket` | Use `DATABASE_URL` env var (Doctrine DSN format) |
| `--mysql-username` | Use `DATABASE_URL` env var |
| `--mysql-password` | Use `DATABASE_URL` env var |
| `--mysql-database` | Use `DATABASE_URL` env var |
| `--mysql-port` | Use `DATABASE_URL` env var |
| `--mysql-ssl-cert-path` | Use `DATABASE_URL` env var |
| `--encryption-secret` | Use `PIMCORE_ENCRYPTION_SECRET` env var directly |
| `--instance-identifier` | Use `PIMCORE_INSTANCE_IDENTIFIER` env var directly |
| `--product-key` | Use `PIMCORE_PRODUCT_KEY` env var directly |
| `--install-bundles` | Bundles are now defined by the install profile's `getBundles()` method |
| `--skip-database-structure` | Use `InstallStepFilterInterface` in your profile to skip steps |
| `--skip-database-data` | Use `InstallStepFilterInterface` in your profile to skip steps |
| `--skip-database-data-dump` | Use `InstallStepFilterInterface` in your profile to skip steps |
| `--skip-database-config` | Configuration is now written to `.env.local`; to avoid writing installer-generated config, use `InstallStepFilterInterface` to skip `WriteEnv` and, if needed, `WriteDoctrineConfig` |
| `--skip-product-registration-config` | Configuration is now written to `.env.local`; to avoid writing installer-generated config, use `InstallStepFilterInterface` to skip `WriteEnv` |
| `--only-steps` | Use `InstallStepFilterInterface` to control which `InstallStep` enum values are skipped |

The options `--admin-username` and `--admin-password` are **retained** but now also accept the env vars `PIMCORE_ADMIN_USER` and `PIMCORE_ADMIN_PASSWORD` respectively.

#### New CLI Options

| New Option | Description |
|---|---|
| `--install-profile` | **(Required)** FQCN of the install profile class implementing `InstallProfileInterface` |
| `--env-definition` | FQCN(s) of additional `EnvVarDefinitionInterface` implementations (repeatable) |
| `--post-install-commands` | FQCN(s) of `PostInstallCommandsProviderInterface` implementations (repeatable) |
| `--skip-validation` | Skip env var validation (no value = skip all; with value = skip by key/class/FQCN) |

#### Removed Environment Variables (`PIMCORE_INSTALL_*` Prefix)

All `PIMCORE_INSTALL_*` environment variables have been **removed**. The old installer derived env vars by prepending `PIMCORE_INSTALL_` to the uppercased option name. These are replaced by standard env var names:

`DATABASE_URL` uses Doctrine DSN syntax and can describe either a TCP connection (for example `mysql://user:pass@host:3306/dbname`) or a unix socket connection.

| Old Env Var | New Env Var |
|---|---|
| `PIMCORE_INSTALL_ADMIN_USERNAME` | `PIMCORE_ADMIN_USER` |
| `PIMCORE_INSTALL_ADMIN_PASSWORD` | `PIMCORE_ADMIN_PASSWORD` |
| `PIMCORE_INSTALL_MYSQL_HOST_SOCKET` | `DATABASE_URL` (Doctrine DSN format, e.g. `mysql://user:pass@localhost/dbname?unix_socket=/var/run/mysqld/mysqld.sock`) |
| `PIMCORE_INSTALL_MYSQL_USERNAME` | `DATABASE_URL` |
| `PIMCORE_INSTALL_MYSQL_PASSWORD` | `DATABASE_URL` |
| `PIMCORE_INSTALL_MYSQL_DATABASE` | `DATABASE_URL` |
| `PIMCORE_INSTALL_MYSQL_PORT` | `DATABASE_URL` |
| `PIMCORE_INSTALL_MYSQL_SSL_CERT_PATH` | `DATABASE_URL` |
| `PIMCORE_INSTALL_ENCRYPTION_SECRET` | `PIMCORE_ENCRYPTION_SECRET` |
| `PIMCORE_INSTALL_INSTANCE_IDENTIFIER` | `PIMCORE_INSTANCE_IDENTIFIER` |
| `PIMCORE_INSTALL_PRODUCT_KEY` | `PIMCORE_PRODUCT_KEY` |
| `PIMCORE_INSTALL_INSTALL_BUNDLES` | Removed — bundles are defined by the profile |

#### Configuration Output Changes

The installer no longer writes the former local/user configuration YAML files for database and product registration settings. These values are now written to **`.env.local`** using Symfony Flex-style section markers (`###> section-name ###` / `###< section-name ###`). The installer still generates `config/packages/doctrine_mapping_types.yaml` for Doctrine mapping types.

| Old Config File | New Location |
|---|---|
| `config/local/database.yaml` | `.env.local` (`DATABASE_URL`) |
| `config/local/product_registration.yaml` | `.env.local` (`PIMCORE_ENCRYPTION_SECRET`, `PIMCORE_INSTANCE_IDENTIFIER`, `PIMCORE_PRODUCT_KEY`) |
| `system.yml` / `system.template.yml` | Legacy system config files are no longer written by the installer |

#### Removed Classes and Events

- `Pimcore\Bundle\InstallBundle\SystemConfig\ConfigWriter` — removed (no more YAML config writing)
- `Pimcore\Bundle\InstallBundle\Event\BundleSetupEvent` — removed (bundles are now defined by the profile)
- `Pimcore\Bundle\InstallBundle\DependencyInjection\Configuration` — removed (no more `pimcore_install.parameters.database_credentials` config tree)
- The `config/installer.yaml` option `pimcore_install.parameters.database_credentials` is no longer supported. Use `DATABASE_URL` env var or the interactive installer prompts instead.

#### Two-Phase Architecture

The installer now runs in two phases:
1. **Phase 1** (lightweight `InstallerKernel`): Collects and validates all env vars from the profile's `EnvVarDefinitionInterface` implementations, writes `.env.local`, writes Doctrine config.
2. **Phase 2** (real `App\Kernel`): Sets up the database, imports data sources, creates admin user, registers and installs bundles, runs post-install commands.

#### Profile Extensibility

Install profiles can implement additional interfaces for advanced control:
- `InstallStepFilterInterface` — skip specific install steps (useful for PaaS environments)
- `PostInstallHookInterface` — run custom PHP code near the end of phase 2, before finalization steps such as cache clearing and install marker cleanup
- `DataSourceInterface` — import SQL dumps or other data during installation

### Doctrine `enum` Mapping Type Removed

The `enum: string` Doctrine mapping type is no longer registered; only the `bit: boolean` mapping remains. The minimum `doctrine/dbal` requirement was raised to `^4.4`, where the explicit `enum` mapping is no longer needed.

**Action required for existing installations:** Please check your Doctrine configuration for any registered mapping types and remove the `enum: string` mapping if it is present.

### [OpenSearch / Elasticsearch DSN Configuration]

Search engine configuration now uses DSN-based env vars instead of separate host/port/authentication parameters:

- **OpenSearch:** `PIMCORE_OPENSEARCH_DSN=opensearch://admin:admin@localhost:9200?ssl=true`
- **Elasticsearch:** `PIMCORE_ELASTICSEARCH_DSN=elasticsearch://elastic:changeme@localhost:9200`

The DSN is parsed at runtime in the client factory.
The old configuration approach with separate `hosts` arrays in YAML is replaced by a single `dsn` config option.

### [Messenger Transport DSN Changes]

**This is a breaking change for existing installations.**

The `PIMCORE_MESSENGER_TRANSPORT_DSN_PREFIX` env var (previously named `PIMCORE_MESSENGER_TRANSPORT_DSN`) format has changed.
It must now include a **trailing separator** for queue name concatenation, because Pimcore bundle configs append queue names directly to this value.

**Before (old format):**
```
PIMCORE_MESSENGER_TRANSPORT_DSN=doctrine://default
```

**After (new format):**
```
# Doctrine
PIMCORE_MESSENGER_TRANSPORT_DSN_PREFIX=doctrine://default?queue_name=

# AMQP
PIMCORE_MESSENGER_TRANSPORT_DSN_PREFIX=amqp://guest:guest@rabbit:5672/%2f/

# Redis
PIMCORE_MESSENGER_TRANSPORT_DSN_PREFIX=redis://localhost:6379/
```

All Pimcore bundle transport configs now use the container parameter `%pimcore.messenger.transport_dsn_prefix%` with direct concatenation:

```yaml
framework:
    messenger:
        transports:
            pimcore_core: '%pimcore.messenger.transport_dsn_prefix%pimcore_core'
            pimcore_maintenance: '%pimcore.messenger.transport_dsn_prefix%pimcore_maintenance'
```

A container-level default is provided in `bundles/CoreBundle/config/pimcore/default.yaml`:

```yaml
parameters:
    env(PIMCORE_MESSENGER_TRANSPORT_DSN_PREFIX): 'doctrine://default?queue_name='
```
If you have `PIMCORE_MESSENGER_TRANSPORT_DSN_PREFIX` (or the old `PIMCORE_MESSENGER_TRANSPORT_DSN`) explicitly set in your `.env` or environment, update its value to include the trailing separator and use the new name. For Doctrine, change `doctrine://default` to `doctrine://default?queue_name=`. Failure to do this will result in invalid transport DSNs like `doctrine://defaultpimcore_core`.
If you have custom transport definitions in your bundle or project YAML that hardcode `doctrine://default?queue_name=`, replace them with `'%pimcore.messenger.transport_dsn_prefix%'` concatenation to support backend-agnostic transport switching.

### Symfony Templating Component Removed

The `Symfony\Component\Templating\EngineInterface` and related services have been completely removed.

**What's Removed:**

-   `pimcore.templating.engine.delegating` service
-   `Symfony\Component\Templating\EngineInterface` support
-   `Pimcore\Templating\TwigDefaultDelegatingEngine` class

**Action Required:**
Update your code to use `Twig\Environment` directly instead of `EngineInterface`.

### QuantityValue Formatting Changes

-   The space between QuantityValue value and unit is going to be removed. Please make sure any custom code that relies on the space is updated accordingly.

### Deprecated Kernel Extension Hooks

Overriding `Pimcore\Kernel::configureContainer()` and `Pimcore\Kernel::configureRoutes()` is now deprecated and will be removed in **Pimcore 2027.1**.

These methods were exposed as `protected` on `Pimcore\Kernel` via trait aliases of `Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait`'s **private** methods. Symfony does not consider them part of its public API and has changed their signatures between minor versions, which can break Pimcore subclasses on Symfony upgrades.

**Migration:**

Replace overrides of `configureContainer()` with one of the following stable, public extension points:

-   Move container configuration to `config/packages/*.yaml` (or `config/packages/<env>/*.yaml`).
-   Add a [compiler pass](https://symfony.com/doc/current/service_container/compiler_passes.html) for programmatic container manipulation.
-   Override the public `Pimcore\Kernel::registerContainerConfiguration(LoaderInterface $loader)` method directly. Call `parent::registerContainerConfiguration($loader)` first, then load additional configuration via `$loader->load(...)`.

Replace overrides of `configureRoutes()` with one of the following:

-   Move routes to `config/routes/*.yaml`.
-   Register a custom routing loader as a service tagged `routing.loader`.


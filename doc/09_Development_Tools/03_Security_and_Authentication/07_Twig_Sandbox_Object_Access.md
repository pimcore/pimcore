# Twig Sandbox Object & Function Access (Blocklist / Allowlist)

Pimcore renders certain user-authored Twig templates - Email documents (subject &
body), and DataObject `Layout\Text` (Dynamic Text) components - inside a Twig
[sandbox](https://twig.symfony.com/doc/3.x/api.html#sandbox-extension). The sandbox
restricts which tags, filters and functions a template may use (see
[Email Framework](../05_Email_Framework/README.md#sandbox-restrictions))
and, independently, which **PHP objects** a template is allowed to call methods or
read properties on, and which `pimcore_*` **functions** are callable.

Both are enforced by `Pimcore\Twig\Sandbox\SecurityPolicy` and are configurable via
`templating_engine.twig.sandbox_security_policy`. Object access supports both a
denylist and an allowlist mode, described below; function access is denylist-only.
Every built-in denylist described in this document (`blocked_classes`,
`blocked_functions`, `hard_blocked_methods`, `hard_blocked_method_patterns`) is defined as the *default value* of
its config option in `bundles/CoreBundle/config/pimcore/default.yaml` - a site's own config for the
same option is merged with (appended to) that default, not substituted for it, so extending one of
these options cannot accidentally drop the shipped defaults. The one exception is code that builds
`SecurityPolicy` itself without passing `hardBlockedMethodPatterns`: the class then applies a built-in
copy of the `hard_blocked_method_patterns` default (kept identical to the configuration default by a test)
so that such consumers are protected as well.

## Object access: two modes

The policy supports two mutually exclusive modes:

- **Blocklist mode (default)** - every object is reachable *except* instances of a
  denylist of classes. Pimcore's `blocked_classes` default covers the database/
  infrastructure layer (`Pimcore\Model\Dao\AbstractDao`, `Doctrine\DBAL\Connection`,
  `PDO`, `PDOStatement`, Symfony's `ContainerInterface`, `Process`),
  `Pimcore\Model\User` (whose getters expose the password hash and password
  recovery token) and the current request together with the global `app`
  variable that gives access to it (`AppVariable`, `RequestStack`, `Request`,
  `ParameterBag`, `HeaderBag`, `SessionInterface`) - the request carries the
  server variables including the environment, the headers, the cookies and the
  session. Set `blocked_classes` to add more classes to this denylist.
- **Allowlist mode** - as soon as `allowed_classes` contains at least one entry, the
  policy switches to allow only instances of the listed classes (and their
  subclasses). **The entire `blocked_classes` denylist is deactivated in this
  mode** - every object that is not an instance of an allowed class is denied,
  regardless of what `blocked_classes` contains.

A blocklist is inherently open-ended: it must enumerate every class whose data must
stay out of templates, and any class added to the codebase later (or reachable via
a getter that returns a different object) can accidentally slip through. An
allowlist inverts this: only the classes a site explicitly trusts for template
rendering are reachable, so newly introduced classes are denied by default. Prefer
allowlist mode wherever the set of objects passed into a sandboxed template
(`Mail::setParams()`, `Layout\Text` context) is small and known.

## Hard-blocked methods

`Pimcore\Model\Asset` is deliberately **not** on the `blocked_classes` denylist -
templates commonly need it for filename/thumbnail access. But its content-returning
methods (`getData`, `getStream`, `getLocalFile`, `getTemporaryFile`) would let a
template read the raw bytes of any asset, bypassing that asset's workspace ACL.
These methods - together with `User::getPassword`, `User::getPasswordRecoveryToken`
and `User::getTwoFactorAuthentication` (returns the MFA secret alongside the rest of
the 2FA config) - are hard-blocked via the `hard_blocked_methods` option: unlike
`blocked_classes`, this check is **not** bypassed by allowlist mode. Even a site
that explicitly allowlists `Asset` or `User` cannot make these specific methods
template-reachable again. `hard_blocked_methods` can be extended (a site can add
further FQCN => methods entries on top of the shipped default), but the shipped
entries themselves stay in effect - since config for this option is merged with the
default rather than replacing it - keeping a small number of secret/content-returning
getters closed off no matter how the rest of the policy is configured.

### Content-model mutation methods

Sandboxed templates only ever need to *read* content. The mutation methods of the
content-model classes are therefore hard-blocked as well, so a template cannot
delete, rename or overwrite elements it was handed (or looked up via `pimcore_object`,
`pimcore_asset`, `pimcore_document`, ...):

- `hard_blocked_methods` blocks `delete`, `save` and `saveVersion` on
  `Pimcore\Model\DataObject\AbstractObject` (which covers concrete objects **and**
  DataObject folders), `Pimcore\Model\Asset` and `Pimcore\Model\Document`.
- `hard_blocked_method_patterns` blocks method *families* that cannot be enumerated by
  exact name, because the setters are generated dynamically and several methods write
  directly without a later `save()` call. By default every method whose name starts with
  `set`, `save`, `delete`, `dump`, `update`, `create`, `unlock`, `add`, `remove`, `clear`,
  `clean`, `correct`, `trigger`, `rename`, `generate`, `rewrite`, `enable`, `disable`, `batch`,
  `import`, `lock`, `restore` or `flush`
  (case-insensitive, e.g. `setKey`, `saveIndex`, `deleteAutoSaveVersions`, `dumpClass`, the
  static `create()` factories, `unlockPropagate`, `addMetadata`, `removeProperty`,
  `clearThumbnails`) is blocked on `Pimcore\Model\AbstractModel`, the common base class of
  all Pimcore models. This covers not only elements but also every model a template can
  reach through an allowed getter (e.g. `getClass()` => `ClassDefinition`, `getVersions()`,
  `getDependencies()`), so these cannot be used to bypass the rules above. The same verbs
  (plus `classSaved`, `classDeleted`, `verify*` and `calculate*`: `verifyPassword()` can rehash and save
  the object, `calculateDelta()` inserts relation rows) are blocked on
  `Pimcore\Model\DataObject\ClassDefinition\Data` (field definitions reachable through
  `getFieldDefinition()`, whose `save($object)`/`delete($object)` persist immediately), and the mutating methods of
  `Pimcore\Model\DataObject\Data\UrlSlug` (persisted URL slug values, which are not models)
  are blocked as well. On `Pimcore\Model\DataObject\ClassDefinition\Layout` (layout elements,
  reachable through the `layout` variable of the Dynamic Text layout or through the class layout
  definitions) every method starting with `set`, `enrich`, `render`, `add`, `remove`, `clear`,
  `delete`, `save`, `dump`, `update`, `create`, `trigger`, `rename`, `generate`, `rewrite`,
  `enable`, `disable`, `batch`, `import`, `lock`, `restore` or `flush` is blocked (e.g. `setHtml()`,
  `enrichLayoutDefinition()`); read-only getters such as `getName()` or `getHtml()` stay callable.
- On field definitions the admin-UI (de)serialisation methods (every method whose name
  contains `editmode`, e.g. `getDataFromEditmode`) are blocked too: they accept
  caller-supplied data and can persist (the `Consent` field definition writes a `Note`).
- A few `get*` methods persist as a side effect, or return an object whose own methods are not
  model methods and therefore outside the rules above, and cannot be told apart by name. They are
  blocked by exact name through `hard_blocked_method_patterns` (case-insensitive, and part of the
  built-in defaults): `Pimcore\Model\Asset\Image::getDimensions()`
  stores dimensions read from a caller-chosen file path (use `getWidth()` / `getHeight()` in
  templates), `Pimcore\Model\Asset\Image::getImageTransformInstance()` returns the global image
  adapter, which is not a model and so is not covered by the rules above, and
  `Pimcore\Model\DataObject\Data\UrlSlug::getAction()` deletes the slug
  when its field definition no longer exists.
- Navigation containers and pages (`Pimcore\Navigation\Container` and its subclasses, as returned by
  `pimcore_build_nav()`) are read-only: every method starting with `add`, `set`, `remove`, `clear`,
  `notify` or `factory`, and the magic `__construct`, `__set` and `__unset`, is blocked. Reading and
  rendering a navigation (`getPages()`, `count()`, iteration, `getLabel()`, `pimcore_render_nav()`) still works.
  To change a navigation, use the `rootCallback` / `pageCallback` options in a non-sandboxed template or in PHP.
- Document editables (`Pimcore\Model\Document\Editable` and its subclasses, as returned by the
  editable functions such as `pimcore_input()` or `pimcore_renderlet()`) cannot be rendered: `frontend`, `render`,
  `admin`, `renderIndex`, `content`, `start`, `end`, `loop` and every method starting with `block` are blocked
  (case-insensitive). Rendering an editable can start a nested template render or a controller sub-request, which
  would run with the identity of the user who renders the sandboxed template. Read-only getters such as `getData()`,
  `isEmpty()` or `getCount()` stay callable. Independently of the policy, Pimcore refuses to render a controller or
  fragment sub-request (`EditableHandler::renderAction()`, `ActionRenderer::render()`) or an areabrick
  (`EditableHandler::renderAreaFrontend()`, also reached through `pimcore_iterate_block()` or by printing an
  areablock) while a sandboxed render is in progress.

Models additionally cannot be used to reach their DAO: `AbstractModel::__call()` forwards every
method a model does not declare to its DAO, so a template call such as `asset.beginTransaction()`,
`asset.moveThumbnailCache()` or `object.getVersionCountForUpdate()` (which takes row locks) would run
database-layer code. Such calls are always denied (also in allowlist mode), as are direct calls of the
magic methods themselves (`asset.__call('delete', [])`). Only the read operations that listings delegate to
their DAO pass: `load`, `loadIdList`, `loadIdPathList`, `getTotalCount`, `getCount` and `count`. Models that
serve their own accessors through an overridden `__call()` (for example `ObjectMetadata`) are not affected.

Static methods of models (for example the `getList()`, `getById()` and `getByPath()` factories) cannot be
called on a model instance from a sandboxed template either. This check does not depend on the method name
and is always enforced, also in allowlist mode. Pass the elements or listings a template needs as template
parameters instead. In addition, `getValueFromParent()` and `getRelationData()` of
`Pimcore\Model\DataObject\Concrete` and of object brick data (`Pimcore\Model\DataObject\Objectbrick\Data\AbstractData`)
are always hard-blocked, also for a policy built without arguments: use the regular field getters, which already
resolve inherited values.

### Closures and methods taking callables

The policy does not see the arguments of a method call, so it cannot tell which PHP function a template names
in a string. The following calls are therefore always refused, also in allowlist mode, with an empty
`hard_blocked_method_patterns` list and for a policy built without arguments:

- every method and property of a `Closure` (a template gets one as soon as it writes an arrow function, e.g.
  `x => x`). Arrow functions passed to filters such as `filter`, `map` or `sort` keep working, because their
  bodies are checked by the sandbox like the rest of the template.
- every method that declares a parameter of type `callable`, also as part of a nullable or union type (for
  example `macro()` and `serializeUsing()` of Carbon dates). Parameters typed `Closure` are not affected.
- `unserialize()` and `__unserialize()` of `ArrayObject`, `ArrayIterator` and the placeholder containers, and
  the magic methods `__unserialize`, `__wakeup`, `__set_state`, `__call` and `__callStatic` on any object.
- any method name that is not a declared public method of the object and would therefore be dispatched through
  its `__call()`. Exempt are models (see above), Carbon dates, navigation containers and pages, the
  `pimcore_navigation` helper, the placeholder/head helpers, `StructuredTable` values and block items, whose
  magic accessors are part of the supported template API.
- `getObjectVar()` and `getObjectVars()` of models and of the data object values that return raw properties,
  and `mixin()` of Carbon dates (also listed in the shipped `hard_blocked_methods`).

The shipped `blocked_classes` additionally lists `Closure`, `Pimcore\Model\Version\Adapter\VersionStorageAdapterInterface`
and the PSR and Symfony event dispatcher interfaces.

Code that builds `Pimcore\Twig\Sandbox\SecurityPolicy` itself (for example a bundle with its own
sandbox) gets the same patterns without passing anything: when the `hardBlockedMethodPatterns`
constructor argument is omitted (`null`) the policy applies its built-in defaults, which mirror the
configuration defaults shown below. Pass an explicit array (an empty one disables them) to override.

`hard_blocked_method_patterns` is a FQCN => list-of-PCRE-patterns map. Keys are matched
with `instanceof` exactly like `hard_blocked_methods`, a pattern is matched against
the method name with `preg_match()`, and the check is **not** bypassed by allowlist
mode. Like the other options it is merged with (appended to) the shipped default, so a
site can add further classes/patterns but cannot remove the defaults. Use the `i` flag
in your own patterns: PHP method names are case-insensitive. Patterns are validated
when the configuration is loaded and a malformed pattern is rejected (the policy fails
closed instead of silently ignoring a broken deny rule); a PCRE runtime error while
matching also denies the call.

**Behaviour change:** the blocked method names also cover the query-building setters of a
`Listing` (e.g. `setCondition()`, `setLimit()`, `addConditionParam()`), which cannot be told
apart by name; allowlist mode does not bring them back. Fetch such data in PHP and pass the
result to the template. The read operations (`get*`, `is*`, `has*`, `count`, `load`, `render`, ...)
and custom helper names outside the blocked families are unaffected.

Read access through `get*`, `is*` and `has*` methods (`getId`, `getKey`, `getFilename`, `isPublished`, ...) is unaffected.

## Function access

The `functions` option (see [Email Framework](../05_Email_Framework/README.md#sandbox-restrictions))
is an explicit allowlist: a function must be listed there to be callable from a
sandboxed template. Independently, any Twig function whose name starts with
`pimcore_` is additionally auto-allowed, except for the `blocked_functions` denylist.
By default, that denylist contains `pimcore_user` (see
[Hard-blocked methods](#hard-blocked-methods) above for why `User` getters are
additionally hard-blocked at the object layer regardless), `pimcore_dump`, which
dumps any value it is given without going through the object checks of the policy
(so it would also dump objects whose methods and properties a template may not access),
`pimcore_file_exists`,
which calls PHP's `is_file()` directly on its argument and would otherwise let a
sandboxed template use its boolean result as a filesystem-existence oracle for any
path reachable by the PHP process (GHSA-7m33-xgw9-j3g7), and
`pimcore_asset_version_preview` / `pimcore_image_version_preview`, which read the
contents of an arbitrary file (base64-encoded) and then delete it - letting a
sandboxed template read and destroy any file reachable by the PHP process, e.g.
`.env` or other configuration holding credentials (GHSA-f5q9-27jc-vxm9), and
`pimcore_website_config`, which returns the complete website configuration -
including secrets such as the private reCAPTCHA key - when called without a key,
and a single configured value (potentially a secret) when called with one
(GHSA-fq3q-7w2w-8q9f).

All other `pimcore_*` functions - including the other id/path lookup functions,
`pimcore_asset`, `pimcore_asset_by_path`, `pimcore_document`,
`pimcore_document_by_path`, `pimcore_document_wrap_hardlink`, `pimcore_object`,
`pimcore_object_by_path`, `pimcore_object_classificationstore_group`,
`pimcore_object_brick_definition_key`, `pimcore_site`, `pimcore_site_by_root_id`,
`pimcore_site_by_domain`, `pimcore_site_current` - are auto-allowed by default, so
existing template rendering is unaffected. Each of these hands back a live model
instance looked up by an arbitrary id/path, which a sandboxed template can then call
further getters on to reach data outside its intended scope. **For a high-security
setup, add these to `blocked_functions`** (they're listed, commented out, in
`default.yaml` - uncomment or copy them into a site's own config) to restore the
stricter posture:

```yaml
pimcore:
    templating_engine:
        twig:
            sandbox_security_policy:
                blocked_functions:
                    - pimcore_asset
                    - pimcore_asset_by_path
                    - pimcore_document
                    - pimcore_document_by_path
                    - pimcore_document_wrap_hardlink
                    - pimcore_object
                    - pimcore_object_by_path
                    - pimcore_object_classificationstore_group
                    - pimcore_object_brick_definition_key
                    - pimcore_site
                    - pimcore_site_by_root_id
                    - pimcore_site_by_domain
                    - pimcore_site_current
```

### Enabling a function that is blocked by default

A function that is listed explicitly in the `functions` allowlist is allowed **regardless of
`blocked_functions`** - the allowlist is checked first, the denylist only restricts the
`pimcore_` auto-allow. So a site can enable one of the functions that are blocked out of the
box at any time, without having to touch the shipped denylist (which cannot be shortened by
configuration, see [Notes](#notes)). For example, to use `pimcore_dump` while debugging a template:

```yaml
pimcore:
    templating_engine:
        twig:
            sandbox_security_policy:
                functions:
                    - pimcore_dump
```

Clear the container cache afterwards (`bin/console cache:clear`) and remove the entry again
when you are done.

> `pimcore_dump` dumps any value it is given without going through the object checks of the
> policy, so a sandboxed template can use it to print data that it may not access otherwise
> (for example the `app` variable with the current request). Enable it only where the templates
> are written by trusted people, preferably only for a debug session or in a development
> environment (e.g. in a `when@dev` block of the config), and the same applies to every other
> function you allow this way.

## Configuration

`blocked_classes`, `blocked_functions`, `hard_blocked_methods` and `hard_blocked_method_patterns` already default to
Pimcore's built-in denylists in `default.yaml` (shown below, abbreviated) - a site's
own `config/packages/pimcore.yaml` only needs to list what it wants to *add* on top of
those defaults:

```yaml
pimcore:
    templating_engine:
        twig:
            sandbox_security_policy:
                tags: ['set']
                filters: ['escape', 'trans', 'default']
                functions: ['path', 'asset']
                # Defaults to the built-in class denylist (Dao/Connection/PDO/.../User) -
                # a site's own config is appended to it. Only consulted while
                # allowed_classes is empty.
                blocked_classes:
                    - Pimcore\Model\Dao\AbstractDao
                    - Doctrine\DBAL\Connection
                    - PDO
                    - PDOStatement
                    - Symfony\Component\DependencyInjection\ContainerInterface
                    - Symfony\Component\Process\Process
                    - Pimcore\Model\User
                    - Symfony\Bridge\Twig\AppVariable
                    - Symfony\Component\HttpFoundation\RequestStack
                    - Symfony\Component\HttpFoundation\Request
                    - Symfony\Component\HttpFoundation\ParameterBag
                    - Symfony\Component\HttpFoundation\HeaderBag
                    - Symfony\Component\HttpFoundation\Session\SessionInterface
                # Non-empty => object allowlist mode. Deactivates the class denylist entirely.
                allowed_classes: []
                # Defaults to the built-in pimcore_* function denylist - a site's own
                # config is appended to it. Only pimcore_user, pimcore_dump, pimcore_file_exists,
                # pimcore_asset_version_preview, pimcore_image_version_preview and
                # pimcore_website_config are blocked out of the box; the id/path lookup
                # functions below are shipped commented out - uncomment them (or add the
                # equivalent to a site's own config) for a high-security setup.
                blocked_functions:
                    # - pimcore_asset
                    # - pimcore_asset_by_path
                    # - pimcore_document
                    # - pimcore_document_by_path
                    # - pimcore_document_wrap_hardlink
                    # - pimcore_object
                    # - pimcore_object_by_path
                    # - pimcore_object_classificationstore_group
                    # - pimcore_object_brick_definition_key
                    # - pimcore_site
                    # - pimcore_site_by_root_id
                    # - pimcore_site_by_domain
                    # - pimcore_site_current
                    - pimcore_user
                    - pimcore_file_exists
                    - pimcore_asset_version_preview
                    - pimcore_image_version_preview
                    - pimcore_dump
                    - pimcore_website_config
                # FQCN => method names that are never callable, regardless of
                # blocked_classes/allowed_classes. Defaults to a small set of
                # secret/content-returning getters - a site's own config is merged
                # with (not substituted for) this default.
                hard_blocked_methods:
                    Pimcore\Model\User:
                        - getPassword
                        - getPasswordRecoveryToken
                        - getTwoFactorAuthentication
                    Pimcore\Model\Asset:
                        - getData
                        - getStream
                        - getLocalFile
                        - getTemporaryFile
                        - delete
                        - save
                        - saveVersion
                    Pimcore\Model\DataObject\AbstractObject:
                        - delete
                        - save
                        - saveVersion
                    Pimcore\Model\DataObject\Concrete:
                        - getValueFromParent
                        - getRelationData
                    Pimcore\Model\DataObject\Objectbrick\Data\AbstractData:
                        - getValueFromParent
                        - getRelationData
                    Pimcore\Model\Document:
                        - delete
                        - save
                        - saveVersion
                # FQCN => PCRE patterns for method families that can't be listed by exact
                # name (dynamic setters, save*/delete* variants). Never callable, regardless
                # of blocked_classes/allowed_classes; merged with this default.
                hard_blocked_method_patterns:
                    Pimcore\Model\AbstractModel:
                        - '/^(set|save|delete|dump|update|create|unlock|add|remove|clear|clean|correct|trigger|rename|generate|rewrite|enable|disable|batch|import|lock|restore|flush)/i'
                    Pimcore\Model\DataObject\ClassDefinition\Data:
                        - '/^(set|save|delete|dump|update|create|unlock|add|remove|clear|clean|correct|trigger|rename|generate|rewrite|enable|disable|class(saved|deleted)|verify|calculate)/i'
                        - '/editmode/i'
                    Pimcore\Model\DataObject\ClassDefinition\Layout:
                        - '/^(set|enrich|render|add|remove|clear|delete|save|dump|update|create|trigger|rename|generate|rewrite|enable|disable|batch|import|lock|restore|flush)/i'
                    Pimcore\Model\Asset\Image:
                        - '/^(getDimensions|getImageTransformInstance)$/iD'
                    Pimcore\Model\DataObject\Data\UrlSlug:
                        - '/^(set|save|delete|create|handle)/i'
                        - '/^getAction$/iD'
                    Pimcore\Navigation\Container:
                        - '/^(add|set|remove|clear|notify|factory|__(construct|set|unset))/i'
```

### Example: allowlist mode

If a site only ever passes a handful of DTOs/value objects into sandboxed
templates (e.g. an order confirmation email that only needs `firstName`,
`lastName` and a `product` DataObject), lock the sandbox down to exactly those
classes:

```yaml
pimcore:
    templating_engine:
        twig:
            sandbox_security_policy:
                functions: ['path', 'asset']
                allowed_classes:
                    - 'Pimcore\Model\DataObject\Product'
                    - 'App\Mail\OrderConfirmationData'
```

With this configuration, `blocked_classes` is ignored entirely - any object that is
not a `Product` or `OrderConfirmationData` (or a subclass) raises
`Twig\Sandbox\SecurityNotAllowedMethodError` / `SecurityNotAllowedPropertyError` when
a template tries to call a method or read a property on it.

### Example: extending the denylist

If switching to a full allowlist is not feasible (e.g. many different DataObject
classes are legitimately passed into templates), extend the denylist instead to
explicitly deny further classes whose getters return sensitive data - e.g. a
custom service locator or a DTO wrapping credentials:

```yaml
pimcore:
    templating_engine:
        twig:
            sandbox_security_policy:
                blocked_classes:
                    - 'App\Service\SecretsProvider'
```

A site's own config for `blocked_classes` is merged with Pimcore's shipped default,
not substituted for it, so this results in the built-in denylist *plus*
`App\Service\SecretsProvider` - not just the single entry shown above.

### Example: extending the function denylist

```yaml
pimcore:
    templating_engine:
        twig:
            sandbox_security_policy:
                blocked_functions:
                    - 'pimcore_element_tags'
```

## Notes

- `blocked_classes`/`allowed_classes` accept any fully qualified class or interface
  name; matching uses `instanceof`, so subclasses/implementations are covered
  automatically, and a configured class that doesn't exist (e.g. an optional bundle
  that isn't installed) is skipped silently.
- `blocked_functions` accepts exact Twig function names (as used in a template,
  e.g. `pimcore_user`) and is matched by string comparison.
- `hard_blocked_methods` keys are FQCNs, matched the same way as `blocked_classes`;
  each value is a list of method names, matched by string comparison.
- `hard_blocked_method_patterns` keys are FQCNs, matched the same way as `blocked_classes`;
  each value is a list of PCRE patterns (including delimiters and flags), matched against
  the method name with `preg_match()`.
- `blocked_classes`, `blocked_functions`, `hard_blocked_methods` and
  `hard_blocked_method_patterns` are Symfony
  config array nodes, so a site's own value for any of them is merged with (appended
  to) Pimcore's default rather than replacing it - there is no config-only way to
  remove an entry from the shipped defaults. A function that is blocked by default can
  still be enabled by listing it in the `functions` allowlist, see
  [Enabling a function that is blocked by default](#enabling-a-function-that-is-blocked-by-default).
- The object and function mechanisms are independent of each other, and both are
  independent from the `tags` / `filters` allowlists, which still apply as before.
- Changing these settings requires clearing the Symfony container cache
  (`bin/console cache:clear`) since the security policy is wired as a container
  parameter.

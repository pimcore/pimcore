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

namespace Pimcore\Twig\Sandbox;

use ArrayIterator;
use ArrayObject;
use Closure;
use InvalidArgumentException;
use Pimcore\Model\AbstractModel;
use Pimcore\Twig\Extension\Templating\Placeholder\AbstractExtension as PlaceholderExtension;
use ReflectionMethod;
use Twig\Sandbox\SecurityNotAllowedFilterError;
use Twig\Sandbox\SecurityNotAllowedFunctionError;
use Twig\Sandbox\SecurityNotAllowedMethodError;
use Twig\Sandbox\SecurityNotAllowedPropertyError;
use Twig\Sandbox\SecurityNotAllowedTagError;
use Twig\Sandbox\SecurityPolicyInterface;

/**
 * Represents a security policy which needs to be enforced when sandbox mode is enabled.
 *
 * @author Fabien Potencier <fabien@symfony.com>
 */
final class SecurityPolicy implements SecurityPolicyInterface
{
    /**
     * Built-in mutation-method patterns, used when no patterns are passed to the constructor so that
     * consumers which build their own policy (and do not know this option) are protected as well.
     * Mirrors the `sandbox_security_policy.hard_blocked_method_patterns` default in default.yaml.
     */
    private const DEFAULT_HARD_BLOCKED_METHOD_PATTERNS = [
        'Pimcore\\Model\\AbstractModel' => ['/^(set|save|delete|dump|update|create|unlock|add|remove|clear|clean|correct|trigger|rename|generate|rewrite|enable|disable|batch|import|lock|restore|flush)/i'],
        'Pimcore\\Model\\DataObject\\ClassDefinition\\Data' => ['/^(set|save|delete|dump|update|create|unlock|add|remove|clear|clean|correct|trigger|rename|generate|rewrite|enable|disable|class(saved|deleted)|verify|calculate)/i', '/editmode/i'],
        'Pimcore\\Model\\DataObject\\ClassDefinition\\Layout' => ['/^(set|enrich|render|add|remove|clear|delete|save|dump|update|create|trigger|rename|generate|rewrite|enable|disable|batch|import|lock|restore|flush)/i'],
        'Pimcore\\Model\\Asset\\Image' => ['/^(getDimensions|getImageTransformInstance)$/iD'],
        'Pimcore\\Model\\DataObject\\Data\\UrlSlug' => ['/^(set|save|delete|create|handle)/i', '/^getAction$/iD'],
        'ArrayObject' => ['/^(uasort|uksort|setIteratorClass|exchangeArray)$/iD'],
        'ArrayIterator' => ['/^(uasort|uksort|setIteratorClass|exchangeArray)$/iD'],
        'Pimcore\\Twig\\Extension\\Templating\\Placeholder\\AbstractExtension' => [
            '/^(uasort|uksort|setIteratorClass|exchangeArray)$/iD',
        ],
        'Pimcore\\Navigation\\Container' => ['/^(add|set|remove|clear|notify|factory|__(construct|set|unset))/i'],
        // editables are read-only in the sandbox: their rendering entry points render templates or
        // controller fragments in the context of the user who renders the sandboxed template
        'Pimcore\\Model\\Document\\Editable' => [
            '/^(frontend|render|admin|renderIndex|content|start|end|loop)$/iD',
            '/^block/i',
        ],
    ];

    /**
     * Built-in hard-blocked methods, always merged with the configured ones so that consumers which
     * build their own policy are protected as well. Mirrored by the
     * `sandbox_security_policy.hard_blocked_methods` default in default.yaml.
     *
     * These methods dispatch to other methods by a name built from their arguments, or use their
     * arguments as SQL identifiers, so a check of the called method name cannot cover them.
     */
    private const DEFAULT_HARD_BLOCKED_METHODS = [
        'Pimcore\\Model\\DataObject\\Concrete' => [
            'getValueFromParent',
            'getRelationData',
        ],
        'Pimcore\\Model\\DataObject\\Objectbrick\\Data\\AbstractData' => [
            'getValueFromParent',
            'getRelationData',
        ],
        // raw property access returns internal objects that the getters deliberately do not expose
        'Pimcore\\Model\\AbstractModel' => [
            'getObjectVar',
            'getObjectVars',
        ],
        'Pimcore\\Model\\DataObject\\Data\\Link' => [
            'getObjectVar',
            'getObjectVars',
        ],
        'Pimcore\\Model\\DataObject\\Data\\Video' => [
            'getObjectVar',
            'getObjectVars',
        ],
        'Pimcore\\Model\\DataObject\\Data\\QuantityValueRange' => [
            'getObjectVar',
            'getObjectVars',
        ],
        'Pimcore\\Model\\DataObject\\Data\\AbstractQuantityValue' => [
            'getObjectVar',
            'getObjectVars',
        ],
        'Pimcore\\Model\\DataObject\\Data\\UrlSlug' => [
            'getObjectVar',
            'getObjectVars',
        ],
        'Pimcore\\Model\\DataObject\\ClassDefinition\\Data\\Link' => [
            'getObjectVar',
            'getObjectVars',
        ],
        // registers the methods of an arbitrary class on all date objects
        'Carbon\\CarbonInterface' => [
            'mixin',
        ],
    ];

    /**
     * SPL container methods that take a PHP callable or a class name, lower-cased. They are denied on
     * the classes in CALLABLE_TAKING_METHOD_CLASSES regardless of the configuration.
     */
    private const CALLABLE_TAKING_METHODS = [
        'uasort',
        'uksort',
        'setiteratorclass',
        'exchangearray',
        'unserialize',
        '__unserialize',
    ];

    /**
     * Magic methods that rebuild an object from data or dispatch to another method by name,
     * lower-cased. They are denied on every object regardless of the configuration.
     */
    private const DENIED_MAGIC_METHODS = [
        '__unserialize',
        '__wakeup',
        '__set_state',
        '__call',
        '__callstatic',
    ];

    /**
     * Classes that expose CALLABLE_TAKING_METHODS, directly or through a `__call()` proxy.
     */
    private const CALLABLE_TAKING_METHOD_CLASSES = [
        ArrayObject::class,
        ArrayIterator::class,
        PlaceholderExtension::class,
    ];

    /**
     * Classes whose `__call()` serves a fixed family of read accessors or date helpers that templates
     * are supported to use. On every other object, a method that is not declared public and would
     * therefore be dispatched through `__call()` is denied. Models (`AbstractModel`) are handled by
     * assertNotDaoDelegatedMethod().
     */
    private const MAGIC_ACCESSOR_CLASSES = [
        'Carbon\\CarbonInterface',
        'Pimcore\\Navigation\\Container',
        'Pimcore\\Twig\\Extension\\Templating\\Navigation',
        PlaceholderExtension::class,
        'Pimcore\\Model\\DataObject\\Data\\StructuredTable',
        'Pimcore\\Model\\Document\\Editable\\Block\\AbstractBlockItem',
    ];

    /**
     * Read operations that listings delegate to their DAO and that are therefore not declared on the
     * model, lower-cased. Everything else a model forwards through `AbstractModel::__call()` is denied.
     */
    private const DAO_DELEGATED_READ_METHODS = [
        'load',
        'loadidlist',
        'loadidpathlist',
        'gettotalcount',
        'getcount',
        'count',
    ];

    private array $allowedTags;

    private array $allowedFilters;

    /**
     * Explicitly allowed functions - always allowed, in addition to whatever the
     * `pimcore_*` prefix rule permits.
     */
    private array $allowedFunctions;

    /**
     * Classes to deny - includes Pimcore's built-in denylist (database/infrastructure
     * layer, `Pimcore\Model\User`) via the `sandbox_security_policy.blocked_classes`
     * default in default.yaml, plus whatever a site appends to that same option. Ignored
     * whenever $allowedClasses is non-empty (allowlist mode takes over entirely).
     */
    private array $blockedClasses;

    /**
     * When non-empty, switches from denylist mode to allowlist mode: only instances of
     * these classes (and their subclasses) may have their methods/properties accessed
     * from a sandboxed template. Every other object is denied, and $blockedClasses is no
     * longer consulted.
     */
    private array $allowedClasses;

    /**
     * `pimcore_*` function names to exclude from the prefix auto-allow - includes
     * Pimcore's built-in denylist of id/path lookup functions via the
     * `sandbox_security_policy.blocked_functions` default in default.yaml, plus whatever
     * a site appends to that same option.
     */
    private array $blockedFunctions;

    /**
     * FQCN => method names map. Methods listed here can never be called on a matching
     * instance from a sandboxed template, no matter the blocklist/allowlist
     * configuration - unlike $blockedClasses/$allowedClasses, this check is not bypassed
     * by allowlist mode. Populated via the `sandbox_security_policy.hard_blocked_methods`
     * default in default.yaml (secret/content-returning getters such as
     * `User::getPassword`, `Asset::getData`, ...), extendable by a site via that same
     * option.
     */
    private array $hardBlockedMethods;

    /**
     * FQCN => PCRE pattern list map. A matching instance may never call a method whose
     * name matches any of these patterns, subject to the same "not bypassed by allowlist
     * mode" guarantee as $hardBlockedMethods. Populated via the
     * `sandbox_security_policy.hard_blocked_method_patterns` default in default.yaml -
     * used for method families (e.g. every dynamically-generated `setXxx` setter on a
     * DataObject class) that cannot be enumerated by exact name.
     */
    private array $hardBlockedMethodPatterns;

    /**
     * Lower-cased `class::method` => whether the method declares a `callable` parameter.
     *
     * @var array<string, bool>
     */
    private array $callableParameterCache = [];

    public function __construct(
        array $allowedTags = [],
        array $allowedFilters = [],
        array $allowedFunctions = [],
        array $blockedClasses = [],
        array $allowedClasses = [],
        array $blockedFunctions = [],
        array $hardBlockedMethods = [],
        ?array $hardBlockedMethodPatterns = null,
    ) {
        $this->allowedTags = $allowedTags;
        $this->allowedFilters = $allowedFilters;
        $this->allowedFunctions = $allowedFunctions;
        $this->blockedClasses = $blockedClasses;
        $this->allowedClasses = $allowedClasses;
        $this->blockedFunctions = $blockedFunctions;
        $this->hardBlockedMethods = $hardBlockedMethods;
        $this->setHardBlockedMethodPatterns($hardBlockedMethodPatterns ?? self::DEFAULT_HARD_BLOCKED_METHOD_PATTERNS);
    }

    public function setAllowedTags(array $tags): void
    {
        $this->allowedTags = $tags;
    }

    public function setAllowedFilters(array $filters): void
    {
        $this->allowedFilters = $filters;
    }

    public function setAllowedFunctions(array $functions): void
    {
        $this->allowedFunctions = $functions;
    }

    public function setBlockedClasses(array $blockedClasses): void
    {
        $this->blockedClasses = $blockedClasses;
    }

    public function setAllowedClasses(array $allowedClasses): void
    {
        $this->allowedClasses = $allowedClasses;
    }

    public function setBlockedFunctions(array $blockedFunctions): void
    {
        $this->blockedFunctions = $blockedFunctions;
    }

    public function setHardBlockedMethods(array $hardBlockedMethods): void
    {
        $this->hardBlockedMethods = $hardBlockedMethods;
    }

    /**
     * @throws InvalidArgumentException if a pattern is not a valid PCRE pattern - this is a deny
     *                                   rule, so a malformed one must never be silently ignored
     */
    public function setHardBlockedMethodPatterns(array $hardBlockedMethodPatterns): void
    {
        foreach ($hardBlockedMethodPatterns as $class => $patterns) {
            if (!is_array($patterns)) {
                throw new InvalidArgumentException(sprintf(
                    'Invalid hard-blocked method patterns for class "%s": expected a list of patterns, got %s',
                    $class,
                    get_debug_type($patterns),
                ));
            }

            foreach ($patterns as $pattern) {
                if (!is_string($pattern) || @preg_match($pattern, '') === false) {
                    throw new InvalidArgumentException(sprintf(
                        'Invalid hard-blocked method pattern for class "%s": %s',
                        $class,
                        is_string($pattern) ? $pattern : get_debug_type($pattern),
                    ));
                }
            }
        }

        $this->hardBlockedMethodPatterns = $hardBlockedMethodPatterns;
    }

    /**
     * True once at least one class has been configured in the allowlist. In that mode
     * the denylist (built-in + configured) is bypassed entirely: only allowlisted
     * classes are reachable from sandboxed templates.
     */
    private function isAllowlistMode(): bool
    {
        return [] !== $this->allowedClasses;
    }

    /**
     * @param string[] $tags
     * @param string[] $filters
     * @param string[] $functions
     */
    public function checkSecurity($tags, $filters, $functions): void
    {
        foreach ($tags as $tag) {
            if (!in_array($tag, $this->allowedTags)) {
                throw new SecurityNotAllowedTagError(sprintf('Tag "%s" is not allowed.', $tag), $tag);
            }
        }

        foreach ($filters as $filter) {
            if (!in_array($filter, $this->allowedFilters)) {
                throw new SecurityNotAllowedFilterError(sprintf('Filter "%s" is not allowed.', $filter), $filter);
            }
        }

        foreach ($functions as $function) {
            if (in_array($function, $this->allowedFunctions, true)) {
                continue;
            }

            if (!str_starts_with($function, 'pimcore_') || !$this->isPimcoreFunctionAllowed($function)) {
                throw new SecurityNotAllowedFunctionError(sprintf('Function "%s" is not allowed.', $function), $function);
            }
        }
    }

    /**
     * @param object $obj
     * @param string $method
     */
    public function checkMethodAllowed($obj, $method): void
    {
        $this->assertNotClosure($obj, $method);
        $this->assertNotDeniedMagicMethod($obj, $method);
        $this->assertNoCallableParameter($obj, $method);
        $this->assertNotCallableTakingMethod($obj, $method);
        $this->assertNotHardBlockedMethod($obj, $method);
        $this->assertNotHardBlockedMethodPattern($obj, $method);
        $this->assertNotStaticModelMethod($obj, $method);
        $this->assertNotDaoDelegatedMethod($obj, $method);
        $this->assertNotUndeclaredCallDispatch($obj, $method);

        if ($this->isAllowlistMode()) {
            if (!$this->matchesAnyClass($obj, $this->allowedClasses)) {
                $class = $obj::class;

                throw new SecurityNotAllowedMethodError(
                    sprintf('Calling method "%s" on "%s" is not allowed in templates.', $method, $class),
                    $class,
                    $method,
                );
            }

            return;
        }

        if ($this->matchesAnyClass($obj, $this->blockedClasses)) {
            $class = $obj::class;

            throw new SecurityNotAllowedMethodError(
                sprintf('Calling method "%s" on "%s" is not allowed in templates.', $method, $class),
                $class,
                $method,
            );
        }
    }

    /**
     * @param object $obj
     * @param string $property
     */
    public function checkPropertyAllowed($obj, $property): void
    {
        if ($obj instanceof Closure) {
            $class = $obj::class;

            throw new SecurityNotAllowedPropertyError(
                sprintf('Accessing property "%s" on "%s" is not allowed in templates.', $property, $class),
                $class,
                $property,
            );
        }

        if ($this->isAllowlistMode()) {
            if (!$this->matchesAnyClass($obj, $this->allowedClasses)) {
                $class = $obj::class;

                throw new SecurityNotAllowedPropertyError(
                    sprintf('Accessing property "%s" on "%s" is not allowed in templates.', $property, $class),
                    $class,
                    $property,
                );
            }

            return;
        }

        if ($this->matchesAnyClass($obj, $this->blockedClasses)) {
            $class = $obj::class;

            throw new SecurityNotAllowedPropertyError(
                sprintf('Accessing property "%s" on "%s" is not allowed in templates.', $property, $class),
                $class,
                $property,
            );
        }
    }

    /**
     * @param string $function a function name already known to start with `pimcore_`
     */
    private function isPimcoreFunctionAllowed(string $function): bool
    {
        return !in_array($function, $this->blockedFunctions, true);
    }

    /**
     * Always on: not configurable and also enforced in allowlist mode. A template owns a closure as
     * soon as it writes an arrow function; none of its methods may be called from the template.
     *
     * @param object $obj
     * @param string $method
     */
    private function assertNotClosure($obj, $method): void
    {
        if ($obj instanceof Closure) {
            $this->throwMethodNotAllowed($obj, $method);
        }
    }

    /**
     * Always on: not configurable and also enforced in allowlist mode.
     *
     * @param object $obj
     * @param string $method
     */
    private function assertNotDeniedMagicMethod($obj, $method): void
    {
        if (in_array(strtolower((string) $method), self::DENIED_MAGIC_METHODS, true)) {
            $this->throwMethodNotAllowed($obj, $method);
        }
    }

    /**
     * Always on: not configurable and also enforced in allowlist mode. The policy does not see the
     * arguments of a call, so a method that declares a `callable` parameter (also as part of a
     * nullable or union type) is denied as a whole. `Closure`-typed parameters stay allowed: the
     * body of a template's arrow function is checked by the sandbox itself.
     *
     * @param object $obj
     * @param string $method
     */
    private function assertNoCallableParameter($obj, $method): void
    {
        $method = (string) $method;

        if (!method_exists($obj, $method)) {
            return;
        }

        $key = strtolower($obj::class . '::' . $method);

        if (!isset($this->callableParameterCache[$key])) {
            $takesCallable = false;

            foreach ((new ReflectionMethod($obj, $method))->getParameters() as $parameter) {
                // no class can be named `callable`, so a word match is exact
                if (1 === preg_match('/\bcallable\b/i', (string) $parameter->getType())) {
                    $takesCallable = true;

                    break;
                }
            }

            $this->callableParameterCache[$key] = $takesCallable;
        }

        if ($this->callableParameterCache[$key]) {
            $this->throwMethodNotAllowed($obj, $method);
        }
    }

    /**
     * @param object $obj
     * @param string $method
     */
    private function throwMethodNotAllowed($obj, $method): never
    {
        $objClass = $obj::class;

        throw new SecurityNotAllowedMethodError(
            sprintf('Calling method "%s" on "%s" is not allowed in templates.', $method, $objClass),
            $objClass,
            $method,
        );
    }

    /**
     * Always on: not configurable and also enforced in allowlist mode.
     *
     * @param object $obj
     * @param string $method
     */
    private function assertNotCallableTakingMethod($obj, $method): void
    {
        if (!in_array(strtolower((string) $method), self::CALLABLE_TAKING_METHODS, true)) {
            return;
        }

        if (!$this->matchesAnyClass($obj, self::CALLABLE_TAKING_METHOD_CLASSES)) {
            return;
        }

        $objClass = $obj::class;

        throw new SecurityNotAllowedMethodError(
            sprintf('Calling method "%s" on "%s" is not allowed in templates.', $method, $objClass),
            $objClass,
            $method,
        );
    }

    /**
     * @param object $obj
     * @param string $method
     */
    private function assertNotHardBlockedMethod($obj, $method): void
    {
        foreach ([self::DEFAULT_HARD_BLOCKED_METHODS, $this->hardBlockedMethods] as $hardBlockedMethods) {
            $this->assertNotInHardBlockedMethods($obj, $method, $hardBlockedMethods);
        }
    }

    /**
     * Always on: not configurable and also enforced in allowlist mode. Static model methods (the
     * `getList()`, `getById()`, `getByPath()`, ... factories) are not meant to be called on an
     * instance from a template.
     *
     * @param object $obj
     * @param string $method
     */
    private function assertNotStaticModelMethod($obj, $method): void
    {
        if (!$obj instanceof AbstractModel || !method_exists($obj, $method)) {
            return;
        }

        if (!(new ReflectionMethod($obj, $method))->isStatic()) {
            return;
        }

        $objClass = $obj::class;

        throw new SecurityNotAllowedMethodError(
            sprintf('Calling method "%s" on "%s" is not allowed in templates.', $method, $objClass),
            $objClass,
            $method,
        );
    }

    /**
     * @param object $obj
     * @param string $method
     * @param array<string, string[]> $hardBlockedMethods
     */
    private function assertNotInHardBlockedMethods($obj, $method, array $hardBlockedMethods): void
    {
        foreach ($hardBlockedMethods as $class => $methods) {
            if (!class_exists($class, false) && !interface_exists($class, false)) {
                continue;
            }

            // PHP method names are case-insensitive: `GETPASSWORD` reaches `getPassword`
            if ($obj instanceof $class && in_array(strtolower($method), array_map('strtolower', $methods), true)) {
                $objClass = $obj::class;

                throw new SecurityNotAllowedMethodError(
                    sprintf('Calling method "%s" on "%s" is not allowed in templates.', $method, $objClass),
                    $objClass,
                    $method,
                );
            }
        }
    }

    /**
     * @param object $obj
     * @param string $method
     */
    private function assertNotHardBlockedMethodPattern($obj, $method): void
    {
        foreach ($this->hardBlockedMethodPatterns as $class => $patterns) {
            if (!class_exists($class, false) && !interface_exists($class, false)) {
                continue;
            }

            if (!$obj instanceof $class) {
                continue;
            }

            foreach ($patterns as $pattern) {
                // a PCRE runtime error (e.g. backtrack limit) yields false: fail closed
                if (preg_match($pattern, $method) !== 0) {
                    $objClass = $obj::class;

                    throw new SecurityNotAllowedMethodError(
                        sprintf('Calling method "%s" on "%s" is not allowed in templates.', $method, $objClass),
                        $objClass,
                        $method,
                    );
                }
            }
        }
    }

    /**
     * `AbstractModel::__call()` delegates every method the model does not declare to its DAO
     * (`beginTransaction()`, `commit()`, `rollBack()`, `moveThumbnailCache()`, `getVersionCountForUpdate()`
     * - which takes row locks -, ...), so those calls reach the database layer under the model's class
     * and bypass a check on the DAO class itself. Calling the magic methods themselves (`__call`, `__get`,
     * ...) is denied for the same reason.
     *
     * Only the delegated read operations that listings need are let through (see
     * DAO_DELEGATED_READ_METHODS). Models that serve their own magic accessors through an overridden
     * `__call()` (e.g. ObjectMetadata) keep their `get*`/`is*`/`has*`/`load*`/`count*` accessors.
     *
     * @param object $obj
     * @param string $method
     */
    private function assertNotDaoDelegatedMethod($obj, $method): void
    {
        if (!$obj instanceof AbstractModel) {
            return;
        }

        $isMagicMethod = str_starts_with($method, '__');

        if (!$isMagicMethod && method_exists($obj, $method)) {
            return;
        }

        if (!$isMagicMethod) {
            $delegatesToDao = (new ReflectionMethod($obj, '__call'))->getDeclaringClass()->getName() === AbstractModel::class;

            $allowed = $delegatesToDao
                ? in_array(strtolower($method), self::DAO_DELEGATED_READ_METHODS, true)
                : 1 === preg_match('/^(get|is|has|load|count)/i', $method);

            if ($allowed) {
                return;
            }
        }

        $objClass = $obj::class;

        throw new SecurityNotAllowedMethodError(
            sprintf('Calling method "%s" on "%s" is not allowed in templates.', $method, $objClass),
            $objClass,
            $method,
        );
    }

    /**
     * Always on: not configurable and also enforced in allowlist mode. Twig passes the requested name
     * to the policy and then calls it on the object, so a name that is not a declared public method
     * reaches the object's `__call()`, which may forward it anywhere. Such calls are denied, except on
     * the classes in MAGIC_ACCESSOR_CLASSES and on models (see assertNotDaoDelegatedMethod()).
     *
     * @param object $obj
     * @param string $method
     */
    private function assertNotUndeclaredCallDispatch($obj, $method): void
    {
        $method = (string) $method;

        if ($obj instanceof AbstractModel || !method_exists($obj, '__call')) {
            return;
        }

        if (method_exists($obj, $method) && (new ReflectionMethod($obj, $method))->isPublic()) {
            return;
        }

        if ($this->matchesAnyClass($obj, self::MAGIC_ACCESSOR_CLASSES)) {
            return;
        }

        $this->throwMethodNotAllowed($obj, $method);
    }

    /**
     * @param object $obj
     * @param string[] $classes
     */
    private function matchesAnyClass($obj, array $classes): bool
    {
        foreach ($classes as $candidate) {
            if (!class_exists($candidate, false) && !interface_exists($candidate, false)) {
                continue;
            }

            if ($obj instanceof $candidate) {
                return true;
            }
        }

        return false;
    }
}

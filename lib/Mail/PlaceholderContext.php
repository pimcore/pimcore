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

namespace Pimcore\Mail;

use Closure;

/**
 * Holds the placeholder renderer of the Email document that is currently rendered by a Pimcore\Mail,
 * so that placeholders typed into text editables are resolved with the mail params.
 *
 * @internal
 */
final class PlaceholderContext
{
    /**
     * @var list<Closure(string): string>
     */
    private static array $renderers = [];

    /**
     * Runs $callback with $renderer as active placeholder renderer; the renderer is always reset afterwards.
     *
     * @template T
     *
     * @param Closure(string): string $renderer
     * @param Closure(): T $callback
     *
     * @return T
     */
    public static function run(Closure $renderer, Closure $callback): mixed
    {
        self::$renderers[] = $renderer;

        try {
            return $callback();
        } finally {
            array_pop(self::$renderers);
        }
    }

    public static function isActive(): bool
    {
        return self::$renderers !== [];
    }

    /**
     * Resolves the placeholders in $content with the active renderer, returns $content unchanged if none is active
     */
    public static function render(string $content): string
    {
        $renderer = end(self::$renderers);
        if ($renderer === false) {
            return $content;
        }

        return $renderer($content);
    }
}

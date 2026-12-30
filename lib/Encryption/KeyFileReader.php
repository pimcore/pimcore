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

namespace Pimcore\Encryption;

use Defuse\Crypto\Key;
use Exception;

/**
 * Reads a key ring from a file, one Defuse key per line, the current key first. The file is refused, by
 * name and before anything is read from it, when anyone but its owner can read it or when it belongs to
 * somebody else.
 *
 * @internal
 */
final class KeyFileReader
{
    /**
     * @return list<string>
     *
     * @throws Exception
     */
    public function read(string $path): array
    {
        if (!is_file($path)) {
            throw new Exception(sprintf('Key file "%s" does not exist', $path));
        }

        if ((fileperms($path) & 0077) !== 0) {
            throw new Exception(sprintf('Key file "%s" is readable by group or others, run chmod 600 on it', $path));
        }

        if (function_exists('posix_geteuid') && fileowner($path) !== posix_geteuid()) {
            throw new Exception(sprintf('Key file "%s" is not owned by the user running this command', $path));
        }

        $keys = array_values(array_filter(
            array_map('trim', explode("\n", (string) file_get_contents($path))),
            static fn (string $line): bool => $line !== ''
        ));

        foreach ($keys as $key) {
            // the message must never repeat the line it could not load
            try {
                Key::loadFromAsciiSafeString($key);
            } catch (Exception) {
                throw new Exception(sprintf('Key file "%s" holds a line that is not a Defuse key', $path));
            }
        }

        if ($keys === []) {
            throw new Exception(sprintf('Key file "%s" holds no key', $path));
        }

        return $keys;
    }
}

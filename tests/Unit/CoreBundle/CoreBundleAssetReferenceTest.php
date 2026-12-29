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

namespace Pimcore\Tests\Unit\CoreBundle;

use Pimcore\Tests\Support\Test\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * @internal
 */
class CoreBundleAssetReferenceTest extends TestCase
{
    private const PROJECT_ROOT = __DIR__ . '/../../..';

    private const SOURCE_DIRECTORIES = ['models', 'lib', 'bundles'];

    public function testCoreDoesNotReferenceAssetsOfTheRemovedAdminBundle(): void
    {
        $offenders = [];
        foreach ($this->findReferences('#/bundles/pimcoreadmin/img/[\w./-]+#') as $file => $paths) {
            $offenders[] = $file . ': ' . implode(', ', $paths);
        }

        $this->assertSame([], $offenders, 'Core must not reference assets of the removed admin-ui-classic-bundle');
    }

    public function testReferencedCoreBundleImagesExist(): void
    {
        $missing = [];
        foreach ($this->findReferences('#/bundles/pimcorecore/img/[\w./-]+#') as $file => $paths) {
            foreach ($paths as $path) {
                $target = self::PROJECT_ROOT . '/bundles/CoreBundle/public/' . substr($path, strlen('/bundles/pimcorecore/'));
                if (!is_file($target)) {
                    $missing[] = $file . ': ' . $path;
                }
            }
        }

        $this->assertSame([], $missing);
    }

    /**
     * @return array<string, list<string>> relative file path => matched paths
     */
    private function findReferences(string $pattern): array
    {
        $root = realpath(self::PROJECT_ROOT);
        $found = [];

        foreach (self::SOURCE_DIRECTORIES as $directory) {
            $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(
                $root . '/' . $directory,
                RecursiveDirectoryIterator::SKIP_DOTS
            ));

            foreach ($iterator as $file) {
                if ($file->getExtension() !== 'php' || str_contains($file->getPathname(), '/node_modules/')) {
                    continue;
                }

                if (preg_match_all($pattern, (string) file_get_contents($file->getPathname()), $matches) > 0) {
                    $found[substr($file->getPathname(), strlen($root) + 1)] = array_values(array_unique($matches[0]));
                }
            }
        }

        return $found;
    }
}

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

namespace Pimcore\Tests\Unit\Encryption;

use Defuse\Crypto\Key;
use Exception;
use Pimcore\Bundle\CoreBundle\Command\RotateEncryptionKeyCommand;
use Pimcore\Encryption\EncryptionKeyProvider;
use Pimcore\Encryption\KeyFileReader;
use Pimcore\Encryption\KeyRotationSweeper;
use Pimcore\Tests\Support\Test\TestCase;

class KeyHandlingTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir() . '/encryption-keys-' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0700);
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->dir . '/*') ?: []);
        rmdir($this->dir);
        parent::tearDown();
    }

    private function keyFile(string $name, string $content, int $mode): string
    {
        $path = $this->dir . '/' . $name;
        file_put_contents($path, $content);
        chmod($path, $mode);

        return $path;
    }

    public function testTheCommandHasNoOptionOrArgumentThatTakesAKey(): void
    {
        $command = new RotateEncryptionKeyCommand(
            $this->createMock(KeyRotationSweeper::class),
            new EncryptionKeyProvider(null, null)
        );
        $definition = $command->getDefinition();

        $this->assertSame([], $definition->getArguments());
        foreach ($definition->getOptions() as $option) {
            $this->assertNotContains($option->getName(), ['key', 'keys', 'old-key', 'new-key', 'secret']);
        }
        // the only path-shaped option names a file, which the reader checks before reading it
        $this->assertTrue($definition->hasOption('keys-file'));
    }

    public function testAKeyFileOthersCanReadIsRefusedByItsPath(): void
    {
        $path = $this->keyFile('open.keys', Key::createNewRandomKey()->saveToAsciiSafeString(), 0644);

        $this->expectException(Exception::class);
        $this->expectExceptionMessage($path);
        (new KeyFileReader())->read($path);
    }

    public function testAnOwnerOnlyKeyFileIsRead(): void
    {
        $new = Key::createNewRandomKey()->saveToAsciiSafeString();
        $old = Key::createNewRandomKey()->saveToAsciiSafeString();
        $path = $this->keyFile('ok.keys', $new . "\n" . $old . "\n", 0600);

        $this->assertSame([$new, $old], (new KeyFileReader())->read($path));
    }

    public function testAMalformedKeyIsRefusedWithoutRepeatingIt(): void
    {
        $path = $this->keyFile('bad.keys', "not-a-defuse-key-material\n", 0600);

        try {
            (new KeyFileReader())->read($path);
            $this->fail('a malformed key must be refused');
        } catch (Exception $e) {
            $this->assertStringNotContainsString('not-a-defuse-key-material', $e->getMessage());
        }
    }

    public function testTheJournalIsNotMatchedByAnyGlobOfTheLogCleanup(): void
    {
        $source = (string) file_get_contents(__DIR__ . '/../../../lib/Maintenance/Tasks/LogCleanupTask.php');
        preg_match_all("/glob\\(PIMCORE_LOG_DIRECTORY\\.'\\/([^']+)'\\)/", $source, $globs);

        $this->assertCount(3, $globs[1]);
        $journal = basename(KeyRotationSweeper::getDefaultJournalPath());
        foreach ($globs[1] as $glob) {
            $this->assertFalse(fnmatch($glob, $journal), $journal . ' matches ' . $glob);
        }
    }
}

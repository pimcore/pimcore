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
use InvalidArgumentException;
use Pimcore\Bundle\CoreBundle\Command\RotateEncryptionKeyCommand;
use Pimcore\Encryption\EncryptionKeyProvider;
use Pimcore\Encryption\KeyFileReader;
use Pimcore\Encryption\KeyRotationSweeper;
use Pimcore\Encryption\SweepContainer;
use Pimcore\Encryption\SweepReport;
use Pimcore\Tests\Support\Test\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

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

        // The WHOLE option set, not a denylist of names somebody thought of: an added
        // `--encryption-key` or `--new-data-key` is caught by this because it is an option, not
        // because its name was guessed here.
        $names = array_keys($definition->getOptions());
        sort($names);
        $this->assertSame(
            ['allow-undeployed-key', 'batch-size', 'dry-run', 'journal', 'json', 'keys-file', 'retired-since', 'skip-payloads'],
            $names,
            'an option added to this command has to be judged against AC6 before this list grows'
        );

        // and what each option that takes a VALUE asks for, which is the half AC6 names explicitly:
        // a path, a number or a date. A description rewritten to ask for key material - "the Defuse
        // key to rotate to" - matches none of these and fails here.
        $valueShapes = [
            // the one option that names key material at all names a FILE holding the ring, which the
            // reader refuses by its path before reading it
            'keys-file' => '/^Path of a file that holds the ring\b/',
            'batch-size' => '/^Rows per batch\b/',
            'journal' => '/^Path of the journal\b/',
            'retired-since' => '/^Date \(Y-m-d\) /',
        ];
        foreach ($definition->getOptions() as $option) {
            if (!$option->acceptValue()) {
                continue;
            }

            $this->assertArrayHasKey($option->getName(), $valueShapes, $option->getName() . ' takes a value');
            $this->assertMatchesRegularExpression(
                $valueShapes[$option->getName()],
                (string) $option->getDescription(),
                $option->getName() . ' must keep saying what kind of value it takes'
            );
        }
    }

    /**
     * `--retired-since` is written into the journal's exposure window and read back from it by the next
     * run, and nothing downstream parses it - so a value that is not a date has to stop the run here,
     * before it rewrites anything it could not then record.
     */
    public function testARetiredSinceThatIsNotADateIsRefused(): void
    {
        // a unix timestamp among them: it was accepted silently and is named in no description
        foreach (['last-tuesday', '1767139200', '2026-13-45', '28.12.2026', '2026-12-28 10:00', ''] as $value) {
            try {
                KeyRotationSweeper::assertRetiredSince($value);
                $this->fail(sprintf('"%s" must be refused as a retired-since', $value));
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString('Y-m-d', $e->getMessage());
            }
        }

        // the one accepted form, and no value at all
        KeyRotationSweeper::assertRetiredSince('2026-12-28');
        KeyRotationSweeper::assertRetiredSince(null);
        $this->addToAssertionCount(2);
    }

    public function testTheCommandAbortsOnARetiredSinceThatIsNotADateWithoutSweeping(): void
    {
        $sweeper = $this->createMock(KeyRotationSweeper::class);
        $sweeper->expects($this->never())->method('sweep');

        $command = new RotateEncryptionKeyCommand(
            $sweeper,
            new EncryptionKeyProvider(Key::createNewRandomKey()->saveToAsciiSafeString())
        );
        $tester = new CommandTester($command);
        $exit = $tester->execute(['--retired-since' => 'last-tuesday']);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('Y-m-d', $tester->getDisplay());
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

    /**
     * `--keys-file` replaces the ring of this process only; the web and worker processes keep building
     * theirs from the application configuration. A file whose current key that configuration does not
     * hold would therefore have the sweep rewrite every value under a key normal requests cannot read,
     * so it is refused before the sweep runs rather than reported afterwards.
     */
    public function testAKeyFileWhoseCurrentKeyIsNotDeployedIsRefusedWithoutSweeping(): void
    {
        $deployed = Key::createNewRandomKey()->saveToAsciiSafeString();
        $undeployed = Key::createNewRandomKey()->saveToAsciiSafeString();
        $path = $this->keyFile('undeployed.keys', $undeployed . "\n" . $deployed . "\n", 0600);

        $sweeper = $this->createMock(KeyRotationSweeper::class);
        $sweeper->expects($this->never())->method('sweep');

        $tester = new CommandTester(
            new RotateEncryptionKeyCommand($sweeper, new EncryptionKeyProvider($deployed))
        );
        $exit = $tester->execute(['--keys-file' => $path]);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('--allow-undeployed-key', $tester->getDisplay());
        // the key is named by its id, never by its material
        $this->assertStringNotContainsString($undeployed, $tester->getDisplay());
    }

    public function testAKeyFileWhoseCurrentKeyIsDeployedSweeps(): void
    {
        $deployed = Key::createNewRandomKey()->saveToAsciiSafeString();
        $retired = Key::createNewRandomKey()->saveToAsciiSafeString();
        $path = $this->keyFile('deployed.keys', $deployed . "\n" . $retired . "\n", 0600);

        $sweeper = $this->createMock(KeyRotationSweeper::class);
        $sweeper->expects($this->once())->method('sweep')->willReturn(new SweepReport(false));

        $tester = new CommandTester(
            new RotateEncryptionKeyCommand($sweeper, new EncryptionKeyProvider($deployed))
        );

        $this->assertSame(0, $tester->execute(['--keys-file' => $path, '--json' => true]));
    }

    /**
     * The one way past the check: the operator asserts that the ring is deployed where this process
     * cannot read it - a secret manager the console does not mount.
     */
    public function testAnUndeployedKeyFileSweepsWhenTheOperatorAssertsItIsDeployed(): void
    {
        $deployed = Key::createNewRandomKey()->saveToAsciiSafeString();
        $path = $this->keyFile(
            'elsewhere.keys',
            Key::createNewRandomKey()->saveToAsciiSafeString() . "\n" . $deployed . "\n",
            0600
        );

        $sweeper = $this->createMock(KeyRotationSweeper::class);
        $sweeper->expects($this->once())->method('sweep')->willReturn(new SweepReport(false));

        $tester = new CommandTester(
            new RotateEncryptionKeyCommand($sweeper, new EncryptionKeyProvider($deployed))
        );

        $this->assertSame(0, $tester->execute([
            '--keys-file' => $path,
            '--allow-undeployed-key' => true,
            '--json' => true,
        ]));
    }

    /**
     * The per-container summary of a run without `--json`: how many were left with an older key is the
     * number a `--skip-payloads` run exists to produce and the number a key is retired on, so it is in
     * the human-readable report and not only in the JSON one.
     */
    public function testThePlainSummaryNamesTheLeftCountOfEveryContainer(): void
    {
        $report = new SweepReport(false);
        $report->currentKeyId = 'current';
        $report->add('left', SweepContainer::Version, 3);

        $sweeper = $this->createMock(KeyRotationSweeper::class);
        $sweeper->method('sweep')->willReturn($report);

        $tester = new CommandTester(new RotateEncryptionKeyCommand(
            $sweeper,
            new EncryptionKeyProvider(Key::createNewRandomKey()->saveToAsciiSafeString())
        ));
        $tester->execute([]);

        $this->assertMatchesRegularExpression(
            '/^version\s+rewritten 0, already current 0, left with an older key 3$/m',
            $tester->getDisplay()
        );
        $this->assertMatchesRegularExpression(
            '/^recyclebin\s+rewritten 0, already current 0, left with an older key 0$/m',
            $tester->getDisplay()
        );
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

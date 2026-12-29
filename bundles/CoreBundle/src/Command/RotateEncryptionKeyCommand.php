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

namespace Pimcore\Bundle\CoreBundle\Command;

use Exception;
use InvalidArgumentException;
use Pimcore\Console\AbstractCommand;
use Pimcore\Encryption\EncryptionKey;
use Pimcore\Encryption\EncryptionKeyProvider;
use Pimcore\Encryption\KeyFileReader;
use Pimcore\Encryption\KeyRotationSweeper;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * @internal
 */
#[AsCommand(
    name: 'pimcore:encryption:rotate',
    description: 'Re-encrypts data under the current data key of the key ring, see PIMCORE_ENCRYPTION_DATA_KEYS'
)]
class RotateEncryptionKeyCommand extends AbstractCommand
{
    public function __construct(
        private readonly KeyRotationSweeper $sweeper,
        private readonly EncryptionKeyProvider $provider,
        private readonly KeyFileReader $keyFileReader = new KeyFileReader(),
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('keys-file', null, InputOption::VALUE_REQUIRED, 'Path of a file that holds the ring instead of the environment, owner-only')
            ->addOption('allow-undeployed-key', null, InputOption::VALUE_NONE, 'Sweep under a --keys-file whose current key the application configuration does not hold')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Write nothing, report what a sweep would find')
            ->addOption('skip-payloads', null, InputOption::VALUE_NONE, 'Leave versions and recycle bin items as they are')
            ->addOption('batch-size', null, InputOption::VALUE_REQUIRED, 'Rows per batch', '500')
            ->addOption('journal', null, InputOption::VALUE_REQUIRED, 'Path of the journal this run is appended to')
            ->addOption('retired-since', null, InputOption::VALUE_REQUIRED, 'Date (Y-m-d) from which the retired key was in use')
            ->addOption('json', null, InputOption::VALUE_NONE, 'Print the report as JSON');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $retiredSince = is_string($input->getOption('retired-since')) ? $input->getOption('retired-since') : null;

        try {
            KeyRotationSweeper::assertRetiredSince($retiredSince);
        } catch (InvalidArgumentException $e) {
            $output->writeln('<error>' . $e->getMessage() . '</error>');

            return 1;
        }

        /** @var ?list<string> $deployed the ring of the application configuration, read before any override */
        $deployed = null;
        $keysFile = $input->getOption('keys-file');
        if (is_string($keysFile)) {
            // read BEFORE the file replaces the ring: this is the ring the application configuration
            // gives every other process of this installation
            $deployed = $this->deployedKeyIds();
            $this->provider->registerNamespace(EncryptionKeyProvider::CORE_NAMESPACE, $this->keyFileReader->read($keysFile));
        }

        // every key is validated before the sweep writes anything
        try {
            $this->provider->getRing();
        } catch (Exception) {
            $output->writeln('<error>A key of the ring is not a valid Defuse key</error>');

            return 1;
        }

        // The file replaces the ring of THIS process only. The web and worker processes keep building
        // their provider from the application configuration, so a file whose current key that
        // configuration does not hold makes the sweep rewrite data under a key normal requests cannot
        // read. Refused rather than warned about, because the damage is done by the time anything is
        // read back; the operator who has deployed the ring somewhere this process cannot see it says
        // so explicitly.
        if (is_string($keysFile) && !(bool) $input->getOption('allow-undeployed-key')) {
            $currentId = $this->provider->getCurrentKey()->getId();

            if ($deployed === null || !in_array($currentId, $deployed, true)) {
                $output->writeln(sprintf(
                    '<error>The current key of %s (%s) is not in the ring the application configuration holds%s.'
                    . ' Deploy it as PIMCORE_ENCRYPTION_DATA_KEYS first, or pass --allow-undeployed-key'
                    . ' if it is already deployed where this process cannot see it.</error>',
                    $keysFile,
                    $currentId,
                    $deployed === null ? ', which this process cannot read' : ''
                ));

                return 1;
            }
        }

        $report = $this->sweeper->sweep(
            (bool) $input->getOption('dry-run'),
            (bool) $input->getOption('skip-payloads'),
            max(1, (int) $input->getOption('batch-size')),
            is_string($input->getOption('journal')) ? $input->getOption('journal') : null,
            $retiredSince,
        );

        $summary = $report->toArray();
        if ($input->getOption('json')) {
            $output->writeln(json_encode($summary, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
        } else {
            $output->writeln(sprintf('Current key %s, retired: %s', $summary['current_key_id'], implode(', ', $summary['retired_key_ids']) ?: 'none'));
            // `left_with_older_key` is reported per container beside the other two, and not only under
            // --json: it is the number a run with --skip-payloads exists to produce, and the number the
            // decision to retire a key is taken on
            foreach ($summary['rewritten'] as $container => $count) {
                $output->writeln(sprintf(
                    '%-20s rewritten %d, already current %d, left with an older key %d',
                    $container,
                    $count,
                    $summary['already_current'][$container],
                    $summary['left_with_older_key'][$container]
                ));
            }
            // What was not scanned at all is every bit a skip and is counted as one, so it is named here
            // instead of in the skip list rather than twice over: it is the one kind of skip that
            // invalidates the counts below, and it reads as an error.
            $unscanned = [];
            foreach ($summary['unscanned'] as $gap) {
                $unscanned[] = $gap['name'];
                $output->writeln(sprintf('<error>not scanned %s %s: %s</error>', $gap['container'], $gap['name'], $gap['reason']));
            }
            foreach ($summary['skipped'] as $skipped) {
                if (in_array($skipped['name'], $unscanned, true)) {
                    continue;
                }

                $output->writeln(sprintf('<comment>skipped %s %s: %s</comment>', $skipped['container'], $skipped['name'], $skipped['reason']));
            }
            // Advisory, and not an error: the class behind these tables is gone, so nothing will read
            // their rows again - but the retired key still can, so they are named rather than passed
            // over in silence and the exit code is left alone.
            if ($summary['tables_without_class'] !== []) {
                $count = count($summary['tables_without_class']);
                $output->writeln(sprintf(
                    '<comment>%d %s matched no class and %s not scanned: %s</comment>',
                    $count,
                    $count === 1 ? 'table' : 'tables',
                    $count === 1 ? 'was' : 'were',
                    implode(', ', $summary['tables_without_class'])
                ));
            }
            foreach ($summary['failed'] as $failed) {
                $output->writeln(sprintf('<error>left unchanged %s %s: %s</error>', $failed['container'], $failed['id'], $failed['reason']));
            }
            if ($summary['journal_error'] !== null) {
                $output->writeln(sprintf('<error>%s</error>', $summary['journal_error']));
            }
            if (!$summary['discovery_complete']) {
                // the counts are printed under it rather than withheld: what WAS swept is still what
                // the operator has to read, and the containers nobody looked at report no number at all
                $output->writeln(
                    '<error>Discovery was incomplete. The containers named above as not scanned report no'
                    . ' count below, and a retired key must not be removed on the counts that are there.</error>'
                );
            }
            foreach ($summary['requires_key'] as $keyId => $counts) {
                $output->writeln(sprintf('values still requiring key %s: %s', $keyId, json_encode($counts, JSON_THROW_ON_ERROR)));
            }
        }

        return $report->hasFailures() ? 1 : 0;
    }

    /**
     * The key ids the application configuration holds - what every other process of this installation
     * reads and writes with.
     *
     * @return ?list<string> null when this process cannot read that ring at all, an instance whose
     *                       secret is unset or malformed: nothing can then be said about what is
     *                       deployed, which is not the same answer as a ring that does not hold the key
     */
    private function deployedKeyIds(): ?array
    {
        try {
            return array_map(
                static fn (EncryptionKey $key): string => $key->getId(),
                $this->provider->getRing()
            );
        } catch (Exception) {
            return null;
        }
    }
}

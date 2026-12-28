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

        $keysFile = $input->getOption('keys-file');
        if (is_string($keysFile)) {
            $this->provider->registerNamespace(EncryptionKeyProvider::CORE_NAMESPACE, $this->keyFileReader->read($keysFile));
        }

        // every key is validated before the sweep writes anything
        try {
            $this->provider->getRing();
        } catch (Exception) {
            $output->writeln('<error>A key of the ring is not a valid Defuse key</error>');

            return 1;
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
            foreach ($summary['rewritten'] as $container => $count) {
                $output->writeln(sprintf('%-20s rewritten %d, already current %d', $container, $count, $summary['already_current'][$container]));
            }
            foreach ($summary['skipped'] as $skipped) {
                $output->writeln(sprintf('<comment>skipped %s %s: %s</comment>', $skipped['container'], $skipped['name'], $skipped['reason']));
            }
            foreach ($summary['failed'] as $failed) {
                $output->writeln(sprintf('<error>left unchanged %s %s: %s</error>', $failed['container'], $failed['id'], $failed['reason']));
            }
            if ($summary['journal_error'] !== null) {
                $output->writeln(sprintf('<error>%s</error>', $summary['journal_error']));
            }
            foreach ($summary['requires_key'] as $keyId => $counts) {
                $output->writeln(sprintf('values still requiring key %s: %s', $keyId, json_encode($counts, JSON_THROW_ON_ERROR)));
            }
        }

        return $report->hasFailures() ? 1 : 0;
    }
}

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

namespace Pimcore\Model\Asset\Video\Thumbnail;

use Exception;
use Pimcore;
use Pimcore\File;
use Pimcore\Logger;
use Pimcore\Messenger\VideoConvertMessage;
use Pimcore\Model;
use Pimcore\Model\Tool\TmpStore;
use Pimcore\Tool\Storage;
use Pimcore\Video\AdapterInterface;
use Symfony\Component\Lock\LockFactory;

/**
 * @internal
 */
class Processor
{
    protected static array $argumentMapping = [
        'resize'            => ['width', 'height'],
        'scaleByWidth'      => ['width'],
        'scaleByHeight'     => ['height'],
        'cut'               => ['start', 'duration'],
        'setFramerate'      => ['fps'],
        'colorChannelMixer' => ['effect'],
        'mute'              => [],
    ];

    /**
     * @var \Pimcore\Video\AdapterInterface[]
     */
    protected array $queue = [];

    protected string $processId;

    protected int $assetId;

    protected Config $config;

    protected int $status;

    /**
     *
     *
     * @throws Exception
     */
    public static function process(Model\Asset\Video $asset, Config $config, array $onlyFormats = []): ?Processor
    {
        if (!\Pimcore\Video::isAvailable()) {
            throw new Exception('No ffmpeg executable found, please configure the correct path in the system settings');
        }

        $storage = Storage::get('thumbnail');

        $instance = new self();
        $formats = empty($onlyFormats) ? ['mp4'] : $onlyFormats;
        $instance->setProcessId(uniqid());
        $instance->setAssetId($asset->getId());
        $instance->setConfig($config);

        //create dash file(.mpd), if medias exists
        $medias = $config->getMedias();
        if (count($medias) > 0) {
            $formats[] = 'mpd';
        }

        // check for running or already created thumbnails
        $customSetting = $asset->getCustomSetting('thumbnails');
        $existingFormats = [];
        if (is_array($customSetting) && array_key_exists($config->getName(), $customSetting)) {
            if ($customSetting[$config->getName()]['status'] == 'inprogress') {
                if (TmpStore::get($instance->getJobStoreId($customSetting[$config->getName()]['processId']))) {
                    return null;
                }
            } elseif ($customSetting[$config->getName()]['status'] == 'finished') {
                // check if the files are there
                $formatsToConvert = [];
                foreach ($formats as $f) {
                    $format = $customSetting[$config->getName()]['formats'][$f] ?? null;
                    if (!$storage->fileExists($asset->getRealPath() . $format)) {
                        $formatsToConvert[] = $f;
                    } else {
                        $existingFormats[$f] = $customSetting[$config->getName()]['formats'][$f];
                    }
                }

                if (!empty($formatsToConvert)) {
                    $formats = $formatsToConvert;
                } else {
                    return null;
                }
            } elseif ($customSetting[$config->getName()]['status'] == 'error') {
                throw new Exception('Unable to convert video, see logs for details.');
            }
        }

        foreach ($formats as $format) {
            $thumbDir = $asset->getRealPath().'/'.$asset->getId().'/video-thumb__'.$asset->getId().'__'.$config->getName();
            $filename = preg_replace("/\." . preg_quote(pathinfo($asset->getFilename(), PATHINFO_EXTENSION), '/') . '/', '', $asset->getFilename()) . '.' . $format;
            $storagePath = $thumbDir . '/' . $filename;
            // The file is written by the VideoConvertMessage handler in a messenger worker, not by the current
            // process. Without $keep, the current process (e.g. the web request rendering the video) deletes
            // the file on shutdown, which can happen while ffmpeg is still writing it. execute() removes it.
            $tmpPath = File::getLocalTempFilePath($format, true);

            if ($converter = \Pimcore\Video::newInstance()) {
                $converter->setFormat($format);
                $converter->setDestinationFile($tmpPath);
                $converter->setStorageFile($storagePath);

                //add media queries for mpd file generation
                if ($format == 'mpd') {
                    $medias = $config->getMedias();
                    foreach ($medias as $media => $transformations) {
                        //used just to generate arguments for medias
                        if ($subConverter = \Pimcore\Video::newInstance()) {
                            self::applyTransformations($subConverter, $transformations);
                            $medias[$media]['converter'] = $subConverter;
                        }
                    }
                    $converter->setMedias($medias);
                }

                $instance->queue[] = $converter;
            }
        }

        $customSetting = $asset->getCustomSetting('thumbnails');
        $customSetting = is_array($customSetting) ? $customSetting : [];
        $customSetting[$config->getName()] = [
            'status' => 'inprogress',
            'formats' => $existingFormats,
            'processId' => $instance->getProcessId(),
        ];
        $asset->setCustomSetting('thumbnails', $customSetting);

        Model\Version::disable();
        $asset->save();
        Model\Version::enable();

        $instance->save();

        Pimcore::getContainer()->get('messenger.bus.pimcore-core')->dispatch(
            new VideoConvertMessage($instance->getProcessId(), $asset->getId())
        );

        return $instance;
    }

    private static function applyConfig(AdapterInterface $converter, Config $config): void
    {
        $converter->setAudioBitrate($config->getAudioBitrate());
        $converter->setVideoBitrate($config->getVideoBitrate());
        self::applyTransformations($converter, $config->getItems());
    }

    private static function applyTransformations(AdapterInterface $converter, array $transformations): void
    {
        foreach ($transformations as $transformation) {
            if (!empty($transformation)) {
                $arguments = [];
                $mapping = self::$argumentMapping[$transformation['method']];

                if (is_array($transformation['arguments'])) {
                    foreach ($transformation['arguments'] as $key => $value) {
                        $position = array_search($key, $mapping);
                        if ($position !== false) {
                            $arguments[$position] = $value;
                        }
                    }
                }

                ksort($arguments);
                if (count($mapping) == count($arguments)) {
                    call_user_func_array([$converter, $transformation['method']], $arguments);
                } else {
                    $message = 'Video Transform failed: cannot call method `' . $transformation['method'] . '´ with arguments `' . implode(',', $arguments) . '´ because there are too few arguments';
                    Logger::error($message);
                }
            }
        }
    }

    public static function execute(string $processId, ?int $assetId = null): void
    {
        // Only a delivery of the same job has to wait: the destination path, the job in the TmpStore and the status
        // belong to one job, and Messenger can deliver a message twice (e.g. after a lost acknowledgement or when the
        // conversion takes longer than the redeliver timeout of the transport). Other jobs are not affected, how many
        // videos are converted at the same time is decided by the number of workers of `pimcore_video_convert`.
        $lock = Pimcore::getContainer()->get(LockFactory::class)->createLock('video-conversion-job-' . $processId, 7200);
        $lock->acquire(true);

        try {
            self::executeJob($processId, $assetId);
        } finally {
            $lock->release();
        }
    }

    private static function executeJob(string $processId, ?int $assetId): void
    {
        $instance = new self();
        $instance->setProcessId($processId);

        $instanceItem = TmpStore::get($instance->getJobStoreId($processId));

        if (!$instanceItem) {
            // finished by another delivery of the same message, or expired
            Logger::error('Video conversion job with processId "' . $processId . '" not found in TmpStore.');

            if ($assetId) {
                self::updateThumbnailSettings($assetId, static function (array $settings) use ($processId): array {
                    foreach ($settings as $name => $setting) {
                        if (($setting['status'] ?? null) === 'inprogress' && ($setting['processId'] ?? null) === $processId) {
                            $settings[$name]['status'] = 'error';
                        }
                    }

                    return $settings;
                });
            }

            return;
        }

        /**
         * @var self $instance
         */
        $instance = $instanceItem->getData();

        $formats = [];
        $conversionStatus = 'finished';

        $asset = Model\Asset::getById($instance->getAssetId());
        $workerSourceFile = $asset->getLocalFile();

        // start converting
        foreach ($instance->queue as $converter) {
            try {
                $converter->load($workerSourceFile, ['asset' => $asset]);
                // load() resets arguments and filters of the adapter, so the thumbnail config can only be applied after it
                self::applyConfig($converter, $instance->getConfig());

                Logger::info('start video ' . $converter->getFormat() . ' to ' . $converter->getDestinationFile());
                $success = $converter->save();
                Logger::info('finished video ' . $converter->getFormat() . ' to ' . $converter->getDestinationFile());

                if ($success) {
                    $source = fopen($converter->getDestinationFile(), 'rb');
                    if (false === $source) {
                        $conversionStatus = 'error';
                        Logger::info('could not open stream resource at path "' . $converter->getDestinationFile() . '" for Video conversion.');

                        continue;
                    }
                    Storage::get('thumbnail')->writeStream($converter->getStorageFile(), $source);

                    // some storage adapters close the passed stream themselves inside writeStream()
                    if (is_resource($source)) {
                        fclose($source);
                    }

                    unlink($converter->getDestinationFile());

                    if ($converter->getFormat() === 'mpd') {
                        $streamFilesPath = str_replace('.mpd', '-stream*.mp4', $converter->getDestinationFile());
                        $streams = glob($streamFilesPath);
                        $parentPath = dirname($converter->getStorageFile());

                        foreach ($streams as $steam) {
                            $storagePath = $parentPath.'/'.basename($steam);
                            $source = fopen($steam, 'rb');
                            Storage::get('thumbnail')->writeStream($storagePath, $source);

                            if (is_resource($source)) {
                                fclose($source);
                            }
                        }
                    }

                    $formats[$converter->getFormat()] = preg_replace(
                        '/'.preg_quote($asset->getRealPath(), '/').'/',
                        '',
                        $converter->getStorageFile(),
                        1
                    );
                } else {
                    $conversionStatus = 'error';
                }

                $converter->destroy();
            } catch (Exception $e) {
                Logger::error((string) $e);
            } finally {
                // the destination file is created with $keep = true, so it has to be cleaned up here in any case
                if (is_file($converter->getDestinationFile())) {
                    @unlink($converter->getDestinationFile());
                }
            }
        }

        if ($asset) {
            self::storeResult($asset->getId(), $instance->getConfig()->getName(), $conversionStatus, $formats);
        }

        TmpStore::delete($instance->getJobStoreId());
    }

    /**
     * @param array<string, mixed> $formats
     */
    private static function storeResult(int $assetId, string $configName, string $status, array $formats): void
    {
        self::updateThumbnailSettings($assetId, static function (array $settings) use ($configName, $status, $formats): array {
            if (isset($settings[$configName]['formats']) && is_array($settings[$configName]['formats'])) {
                $formats = array_merge($settings[$configName]['formats'], $formats);
            }

            $settings[$configName] = [
                'status' => $status,
                'formats' => $formats,
            ];

            return $settings;
        });
    }

    /**
     * Changes the `thumbnails` custom setting of an asset.
     *
     * Workers convert different thumbnail configurations of the same video at the same time, and every one of
     * them has loaded the asset before its conversion started. Saving that stale instance would overwrite the
     * result another worker has stored meanwhile, so the asset is read again and the update is serialized per
     * asset. The lock only covers this short update, never a conversion.
     *
     * @param callable(array<string, mixed>): array<string, mixed> $update
     */
    private static function updateThumbnailSettings(int $assetId, callable $update): void
    {
        $lock = Pimcore::getContainer()->get(LockFactory::class)->createLock('video-thumbnail-result-' . $assetId, 60);
        $lock->acquire(true);

        try {
            $asset = Model\Asset::getById($assetId, ['force' => true]);
            if (!$asset) {
                return;
            }

            $settings = $asset->getCustomSetting('thumbnails');
            $asset->setCustomSetting('thumbnails', $update(is_array($settings) ? $settings : []));

            Model\Version::disable();

            try {
                $asset->save();
            } finally {
                Model\Version::enable();
            }
        } finally {
            $lock->release();
        }
    }

    public function save(): bool
    {
        TmpStore::add($this->getJobStoreId(), $this, 'video-job');

        return true;
    }

    protected function getJobStoreId(?string $processId = null): string
    {
        if (!$processId) {
            $processId = $this->getProcessId();
        }

        return 'video-job-' . $processId;
    }

    public function setProcessId(string $processId): static
    {
        $this->processId = $processId;

        return $this;
    }

    public function getProcessId(): string
    {
        return $this->processId;
    }

    public function setAssetId(int $assetId): static
    {
        $this->assetId = $assetId;

        return $this;
    }

    public function getAssetId(): int
    {
        return $this->assetId;
    }

    public function setConfig(Config $config): static
    {
        $this->config = $config;

        return $this;
    }

    public function getConfig(): Config
    {
        return $this->config;
    }

    public function setQueue(array $queue): static
    {
        $this->queue = $queue;

        return $this;
    }

    public function getQueue(): array
    {
        return $this->queue;
    }
}

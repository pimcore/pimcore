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

namespace Pimcore\Model;

use Doctrine\DBAL\Exception\TableNotFoundException;
use Exception;
use InvalidArgumentException;
use Pimcore;
use Pimcore\Cache;
use Pimcore\Cache\RuntimeCache;
use Pimcore\Event\Model\TranslationEvent;
use Pimcore\Event\Traits\RecursionBlockingEventDispatchHelperTrait;
use Pimcore\Event\TranslationEvents;
use Pimcore\Localization\LocaleServiceInterface;
use Pimcore\Model\Element\Service;
use Pimcore\SystemSettingsConfig;
use Pimcore\Tool;
use Pimcore\Translation\TranslationEntriesDumper;
use stdClass;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerInterface;
use Symfony\Component\Translation\Exception\NotFoundResourceException;

/**
 * @method \Pimcore\Model\Translation\Dao getDao()
 */
final class Translation extends AbstractModel
{
    use RecursionBlockingEventDispatchHelperTrait;

    const DOMAIN_DEFAULT = 'messages';

    /**
     * @deprecated since 2026.2
     */
    const DOMAIN_ADMIN = 'admin';

    protected ?string $key = null;

    /**
     * @var string[]
     */
    protected array $translations = [];

    protected ?int $creationDate = null;

    protected ?int $modificationDate = null;

    protected string $domain = self::DOMAIN_DEFAULT;

    protected ?string $type = 'simple';

    /**
     * ID of the owner user
     */
    protected ?int $userOwner = null;

    /**
     * ID of the user who make the latest changes
     */
    protected ?int $userModification = null;

    protected ?HtmlSanitizerInterface $pimcoreTranslationSanitizer = null;

    public function getTranslationSanitizer(): HtmlSanitizerInterface
    {
        return $this->pimcoreTranslationSanitizer ??= Pimcore::getContainer()->get(Tool\Text::PIMCORE_TRANSLATION_SANITIZER_ID);
    }

    public function getType(): string
    {
        return $this->type ?: 'simple';
    }

    public function setType(?string $type): void
    {
        $this->type = $type;
    }

    public static function IsAValidLanguage(string $domain, string $locale): bool
    {
        return in_array($locale, static::getValidLanguages($domain));
    }

    public function getKey(): ?string
    {
        return $this->key;
    }

    /**
     * @return $this
     */
    public function setKey(string $key): static
    {
        $this->key = $key;

        return $this;
    }

    /**
     * @return string[]
     */
    public function getTranslations(): array
    {
        return $this->translations;
    }

    /**
     * @param string[] $translations
     *
     * @return $this
     */
    public function setTranslations(array $translations): static
    {
        $this->translations = $translations;

        return $this;
    }

    /**
     * @return $this
     */
    public function setDate(int $date): static
    {
        $this->setModificationDate($date);

        return $this;
    }

    public function getCreationDate(): ?int
    {
        return $this->creationDate;
    }

    /**
     * @return $this
     */
    public function setCreationDate(int $date): static
    {
        $this->creationDate = $date;

        return $this;
    }

    public function getModificationDate(): ?int
    {
        return $this->modificationDate;
    }

    /**
     * @return $this
     */
    public function setModificationDate(int $date): static
    {
        $this->modificationDate = $date;

        return $this;
    }

    public function getDomain(): string
    {
        return $this->domain;
    }

    /**
     * @throws InvalidArgumentException if the domain is not a registered translation domain
     */
    public function setDomain(string $domain): void
    {
        $domain = !empty($domain) ? $domain : self::DOMAIN_DEFAULT;
        self::assertValidDomain($domain);
        $this->domain = $domain;
    }

    /**
     * The domain becomes part of a database table name, so only registered domains
     * consisting of letters, digits and underscores are accepted.
     *
     * @throws InvalidArgumentException
     */
    private static function assertValidDomain(string $domain): void
    {
        if (preg_match('/^[a-zA-Z0-9_]+$/D', $domain) !== 1) {
            throw new InvalidArgumentException(
                'Invalid translation domain: only letters, digits and underscores are allowed.'
            );
        }

        $registeredDomains = array_unique(array_merge(
            [self::DOMAIN_DEFAULT, self::DOMAIN_ADMIN],
            self::getRegisteredDomains()
        ));

        if (!in_array($domain, $registeredDomains, true)) {
            throw new InvalidArgumentException(sprintf('Translation domain "%s" is not registered.', $domain));
        }
    }

    public function getUserOwner(): ?int
    {
        return $this->userOwner;
    }

    public function setUserOwner(?int $userOwner): void
    {
        $this->userOwner = $userOwner;
    }

    public function getUserModification(): ?int
    {
        return $this->userModification;
    }

    public function setUserModification(?int $userModification): void
    {
        $this->userModification = $userModification;
    }

    /**
     * @internal
     *
     * @return string[]
     */
    public static function getValidLanguages(string $domain = self::DOMAIN_DEFAULT): array
    {
        return Tool::getValidLanguages();
    }

    public function addTranslation(string $language, string $text): void
    {
        $this->translations[$language] = $text;
    }

    public function getTranslation(string $language): ?string
    {
        return $this->translations[$language] ?? null;
    }

    public function hasTranslation(string $language): bool
    {
        return isset($this->translations[$language]);
    }

    /**
     * @internal
     */
    public static function clearDependentCache(): void
    {
        Cache::clearTags(['translator', 'translate']);
    }

    /**
     *
     *
     * @throws Exception
     * @throws InvalidArgumentException if the domain is not a registered translation domain
     */
    public static function getByKey(string $id, string $domain = self::DOMAIN_DEFAULT, bool $create = false, bool $returnIdIfEmpty = false, ?array $languages = null): ?static
    {
        // an empty domain falls back to the default domain in setDomain()
        if (!empty($domain)) {
            self::assertValidDomain($domain);
        }

        $cacheKey = 'translation_' . $id . '_' . $domain;
        if ($domain !== self::DOMAIN_ADMIN && is_array($languages)) {
            $cacheKey .= '_' . implode('-', $languages);
        }

        if (RuntimeCache::isRegistered($cacheKey)) {
            return RuntimeCache::get($cacheKey);
        }

        $translation = new static();
        $translation->setDomain($domain);
        $idOriginal = $id;
        $languages = $languages ? array_intersect(static::getValidLanguages($domain), $languages) : static::getValidLanguages($domain);

        try {
            $daoLanguages = $domain === self::DOMAIN_ADMIN ? null : $languages;
            $translation->getDao()->getByKey($id, $daoLanguages);
        } catch (Exception $e) {
            if (!$create && !$returnIdIfEmpty) {
                return null;
            }

            $translation->setKey($id);
            $translation->setCreationDate(time());
            $translation->setModificationDate(time());

            if ($create && ($e instanceof NotFoundResourceException || $e instanceof TableNotFoundException)) {
                $translations = [];
                foreach ($languages as $lang) {
                    $translations[$lang] = '';
                }
                $translation->setTranslations($translations);
                TranslationEntriesDumper::addToSaveQueue($translation);
            }
        }

        if ($returnIdIfEmpty) {
            $translations = $translation->getTranslations();
            foreach ($languages as $language) {
                if (!array_key_exists($language, $translations) || empty($translations[$language])) {
                    $translations[$language] = $idOriginal;
                }
            }
            $translation->setTranslations($translations);
        }

        // add to key cache
        RuntimeCache::set($cacheKey, $translation);

        return $translation;
    }

    /**
     * @return string[]
     */
    public static function getRegisteredDomains(): array
    {
        $translationsConfig = \Pimcore\Config::getSystemConfiguration('translations');

        return $translationsConfig['domains'];
    }

    /**
     * @param bool $create - creates an empty translation entry if the key doesn't exists
     * @param bool $returnIdIfEmpty - returns $id if no translation is available
     *
     * @throws Exception
     * @throws InvalidArgumentException if the domain is not a registered translation domain
     */
    public static function getByKeyLocalized(string $id, string $domain = self::DOMAIN_DEFAULT, bool $create = false, bool $returnIdIfEmpty = false, ?string $language = null): ?string
    {
        if ($domain == self::DOMAIN_ADMIN) {
            if ($user = Tool\Admin::getCurrentUser()) {
                $language = $user->getLanguage();
            } elseif ($user = Tool\Authentication::authenticateSession()) {
                $language = $user->getLanguage();
            }

            if (!$language) {
                $language = Pimcore::getContainer()->get(LocaleServiceInterface::class)->findLocale();
            }

            if (!in_array($language, Tool\Admin::getLanguages())) {
                $config = SystemSettingsConfig::get()['general'];
                $language = $config['language'] ?? null;
            }
        }

        if (!$language) {
            $language = Pimcore::getContainer()->get(LocaleServiceInterface::class)->findLocale();
            if (!$language) {
                return null;
            }
        }

        $translationItem = self::getByKey($id, $domain, $create, $returnIdIfEmpty);
        if ($translationItem instanceof self) {
            return $translationItem->getTranslation($language);
        }

        return null;
    }

    public static function isAValidDomain(string $domain): bool
    {
        $translation = new static();

        return $translation->getDao()->isAValidDomain($domain);
    }

    public function save(array $parameters = []): void
    {
        $preTranslationEvent = new TranslationEvent($this, $parameters);
        $this->dispatchEvent($preTranslationEvent, TranslationEvents::PRE_SAVE);
        $parameters = $preTranslationEvent->getArguments();

        $this->getDao()->save();

        $this->dispatchEvent(new TranslationEvent($this, $parameters), TranslationEvents::POST_SAVE);

        self::clearDependentCache();
    }

    public function delete(): void
    {
        $this->dispatchEvent(new TranslationEvent($this), TranslationEvents::PRE_DELETE);

        $this->getDao()->delete();
        self::clearDependentCache();

        $this->dispatchEvent(new TranslationEvent($this), TranslationEvents::POST_DELETE);
    }

    /**
     * Imports translations from a csv file
     * The CSV file has to have the same format as an Pimcore translation-export-file
     *
     * @param string $file - path to the csv file
     * @param string[]|null $languages
     *
     * @throws Exception
     *
     * @internal
     */
    public static function importTranslationsFromFile(string $file, string $domain = self::DOMAIN_DEFAULT, bool $replaceExistingTranslations = true, ?array $languages = null, ?stdClass $dialect = null): array
    {
        $delta = [];

        if (is_readable($file)) {
            if (!$languages) {
                $languages = static::getValidLanguages($domain);
            }

            //read import data
            $tmpData = file_get_contents($file);

            //replace magic excel bytes
            $tmpData = str_replace("\xEF\xBB\xBF", '', $tmpData);

            //convert to utf-8 if needed
            $tmpData = Tool\Text::convertToUTF8($tmpData);

            //store data for further usage
            $filesystem = new Filesystem();
            $importFile = PIMCORE_SYSTEM_TEMP_DIRECTORY . '/import_translations';
            $filesystem->dumpFile($importFile, $tmpData);

            $importFileOriginal = PIMCORE_SYSTEM_TEMP_DIRECTORY . '/import_translations_original';
            $filesystem->dumpFile($importFileOriginal, $tmpData);

            // determine csv type if not set
            if (empty($dialect)) {
                $dialect = Tool\Admin::determineCsvDialect(PIMCORE_SYSTEM_TEMP_DIRECTORY . '/import_translations_original');
            }

            //read data
            $data = [];
            if (($handle = fopen(PIMCORE_SYSTEM_TEMP_DIRECTORY . '/import_translations', 'r')) !== false) {
                while (($rowData = fgetcsv($handle, 0, $dialect->delimiter, $dialect->quotechar, $dialect->escapechar)) !== false) {
                    $data[] = $rowData;
                }
                fclose($handle);
            }

            //process translations
            if (count($data) > 1) {
                $keys = $data[0];
                // remove wrong quotes in some export/import constellations
                $keys = array_map(function ($value) {
                    return trim($value, '﻿""');
                }, $keys);
                $data = array_slice($data, 1);
                foreach ($data as $row) {
                    $keyValueArray = [];
                    $row = Service::unEscapeCsvRecord($row);
                    for ($counter = 0; $counter < count($row); $counter++) {
                        $rd = str_replace('&quot;', '"', $row[$counter]);
                        $keyValueArray[$keys[$counter]] = $rd;
                    }

                    $textKey = $keyValueArray['key'] ?? null;
                    if ($textKey) {
                        $t = static::getByKey($textKey, $domain, true);
                        $dirty = false;
                        foreach ($keyValueArray as $key => $value) {
                            if (in_array($key, $languages)) {
                                $currentTranslation = $t->getTranslation($key);
                                if ($replaceExistingTranslations) {
                                    $t->addTranslation($key, $value);
                                    if ($currentTranslation != $value) {
                                        $dirty = true;
                                    }
                                } else {
                                    if (!$currentTranslation) {
                                        $t->addTranslation($key, $value);
                                        if ($currentTranslation != $value) {
                                            $dirty = true;
                                        }
                                    } elseif ($currentTranslation != $value && $value) {
                                        $delta[] =
                                            [
                                                'lg' => $key,
                                                'key' => $textKey,
                                                'text' => $t->getTranslation($key),
                                                'csv' => $value,
                                            ];
                                    }
                                }
                            }
                        }

                        if ($dirty) {
                            if (array_key_exists('creationDate', $keyValueArray) && $keyValueArray['creationDate']) {
                                $t->setCreationDate((int) $keyValueArray['creationDate']);
                            }
                            $t->setModificationDate(time()); //ignore modificationDate from file
                            $t->save();
                        }
                    }

                    // call the garbage collector if memory consumption is > 100MB
                    if (memory_get_usage() > 100_000_000) {
                        Pimcore::collectGarbage();
                    }
                }
                static::clearDependentCache();
            } else {
                throw new Exception('less than 2 rows of data - nothing to import');
            }
        } else {
            throw new Exception("$file is not readable");
        }

        return $delta;
    }
}

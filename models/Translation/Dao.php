<?php

/**
 * This source file is available under the terms of the
 * Pimcore Open Core License (POCL)
 * Full copyright and license information is available in
 * LICENSE.md which is distributed with this source code.
 *
 *  @copyright  Copyright (c) Pimcore GmbH (https://www.pimcore.com)
 *  @license    Pimcore Open Core License (POCL)
 */

namespace Pimcore\Model\Translation;

use Doctrine\DBAL\ArrayParameterType;
use Exception;
use Pimcore\Cache\RuntimeCache;
use Pimcore\Db\Helper;
use Pimcore\Logger;
use Pimcore\Model;
use Pimcore\Model\User;
use Symfony\Component\Translation\Exception\NotFoundResourceException;

/**
 * @internal
 *
 * @property \Pimcore\Model\Translation $model
 */
class Dao extends Model\Dao\AbstractDao
{
    /**
     * @var string
     */
    const TABLE_PREFIX = 'translations_';

    /**
     * A single, fixed RuntimeCache key holding a [domain => bool] map. Using one key for
     * all domains - rather than concatenating the domain into the key - avoids colliding
     * with Translation::getByKey()'s 'translation_<id>_<domain>' cache keys, which share
     * the same global RuntimeCache namespace and can contain arbitrary translation keys.
     */
    private const VALID_DOMAINS_CACHE_KEY = self::class . '::validDomains';

    public function getDatabaseTableName(): string
    {
        return self::TABLE_PREFIX . $this->model->getDomain();
    }

    /**
     *
     * @throws NotFoundResourceException
     * @throws \Doctrine\DBAL\Exception
     */
    public function getByKey(string $key, ?array $languages = null): void
    {
        if (is_array($languages)) {
            $sql = 'SELECT * FROM ' . $this->db->quoteIdentifier($this->getDatabaseTableName()) . ' WHERE `key` = :key
            AND `language` IN (:languages) ORDER BY `creationDate` ';
        } else {
            $sql ='SELECT * FROM ' . $this->db->quoteIdentifier($this->getDatabaseTableName()) . ' WHERE `key` = :key ORDER BY `creationDate` ';
        }

        $data = $this->db->fetchAllAssociative($sql,
            ['key' => $key, 'languages' => $languages],
            ['languages' => ArrayParameterType::STRING]
        );

        if (!empty($data)) {
            foreach ($data as $d) {
                $this->model->addTranslation($d['language'], $d['text']);
                $this->model->setKey($d['key']);
                $this->model->setCreationDate($d['creationDate']);
                $this->model->setModificationDate($d['modificationDate']);
                $this->model->setType($d['type']);
                $this->model->setUserOwner($d['userOwner']);
                $this->model->setUserModification($d['userModification']);
            }
        } else {
            throw new NotFoundResourceException("Translation-Key -->'" . $key . "'<-- not found");
        }
    }

    /**
     * Save object to database
     */
    public function save(): void
    {
        //Create Domain table if doesn't exist
        $this->createOrUpdateTable();

        $this->updateModificationInfos();
        $sanitizer = $this->model->getTranslationSanitizer();

        $editableLanguages = [];
        if ($this->model->getDomain() != Model\Translation::DOMAIN_ADMIN) {
            if ($user = User::getById($this->model->getUserModification())) {
                $editableLanguages = $user->getAllowedLanguagesForEditingWebsiteTranslations();
            }
        }

        if ($this->model->getKey() !== '') {
            foreach ($this->model->getTranslations() as $language => $text) {
                if (count($editableLanguages) && !in_array($language, $editableLanguages)) {
                    Logger::warning(sprintf('User %s not allowed to edit %s translation', $user->getUsername(), $language)); // @phpstan-ignore-line

                    continue;
                }

                if ($text != strip_tags($text)) {
                    $text = $sanitizer->sanitizeFor('body', $text);
                    $this->model->addTranslation($language, $text);
                }

                $data = [
                    'key' => $this->model->getKey(),
                    'type' => $this->model->getType(),
                    'language' => $language,
                    'text' => $text,
                    'modificationDate' => $this->model->getModificationDate(),
                    'creationDate' => $this->model->getCreationDate(),
                    'userOwner' => $this->model->getUserOwner(),
                    'userModification' => $this->model->getUserModification(),
                ];
                Helper::upsert(
                    $this->db,
                    $this->db->quoteIdentifier($this->getDatabaseTableName()),
                    $data,
                    $this->getPrimaryKey($this->getDatabaseTableName())
                );
            }
        }
    }

    /**
     * Deletes object from database
     */
    public function delete(): void
    {
        $this->db->delete($this->db->quoteIdentifier($this->getDatabaseTableName()), [$this->db->quoteIdentifier('key') => $this->model->getKey()]);
    }

    /**
     * Returns a array containing all available languages
     *
     */
    public function getAvailableLanguages(): array
    {
        return $this->db->fetchFirstColumn('SELECT DISTINCT `language` FROM '
            . $this->db->quoteIdentifier($this->getDatabaseTableName()) . ';');
    }

    /**
     * Returns a array containing all available (registered) domains
     *
     */
    public function getAvailableDomains(): array
    {
        $domainTables = $this->db->fetchAllAssociative("SHOW TABLES LIKE 'translations_%'");
        $domains = [];

        foreach ($domainTables as $domainTable) {
            $domain =  str_replace('translations_', '', $domainTable[array_key_first($domainTable)]);
            if ($this->isAValidDomain($domain)) {
                $domains[] = $domain;
            }
        }

        return $domains;
    }

    /**
     * Returns boolean, if the domain table exists & domain registered in config
     *
     * The result is memoized per domain via the RuntimeCache for the remainder of the
     * request, since the underlying query is a "does this table exist" probe that is
     * otherwise repeated on every translation lookup for domains without a table
     * (e.g. the deprecated "admin" domain), see PEES-1281 / pimcore/service-operations#937.
     */
    public function isAValidDomain(string $domain): bool
    {
        $validDomains = $this->getValidDomainsCache();

        if (array_key_exists($domain, $validDomains)) {
            return $validDomains[$domain];
        }

        $isValid = false;

        try {
            $translationDomains = $this->model->getRegisteredDomains();
            if (in_array($domain, $translationDomains)) {
                $this->db->fetchOne(
                    'SELECT * FROM ' . $this->db->quoteIdentifier(self::TABLE_PREFIX . $domain) . ' LIMIT 1;'
                );
                $isValid = true;
            }
        } catch (Exception $e) {
            $isValid = false;
        }

        $validDomains[$domain] = $isValid;
        RuntimeCache::set(self::VALID_DOMAINS_CACHE_KEY, $validDomains);

        return $isValid;
    }

    /**
     * @return array<string, bool>
     */
    private function getValidDomainsCache(): array
    {
        if (RuntimeCache::isRegistered(self::VALID_DOMAINS_CACHE_KEY)) {
            return RuntimeCache::get(self::VALID_DOMAINS_CACHE_KEY);
        }

        return [];
    }

    public function createOrUpdateTable(): void
    {
        $table = $this->getDatabaseTableName();

        if ($table == self::TABLE_PREFIX) {
            throw new Exception('Domain is missing to create new translation domain');
        }

        $this->db->executeQuery('CREATE TABLE IF NOT EXISTS ' . $this->db->quoteIdentifier($table) . " (
                          `key` varchar(190) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL DEFAULT '',
                          `type` varchar(10) DEFAULT NULL,
                          `language` varchar(10) NOT NULL DEFAULT '',
                          `text` text DEFAULT NULL,
                          `creationDate` int(11) unsigned DEFAULT NULL,
                          `modificationDate` int(11) unsigned DEFAULT NULL,
                          `userOwner` int(11) unsigned DEFAULT NULL,
                          `userModification` int(11) unsigned DEFAULT NULL,
                          PRIMARY KEY (`key`,`language`),
                          KEY `language` (`language`)
                        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_520_ci;");

        $this->resetValidDomainCache();
    }

    /**
     * Clears the memoized isAValidDomain() result for this Dao's domain, so a domain
     * that just had its table created is recognized as valid within the same request.
     *
     * Only a cached `false` can become stale here (a table is never dropped by
     * createOrUpdateTable(), only created), so a cached `true` is left untouched -
     * otherwise every save() to an already-valid domain would force a redundant
     * re-query on the next isAValidDomain() call.
     *
     * While the RuntimeCache is disabled, RuntimeCache::set() ignores writes, so the whole
     * map is removed instead - the other domains are simply queried again.
     */
    private function resetValidDomainCache(): void
    {
        $domain = $this->model->getDomain();
        $validDomains = $this->getValidDomainsCache();

        if (($validDomains[$domain] ?? null) !== false) {
            return;
        }

        if (!RuntimeCache::isEnabled()) {
            RuntimeCache::getInstance()->offsetUnset(self::VALID_DOMAINS_CACHE_KEY);

            return;
        }

        unset($validDomains[$domain]);
        RuntimeCache::set(self::VALID_DOMAINS_CACHE_KEY, $validDomains);
    }

    protected function updateModificationInfos(): void
    {
        $updateTime = time();
        $this->model->setModificationDate($updateTime);

        if (!$this->model->getCreationDate()) {
            $this->model->setCreationDate($updateTime);
        }

        // auto assign user if possible, if no user present, use ID=0 which represents the "system" user
        $userId = \Pimcore\Tool\Admin::getCurrentUser()?->getId() ?? 0;
        $this->model->setUserModification($userId);

        if ($this->model->getUserOwner() === null) {
            $this->model->setUserOwner($userId);
        }
    }
}

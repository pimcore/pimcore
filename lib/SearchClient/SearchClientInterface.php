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

namespace Pimcore\SearchClient;

use Pimcore\SearchClient\Exception\ClientException;

interface SearchClientInterface
{
    /**
     * Returns the client of the underlying search engine library that this client wraps, for functionality
     * that is not part of this interface. The class depends on the implementation, e.g.
     * `OpenSearch\Client` or `Elastic\Elasticsearch\Client`. Implementations should narrow the return type.
     * Calls made on the returned object bypass the exception mapping of this client.
     */
    public function getOriginalClient(): object;

    /**
     * @throws ClientException
     */
    public function create(array $params): array;

    /**
     * @throws ClientException
     */
    public function search(array $params): array;

    /**
     * @throws ClientException
     */
    public function get(array $params): array;

    /**
     * @throws ClientException
     */
    public function exists(array $params): bool;

    /**
     * @throws ClientException
     */
    public function count(array $params): array;

    /**
     * @throws ClientException
     */
    public function index(array $params): array;

    /**
     * @throws ClientException
     */
    public function bulk(array $params): array;

    /**
     * @throws ClientException
     */
    public function delete(array $params): array;

    /**
     * @throws ClientException
     */
    public function updateByQuery(array $params): array;

    /**
     * @throws ClientException
     */
    public function deleteByQuery(array $params): array;

    /**
     * @throws ClientException
     */
    public function createIndex(array $params): array;

    /**
     * @throws ClientException
     */
    public function openIndex(array $params): array;

    /**
     * @throws ClientException
     */
    public function closeIndex(array $params): array;

    /**
     * @throws ClientException
     */
    public function getAllIndices(array $params): array;

    /**
     * @throws ClientException
     */
    public function existsIndex(array $params): bool;

    /**
     * @throws ClientException
     */
    public function reIndex(array $params): array;

    /**
     * @throws ClientException
     */
    public function refreshIndex(array $params = []): array;

    /**
     * @throws ClientException
     */
    public function flushIndex(array $params = []): array;

    /**
     * @throws ClientException
     */
    public function deleteIndex(array $params): array;

    /**
     * @throws ClientException
     */
    public function existsIndexAlias(array $params): bool;

    /**
     * @throws ClientException
     */
    public function getIndexAlias(array $params): array;

    /**
     * @throws ClientException
     */
    public function deleteIndexAlias(array $params): array;

    /**
     * @throws ClientException
     */
    public function getAllIndexAliases(array $params): array;

    /**
     * @throws ClientException
     */
    public function updateIndexAliases(array $params): array;

    /**
     * @throws ClientException
     */
    public function putIndexMapping(array $params): array;

    /**
     * @throws ClientException
     */
    public function getIndexMapping(array $params): array;

    /**
     * @throws ClientException
     */
    public function getIndexSettings(array $params): array;

    /**
     * @throws ClientException
     */
    public function putIndexSettings(array $params): array;

    /**
     * @throws ClientException
     */
    public function getIndexStats(array $params): array;
}

<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\FullTextSearch_Elasticsearch\Client;

/**
 * Indices API of OpenSearch, same signatures as the Elasticsearch client
 */
class OpenSearchIndices {
	public function __construct(
		private readonly OpenSearchClient $client,
	) {
	}

	public function exists(array $params): OpenSearchResponse {
		return $this->client->request('HEAD', '/' . $this->client->encode($params['index']), $params);
	}

	public function create(array $params): OpenSearchResponse {
		return $this->client->request('PUT', '/' . $this->client->encode($params['index']), $params);
	}

	public function delete(array $params): OpenSearchResponse {
		return $this->client->request('DELETE', '/' . $this->client->encode($params['index']), $params);
	}

	public function putMapping(array $params): OpenSearchResponse {
		return $this->client->request('PUT', '/' . $this->client->encode($params['index']) . '/_mapping', $params);
	}

	public function getMapping(array $params): OpenSearchResponse {
		return $this->client->request('GET', '/' . $this->client->encode($params['index']) . '/_mapping', $params);
	}
}

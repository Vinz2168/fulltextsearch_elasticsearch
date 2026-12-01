<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\FullTextSearch_Elasticsearch\Client;

/**
 * Ingest API of OpenSearch, same signatures as the Elasticsearch client
 */
class OpenSearchIngest {
	public function __construct(
		private readonly OpenSearchClient $client,
	) {
	}

	public function getPipeline(array $params): OpenSearchResponse {
		return $this->client->request('GET', '/_ingest/pipeline/' . $this->client->encode($params['id']), $params);
	}

	public function putPipeline(array $params): OpenSearchResponse {
		return $this->client->request('PUT', '/_ingest/pipeline/' . $this->client->encode($params['id']), $params);
	}

	public function deletePipeline(array $params): OpenSearchResponse {
		return $this->client->request('DELETE', '/_ingest/pipeline/' . $this->client->encode($params['id']), $params);
	}
}

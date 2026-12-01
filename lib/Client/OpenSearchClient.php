<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\FullTextSearch_Elasticsearch\Client;

use OCA\FullTextSearch_Elasticsearch\Vendor\Elastic\Elasticsearch\Exception\ClientResponseException;
use OCA\FullTextSearch_Elasticsearch\Vendor\Elastic\Elasticsearch\Exception\ServerResponseException;
use OCA\FullTextSearch_Elasticsearch\Vendor\Elastic\Transport\Exception\NoNodeAvailableException;
use OCA\FullTextSearch_Elasticsearch\Vendor\GuzzleHttp\Client as GuzzleClient;
use OCA\FullTextSearch_Elasticsearch\Vendor\GuzzleHttp\Exception\GuzzleException;
use Psr\Log\LoggerInterface;

/**
 * Minimal REST client for OpenSearch.
 *
 * The official Elasticsearch client refuses to talk to OpenSearch (product check and
 * `application/vnd.elasticsearch+json` compatibility headers), so this class implements
 * the subset of the API used by the app, with the same method names and parameters
 * (`index`, `id`, `body`, query string options) as the Elasticsearch client.
 *
 * To keep the error handling of the services unchanged, it throws the same exceptions
 * as the Elasticsearch client:
 *  - ClientResponseException on 4xx (message: raw JSON body, code: HTTP status)
 *  - ServerResponseException on 5xx
 *  - NoNodeAvailableException when no host can be reached
 */
class OpenSearchClient {
	/** parameters that are part of the path or the body, not of the query string */
	private const RESERVED_PARAMS = ['index', 'id', 'body', 'client', 'name'];

	private GuzzleClient $http;
	private OpenSearchIndices $indices;
	private OpenSearchIngest $ingest;

	/**
	 * @param string[] $hosts list of base urls, credentials already removed
	 * @param array{0: string, 1: string}|null $auth basic authentication
	 * @param bool|string $verify false, true or path to a CA bundle
	 */
	public function __construct(
		private readonly array $hosts,
		?array $auth,
		bool|string $verify,
		private readonly int $retries = 3,
		private readonly ?LoggerInterface $logger = null,
	) {
		$options = [
			'http_errors' => false,
			'verify' => $verify,
			'connect_timeout' => 10,
			'timeout' => 120,
			'headers' => [
				'Accept' => 'application/json',
			],
		];
		if ($auth !== null) {
			$options['auth'] = $auth;
		}

		$this->http = new GuzzleClient($options);
		$this->indices = new OpenSearchIndices($this);
		$this->ingest = new OpenSearchIngest($this);
	}

	public function indices(): OpenSearchIndices {
		return $this->indices;
	}

	public function ingest(): OpenSearchIngest {
		return $this->ingest;
	}

	public function info(array $params = []): OpenSearchResponse {
		return $this->request('GET', '/', $params);
	}

	public function ping(array $params = []): OpenSearchResponse {
		return $this->request('HEAD', '/', $params, notFoundIsError: false);
	}

	public function index(array $params): OpenSearchResponse {
		$path = '/' . $this->encode($params['index']) . '/_doc';
		if (isset($params['id'])) {
			return $this->request('PUT', $path . '/' . $this->encode($params['id']), $params);
		}

		return $this->request('POST', $path, $params);
	}

	public function update(array $params): OpenSearchResponse {
		return $this->request(
			'POST', '/' . $this->encode($params['index']) . '/_update/' . $this->encode($params['id']), $params
		);
	}

	public function delete(array $params): OpenSearchResponse {
		return $this->request(
			'DELETE', '/' . $this->encode($params['index']) . '/_doc/' . $this->encode($params['id']), $params
		);
	}

	public function get(array $params): OpenSearchResponse {
		return $this->request(
			'GET', '/' . $this->encode($params['index']) . '/_doc/' . $this->encode($params['id']), $params
		);
	}

	public function search(array $params): OpenSearchResponse {
		return $this->request('POST', '/' . $this->encode($params['index']) . '/_search', $params);
	}

	public function count(array $params): OpenSearchResponse {
		return $this->request('POST', '/' . $this->encode($params['index']) . '/_count', $params);
	}

	public function deleteByQuery(array $params): OpenSearchResponse {
		return $this->request('POST', '/' . $this->encode($params['index']) . '/_delete_by_query', $params);
	}

	/**
	 * @param bool $notFoundIsError if false, a 404 is returned as a response (used by HEAD requests)
	 *
	 * @throws ClientResponseException
	 * @throws ServerResponseException
	 * @throws NoNodeAvailableException
	 */
	public function request(
		string $method,
		string $path,
		array $params = [],
		bool $notFoundIsError = true,
	): OpenSearchResponse {
		$options = ['query' => $this->generateQueryString($params)];
		if (array_key_exists('body', $params)) {
			$options['body'] = json_encode($params['body'], JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
			$options['headers'] = ['Content-Type' => 'application/json'];
		}

		$lastException = null;
		$attempts = max(1, $this->retries + 1);
		for ($i = 0; $i < $attempts; $i++) {
			$host = $this->hosts[$i % count($this->hosts)];
			try {
				$response = $this->http->request($method, $host . $path, $options);
			} catch (GuzzleException $e) {
				// connection issue: try next host
				$lastException = $e;
				$this->logger?->debug('OpenSearch request failed on ' . $host, ['exception' => $e]);
				continue;
			}

			$result = new OpenSearchResponse($response->getStatusCode(), (string)$response->getBody());
			$this->logger?->debug('OpenSearch request', [
				'method' => $method,
				'path' => $path,
				'status' => $result->getStatusCode(),
			]);

			return $this->checkResponse($method, $result, $notFoundIsError);
		}

		throw new NoNodeAvailableException(
			'No OpenSearch node available: ' . ($lastException?->getMessage() ?? 'unknown error'),
			0,
			$lastException
		);
	}

	/**
	 * @throws ClientResponseException
	 * @throws ServerResponseException
	 */
	private function checkResponse(string $method, OpenSearchResponse $response, bool $notFoundIsError): OpenSearchResponse {
		$status = $response->getStatusCode();
		if ($status < 400) {
			return $response;
		}

		if ($status === 404 && ($method === 'HEAD' || !$notFoundIsError)) {
			return $response;
		}

		// keep the raw json as message, ElasticSearchPlatform::parseIndexErrorException() decodes it
		$message = ($response->getBody() !== '') ? $response->getBody() : ('HTTP ' . $status);
		if ($status >= 500) {
			throw new ServerResponseException($message, $status);
		}

		throw new ClientResponseException($message, $status);
	}

	private function generateQueryString(array $params): array {
		$query = [];
		foreach ($params as $k => $v) {
			if (in_array($k, self::RESERVED_PARAMS, true) || $v === null) {
				continue;
			}

			if (is_bool($v)) {
				$v = $v ? 'true' : 'false';
			} elseif (is_array($v)) {
				$v = implode(',', $v);
			}

			$query[$k] = (string)$v;
		}

		return $query;
	}

	public function encode(string|int $value): string {
		return rawurlencode((string)$value);
	}
}

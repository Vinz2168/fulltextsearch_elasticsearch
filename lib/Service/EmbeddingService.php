<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\FullTextSearch_Elasticsearch\Service;

use OCA\FullTextSearch_Elasticsearch\ConfigLexicon;
use OCA\FullTextSearch_Elasticsearch\Exceptions\EmbeddingException;
use OCP\Http\Client\IClientService;
use Throwable;

/**
 * Generate embeddings using an external, OpenAI-compatible, embedding API
 * (OpenAI, Azure OpenAI proxy, Ollama, LocalAI, vLLM, LiteLLM, HuggingFace TEI, ...):
 *
 *   POST {embedding_api_url}/embeddings
 *   {"model": "...", "input": ["text 1", "text 2"]}
 *   => {"data": [{"index": 0, "embedding": [...]}, {"index": 1, "embedding": [...]}]}
 */
class EmbeddingService {

	public function __construct(
		private readonly ConfigService $configService,
		private readonly IClientService $clientService,
	) {
	}

	public function isConfigured(): bool {
		return $this->configService->getString(ConfigLexicon::EMBEDDING_API_URL) !== ''
			&& $this->configService->getString(ConfigLexicon::EMBEDDING_MODEL) !== '';
	}

	/**
	 * @param string[] $texts
	 *
	 * @return list<list<float>> one vector per text, same order
	 * @throws EmbeddingException
	 */
	public function embed(array $texts): array {
		if ($texts === []) {
			return [];
		}

		if (!$this->isConfigured()) {
			throw new EmbeddingException('The embedding API is not configured');
		}

		$batchSize = max(1, $this->configService->getInt(ConfigLexicon::EMBEDDING_BATCH_SIZE));
		$vectors = [];
		foreach (array_chunk(array_values($texts), $batchSize) as $batch) {
			array_push($vectors, ...$this->embedBatch($batch));
		}

		return $vectors;
	}

	/**
	 * @param string[] $batch
	 *
	 * @return list<list<float>>
	 * @throws EmbeddingException
	 */
	private function embedBatch(array $batch): array {
		$url = rtrim($this->configService->getString(ConfigLexicon::EMBEDDING_API_URL), '/') . '/embeddings';
		$headers = ['Content-Type' => 'application/json', 'Accept' => 'application/json'];
		$apiKey = $this->configService->getEmbeddingApiKey();
		if ($apiKey !== '') {
			$headers['Authorization'] = 'Bearer ' . $apiKey;
		}

		$payload = [
			'model' => $this->configService->getString(ConfigLexicon::EMBEDDING_MODEL),
			'input' => $batch,
		];

		try {
			$response = $this->clientService->newClient()->post($url, [
				'headers' => $headers,
				'body' => json_encode($payload, JSON_THROW_ON_ERROR),
				'timeout' => max(1, $this->configService->getInt(ConfigLexicon::EMBEDDING_TIMEOUT)),
				'nextcloud' => ['allow_local_address' => true],
			]);
			$result = json_decode((string)$response->getBody(), true, flags: JSON_THROW_ON_ERROR);
		} catch (Throwable $e) {
			throw new EmbeddingException('Embedding API request failed: ' . $e->getMessage(), 0, $e);
		}

		$data = $result['data'] ?? null;
		if (!is_array($data) || count($data) !== count($batch)) {
			throw new EmbeddingException('Unexpected response from the embedding API');
		}

		// the API might not keep the order, use the index when available
		usort($data, static fn (array $a, array $b): int => ($a['index'] ?? 0) <=> ($b['index'] ?? 0));

		$expectedDimension = $this->configService->getInt(ConfigLexicon::VECTOR_DIMENSION);
		$vectors = [];
		foreach ($data as $entry) {
			$vector = $entry['embedding'] ?? null;
			if (!is_array($vector) || $vector === []) {
				throw new EmbeddingException('Embedding missing from the response of the embedding API');
			}

			if ($expectedDimension > 0 && count($vector) !== $expectedDimension) {
				throw new EmbeddingException(
					'The embedding API returned vectors of dimension ' . count($vector)
					. ', but the configured dimension is ' . $expectedDimension
				);
			}

			$vectors[] = array_map('floatval', array_values($vector));
		}

		return $vectors;
	}

	/**
	 * Split a text in overlapping chunks of words.
	 *
	 * @return string[]
	 */
	public function chunk(string $text): array {
		$words = preg_split('/\s+/u', trim($text), -1, PREG_SPLIT_NO_EMPTY);
		if ($words === false || $words === []) {
			return [];
		}

		$size = max(1, $this->configService->getInt(ConfigLexicon::VECTOR_CHUNK_SIZE));
		$overlap = min(max(0, $this->configService->getInt(ConfigLexicon::VECTOR_CHUNK_OVERLAP)), intdiv($size, 2));
		$maxChunks = $this->configService->getInt(ConfigLexicon::VECTOR_MAX_CHUNKS);
		$step = $size - $overlap;

		$chunks = [];
		for ($start = 0; $start < count($words); $start += $step) {
			$chunks[] = implode(' ', array_slice($words, $start, $size));
			if ($start + $size >= count($words) || ($maxChunks > 0 && count($chunks) >= $maxChunks)) {
				break;
			}
		}

		return $chunks;
	}
}

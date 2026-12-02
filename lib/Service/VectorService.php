<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\FullTextSearch_Elasticsearch\Service;

use OCA\FullTextSearch_Elasticsearch\Client\OpenSearchClient;
use OCA\FullTextSearch_Elasticsearch\ConfigLexicon;
use OCA\FullTextSearch_Elasticsearch\Exceptions\EmbeddingException;
use OCA\FullTextSearch_Elasticsearch\Model\VectorMode;
use OCA\FullTextSearch_Elasticsearch\Model\VectorSearchMode;
use OCA\FullTextSearch_Elasticsearch\Model\VectorType;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Everything related to vector (semantic) search: mapping, native ingest pipeline and queries.
 *
 * Fields stored in the index, depending on the mode:
 *
 * | mode     | engine        | fields                                                                         |
 * |----------|---------------|--------------------------------------------------------------------------------|
 * | external | both          | content_chunks: nested { text, embedding: knn_vector / dense_vector }          |
 * | native   | OpenSearch    | content_chunks_embedding: nested { text, knn: knn_vector }                     |
 * | native   | Elasticsearch | content_semantic: semantic_text (chunking + embedding done by Elasticsearch)   |
 * | native   | OpenSearch    | sparse: content_chunks_sparse: nested { text, sparse_encoding: rank_features } |
 *
 * In native mode, the text_chunking processor writes the chunks in content_chunks, then a script
 * moves the text of each chunk next to its vector: the best chunk is returned as excerpt.
 */
class VectorService {
	public const FIELD_CHUNKS = 'content_chunks';
	public const FIELD_CHUNKS_EMBEDDING = 'content_chunks_embedding';
	public const FIELD_SEMANTIC = 'content_semantic';
	public const FIELD_CHUNKS_SPARSE = 'content_chunks_sparse';
	public const FIELD_EMBEDDING_ERROR = 'embedding_error';

	/** pipeline generating the embeddings in native mode */
	public const EMBEDDING_PIPELINE_ID = 'nextcloud_embedding';

	/** bump whenever generateEmbeddingPipeline() changes, so that the pipeline is updated */
	public const EMBEDDING_PIPELINE_VERSION = 2;

	/** bump whenever the structure of the vector fields changes in native mode on OpenSearch */
	private const NATIVE_OPENSEARCH_LAYOUT = 'chunk-text-v2';

	public function __construct(
		private readonly ConfigService $configService,
		private readonly EmbeddingService $embeddingService,
		private readonly LoggerInterface $logger,
	) {
	}

	public function getMode(): VectorMode {
		return $this->configService->getVectorMode();
	}

	public function isEnabled(): bool {
		return $this->getMode() !== VectorMode::DISABLED;
	}

	public function isExternal(): bool {
		return $this->getMode() === VectorMode::EXTERNAL;
	}

	public function isNative(): bool {
		return $this->getMode() === VectorMode::NATIVE;
	}

	/**
	 * learned sparse vectors: OpenSearch neural sparse search, native mode only
	 */
	public function isSparse(): bool {
		return $this->isNative()
			&& $this->configService->isOpenSearch()
			&& $this->configService->getVectorType() === VectorType::SPARSE;
	}

	/**
	 * fields that must never be returned with search results
	 *
	 * @return string[]
	 */
	public function getVectorFields(): array {
		return [self::FIELD_CHUNKS, self::FIELD_CHUNKS_EMBEDDING, self::FIELD_CHUNKS_SPARSE, self::FIELD_SEMANTIC, self::FIELD_EMBEDDING_ERROR];
	}

	/**
	 * Signature of the settings that have an impact on the structure of the index.
	 * When it changes, the index must be reset and documents indexed again.
	 */
	public function getIndexSignature(): string {
		if (!$this->isEnabled()) {
			return '';
		}

		$parts = [
			$this->getMode()->value,
			$this->configService->getEngine()->value,
		];

		if ($this->isSparse()) {
			$parts[] = VectorType::SPARSE->value;
		} elseif ($this->isExternal() || $this->configService->isOpenSearch()) {
			$parts[] = (string)$this->configService->getInt(ConfigLexicon::VECTOR_DIMENSION);
		}
		if ($this->isNative()) {
			$parts[] = $this->configService->getString(ConfigLexicon::NATIVE_MODEL_ID);
			if ($this->configService->isOpenSearch()) {
				$parts[] = self::NATIVE_OPENSEARCH_LAYOUT;
			}
		} else {
			$parts[] = $this->configService->getString(ConfigLexicon::EMBEDDING_MODEL);
		}

		return implode(':', $parts);
	}

	/**
	 * settings added to the index on creation
	 */
	public function getIndexSettings(): array {
		// OpenSearch: knn_vector fields require the k-NN plugin to be enabled on the index
		if ($this->isEnabled() && $this->configService->isOpenSearch() && !$this->isSparse()) {
			return ['index.knn' => true];
		}

		return [];
	}

	/**
	 * properties added to the mapping of the index
	 */
	public function getMappingProperties(): array {
		if (!$this->isEnabled()) {
			return [];
		}

		$properties = [
			self::FIELD_EMBEDDING_ERROR => ['type' => 'keyword', 'ignore_above' => 1024],
		];

		if ($this->isNative() && !$this->configService->isOpenSearch()) {
			// Elasticsearch: chunking and embedding are done by the inference endpoint
			$properties[self::FIELD_SEMANTIC] = [
				'type' => 'semantic_text',
				'inference_id' => $this->configService->getString(ConfigLexicon::NATIVE_MODEL_ID),
			];

			return $properties;
		}

		if ($this->isSparse()) {
			// OpenSearch: text_chunking + sparse_encoding processors, weighted tokens of each chunk
			$properties[self::FIELD_CHUNKS] = ['type' => 'text', 'index' => false];
			$properties[self::FIELD_CHUNKS_SPARSE] = [
				'type' => 'nested',
				'properties' => [
					'text' => ['type' => 'text', 'index' => false],
					'sparse_encoding' => ['type' => 'rank_features'],
				],
			];

			return $properties;
		}

		if ($this->isNative()) {
			// OpenSearch: text_chunking + text_embedding processors
			$properties[self::FIELD_CHUNKS] = ['type' => 'text', 'index' => false];
			$properties[self::FIELD_CHUNKS_EMBEDDING] = [
				'type' => 'nested',
				'properties' => [
					'text' => ['type' => 'text', 'index' => false],
					'knn' => $this->generateVectorFieldMapping(),
				],
			];

			return $properties;
		}

		// external
		$properties[self::FIELD_CHUNKS] = [
			'type' => 'nested',
			'properties' => [
				'text' => ['type' => 'text', 'index' => false],
				'embedding' => $this->generateVectorFieldMapping(),
			],
		];

		return $properties;
	}

	private function generateVectorFieldMapping(): array {
		$dimension = $this->configService->getInt(ConfigLexicon::VECTOR_DIMENSION);
		if ($this->configService->isOpenSearch()) {
			return [
				'type' => 'knn_vector',
				'dimension' => $dimension,
				'method' => [
					'name' => 'hnsw',
					'engine' => 'lucene',
					'space_type' => 'cosinesimil',
				],
			];
		}

		return [
			'type' => 'dense_vector',
			'dims' => $dimension,
			'index' => true,
			'similarity' => 'cosine',
		];
	}

	/**
	 * Pipeline generating the embeddings in native mode. Called for documents with plain text content,
	 * and at the end of the attachment pipeline for documents with base64 encoded content.
	 *
	 * @param bool $complete
	 *
	 * @return array
	 */
	public function generateEmbeddingPipeline(bool $complete = true): array {
		$params = ['id' => self::EMBEDDING_PIPELINE_ID];
		if ($complete === false) {
			return $params;
		}

		// documents indexed again after a failure of the model are flagged with an embedding error
		$hasContent = 'ctx.content instanceof String && ctx.content.length() > 0 && ctx.' . self::FIELD_EMBEDDING_ERROR . ' == null';
		$onFailure = [
			[
				'set' => [
					'field' => self::FIELD_EMBEDDING_ERROR,
					'value' => '{{ _ingest.on_failure_message }}',
				],
			],
		];

		if (!$this->configService->isOpenSearch()) {
			// Elasticsearch: the semantic_text field generates the embeddings on its own
			$processors = [
				[
					'set' => [
						'if' => $hasContent,
						'field' => self::FIELD_SEMANTIC,
						'copy_from' => 'content',
					],
				],
			];
		} else {
			$size = max(1, $this->configService->getInt(ConfigLexicon::VECTOR_CHUNK_SIZE));
			$overlap = $this->configService->getInt(ConfigLexicon::VECTOR_CHUNK_OVERLAP);
			$overlapRate = round(min(0.5, max(0, $overlap / $size)), 2);

			$processors = [
				[
					'text_chunking' => [
						'if' => $hasContent,
						'algorithm' => [
							'fixed_token_length' => [
								'token_limit' => $size,
								'overlap_rate' => $overlapRate,
								'tokenizer' => 'standard',
							],
						],
						'field_map' => [
							'content' => self::FIELD_CHUNKS,
						],
					],
				],
				[
					// dense: text_embedding, sparse: sparse_encoding using the document model
					($this->isSparse() ? 'sparse_encoding' : 'text_embedding') => [
						'if' => 'ctx.' . self::FIELD_CHUNKS . ' != null',
						'model_id' => $this->configService->getString(ConfigLexicon::NATIVE_MODEL_ID),
						'field_map' => [
							self::FIELD_CHUNKS => $this->isSparse() ? self::FIELD_CHUNKS_SPARSE : self::FIELD_CHUNKS_EMBEDDING,
						],
						// a failing model must not prevent the document to be indexed
						'on_failure' => $onFailure,
					],
				],
				[
					// move the text of each chunk next to its vector, to return the best chunk as excerpt
					'script' => [
						'lang' => 'painless',
						'source' => <<<'PAINLESS'
							if (ctx.containsKey(params.chunks) && ctx[params.chunks] instanceof List
								&& ctx.containsKey(params.vectors) && ctx[params.vectors] instanceof List) {
								List chunks = ctx[params.chunks];
								List vectors = ctx[params.vectors];
								for (int i = 0; i < vectors.size() && i < chunks.size(); i++) {
									if (vectors[i] instanceof Map) {
										vectors[i].text = chunks[i];
									}
								}
							}
							ctx.remove(params.chunks);
							PAINLESS,
						'params' => [
							'chunks' => self::FIELD_CHUNKS,
							'vectors' => $this->isSparse() ? self::FIELD_CHUNKS_SPARSE : self::FIELD_CHUNKS_EMBEDDING,
						],
					],
				],
			];
		}

		$params['body'] = [
			'description' => $this->getEmbeddingPipelineDescription(),
			'processors' => $processors,
		];

		return $params;
	}

	/**
	 * the description contains the settings, so that the pipeline is updated when they change
	 */
	public function getEmbeddingPipelineDescription(): string {
		$description = 'Nextcloud embeddings v' . self::EMBEDDING_PIPELINE_VERSION . ' [' . $this->getIndexSignature();
		if ($this->configService->isOpenSearch()) {
			$description .= ':' . $this->configService->getInt(ConfigLexicon::VECTOR_CHUNK_SIZE)
				. ':' . $this->configService->getInt(ConfigLexicon::VECTOR_CHUNK_OVERLAP);
		}

		return $description . ']';
	}

	/**
	 * Generate the vector clause of the search query.
	 * Returns null if vector search is disabled or not available (ie. embedding API down),
	 * in which case the search falls back to full-text only.
	 *
	 * Access filters are not part of this clause: it is always used inside a bool query
	 * whose filters are applied to it.
	 */
	public function generateVectorQuery(string $search): ?array {
		$search = trim($search);
		if (!$this->isEnabled() || $search === '') {
			return null;
		}

		$k = max(1, $this->configService->getInt(ConfigLexicon::VECTOR_K));
		$boost = $this->configService->getFloat(ConfigLexicon::VECTOR_BOOST);
		if ($boost <= 0) {
			$boost = 1.0;
		}
		$openSearch = $this->configService->isOpenSearch();

		$minSimilarity = $this->configService->getFloat(ConfigLexicon::VECTOR_MIN_SIMILARITY);

		if ($this->isNative()) {
			$modelId = $this->configService->getString(ConfigLexicon::NATIVE_MODEL_ID);
			if ($modelId === '') {
				$this->logger->warning('vector search is enabled in native mode, but no model is configured');
				return null;
			}

			if ($this->isSparse()) {
				return $this->generateSparseQuery($search, $modelId, $boost);
			}

			if (!$openSearch) {
				return [
					'semantic' => [
						'field' => self::FIELD_SEMANTIC,
						'query' => $search,
						'boost' => $boost,
					],
				];
			}

			return [
				'nested' => [
					'path' => self::FIELD_CHUNKS_EMBEDDING,
					'score_mode' => 'max',
					'boost' => $boost,
					'query' => $this->applyOpenSearchMinSimilarity([
						'neural' => [
							self::FIELD_CHUNKS_EMBEDDING . '.knn' => [
								'query_text' => $search,
								// asymmetric models encode the queries with a different model
								'model_id' => $this->configService->getString(ConfigLexicon::NATIVE_QUERY_MODEL_ID) ?: $modelId,
								'k' => $k,
							],
						],
					], $minSimilarity),
					'inner_hits' => $this->generateChunkInnerHits(self::FIELD_CHUNKS_EMBEDDING),
				],
			];
		}

		// external: the embedding of the query is generated by Nextcloud
		try {
			$vector = $this->embeddingService->embed([$search])[0];
		} catch (EmbeddingException $e) {
			$this->logger->warning('could not generate the embedding of the search query, falling back to full-text search', ['exception' => $e]);
			return null;
		}

		$field = self::FIELD_CHUNKS . '.embedding';
		if ($openSearch) {
			$knn = $this->applyOpenSearchMinSimilarity(
				['knn' => [$field => ['vector' => $vector, 'k' => $k]]],
				$minSimilarity
			);
		} else {
			// Elasticsearch >= 8.12: knn query, num_candidates nearest neighbours per shard
			$knn = ['knn' => ['field' => $field, 'query_vector' => $vector, 'num_candidates' => $k]];
			if ($minSimilarity > 0) {
				$knn['knn']['similarity'] = $minSimilarity;
			}
		}

		return [
			'nested' => [
				'path' => self::FIELD_CHUNKS,
				'score_mode' => 'max',
				'boost' => $boost,
				'query' => $knn,
				// the best matching chunk is returned as excerpt
				'inner_hits' => $this->generateChunkInnerHits(self::FIELD_CHUNKS),
			],
		];
	}

	/**
	 * OpenSearch neural sparse query on the chunks of the documents. The query is encoded by:
	 *  - an analyzer, for inference-free models (native_query_analyzer, ie. bert-uncased)
	 *  - the query model of asymmetric models (native_query_model_id, ie. the query encoder of
	 *    opensearch-neural-sparse-encoding-asym-v1)
	 *  - the document model otherwise
	 * The score is a dot product of weighted tokens, not a similarity between 0 and 1: chunks are
	 * filtered using vector_sparse_min_score instead. Learned sparse models expand the documents
	 * with many related tokens, a lot of documents share at least one marginal token with a query.
	 */
	private function generateSparseQuery(string $search, string $documentModelId, float $boost): array {
		$neuralSparse = ['query_text' => $search];
		$analyzer = $this->configService->getString(ConfigLexicon::NATIVE_QUERY_ANALYZER);
		$queryModelId = $this->configService->getString(ConfigLexicon::NATIVE_QUERY_MODEL_ID);
		if ($analyzer !== '') {
			$neuralSparse['analyzer'] = $analyzer;
		} else {
			$neuralSparse['model_id'] = ($queryModelId !== '') ? $queryModelId : $documentModelId;
		}

		$query = [
			'neural_sparse' => [
				self::FIELD_CHUNKS_SPARSE . '.sparse_encoding' => $neuralSparse,
			],
		];

		$minScore = $this->configService->getFloat(ConfigLexicon::VECTOR_SPARSE_MIN_SCORE);
		if ($minScore > 0) {
			$query = ['function_score' => ['query' => $query, 'min_score' => $minScore]];
		}

		return [
			'nested' => [
				'path' => self::FIELD_CHUNKS_SPARSE,
				'score_mode' => 'max',
				'boost' => $boost,
				'query' => $query,
				'inner_hits' => $this->generateChunkInnerHits(self::FIELD_CHUNKS_SPARSE),
			],
		];
	}

	/**
	 * Only keep chunks similar enough to the query, instead of always returning the k nearest ones.
	 * Radial search (min_score in the knn query) does not support nested fields on OpenSearch, so the
	 * threshold is applied on the score of each chunk, which is (1 + cosine similarity) / 2.
	 */
	private function applyOpenSearchMinSimilarity(array $query, float $minSimilarity): array {
		if ($minSimilarity <= 0) {
			return $query;
		}

		return [
			'function_score' => [
				'query' => $query,
				'min_score' => (1 + $minSimilarity) / 2,
			],
		];
	}

	public function isSemanticOnly(): bool {
		return $this->configService->getVectorSearchMode() === VectorSearchMode::SEMANTIC;
	}

	/**
	 * Keep only the sentences of a chunk that are relevant to the search, using a sentence
	 * highlighting model deployed in ML Commons (ie. opensearch-semantic-highlighter-v1).
	 * The model is called with {"question", "context"} and returns the character offsets of the
	 * relevant sentences: {"highlights": [{"start", "end"}]}.
	 *
	 * @return string|null null if not configured, failing, or no sentence selected by the model
	 */
	public function highlightChunk(OpenSearchClient $client, string $search, string $chunk): ?string {
		$modelId = $this->configService->getString(ConfigLexicon::NATIVE_HIGHLIGHT_MODEL_ID);
		if ($modelId === '' || !$this->isNative() || trim($search) === '' || trim($chunk) === '') {
			return null;
		}

		try {
			$result = $client->request('POST', '/_plugins/_ml/models/' . $client->encode($modelId) . '/_predict', [
				'body' => ['parameters' => ['inputs' => ['question' => $search, 'context' => $chunk]]],
			])->asArray();
		} catch (Throwable $e) {
			$this->logger->warning('sentence highlighting failed, the excerpt is the beginning of the chunk', ['exception' => $e]);
			return null;
		}

		$output = $result['inference_results'][0]['output'][0] ?? [];
		$highlights = $output['dataAsMap']['highlights'] ?? $output['dataAsMap']['response'] ?? [];
		$sentences = [];
		foreach (is_array($highlights) ? $highlights : [] as $highlight) {
			$start = (int)($highlight['start'] ?? -1);
			$end = (int)($highlight['end'] ?? -1);
			if ($start >= 0 && $end > $start) {
				$sentences[] = trim(mb_substr($chunk, $start, $end - $start));
			}
		}

		$sentences = array_filter($sentences);
		return ($sentences === []) ? null : implode(' … ', $sentences);
	}

	/**
	 * the best matching chunk of each document, returned as excerpt
	 */
	private function generateChunkInnerHits(string $path): array {
		return [
			'size' => 1,
			'_source' => ['includes' => [$path . '.text']],
		];
	}

	/**
	 * Extract the best matching chunk from the inner hits of a search result
	 *
	 * @return string[]
	 */
	public function parseInnerHitsExcerpts(array $entry): array {
		$excerpts = [];
		foreach ([self::FIELD_CHUNKS, self::FIELD_CHUNKS_EMBEDDING, self::FIELD_CHUNKS_SPARSE] as $path) {
			foreach ($entry['inner_hits'][$path]['hits']['hits'] ?? [] as $hit) {
				$source = $hit['_source'] ?? [];
				$text = $source['text'] ?? $source[$path]['text'] ?? null;
				if (is_string($text) && trim($text) !== '') {
					$excerpts[] = trim($text);
				}
			}
		}

		return $excerpts;
	}
}

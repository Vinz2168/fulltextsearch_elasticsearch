<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2018 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\FullTextSearch_Elasticsearch\Service;

use OCA\FullTextSearch_Elasticsearch\ConfigLexicon;
use OCA\FullTextSearch_Elasticsearch\Exceptions\ConfigurationException;
use OCA\FullTextSearch_Elasticsearch\Model\SearchEngine;
use OCA\FullTextSearch_Elasticsearch\Model\VectorMode;
use OCA\FullTextSearch_Elasticsearch\Model\VectorSearchMode;
use OCA\FullTextSearch_Elasticsearch\Model\VectorType;
use OCP\AppFramework\Services\IAppConfig;

/**
 * Class ConfigService
 *
 * @package OCA\FullTextSearch_Elasticsearch\Service
 */
class ConfigService {
	/** value returned instead of secrets */
	public const SECRET_MASK = '********';

	/** engine the platform is currently connected to (set at runtime, once detected) */
	private ?SearchEngine $runtimeEngine = null;

	public function __construct(
		private readonly IAppConfig $appConfig,
	) {
	}

	/**
	 * @return array<string, bool|int|float|string>
	 */
	public function getConfig(): array {
		return [
			ConfigLexicon::FIELDS_LIMIT => $this->appConfig->getAppValueInt(ConfigLexicon::FIELDS_LIMIT),
			ConfigLexicon::ELASTIC_HOST => $this->appConfig->getAppValueString(ConfigLexicon::ELASTIC_HOST),
			ConfigLexicon::ELASTIC_INDEX => $this->appConfig->getAppValueString(ConfigLexicon::ELASTIC_INDEX),
			ConfigLexicon::ELASTIC_LOGGER_ENABLED => $this->appConfig->getAppValueBool(ConfigLexicon::ELASTIC_LOGGER_ENABLED),
			ConfigLexicon::ANALYZER_TOKENIZER => $this->appConfig->getAppValueString(ConfigLexicon::ANALYZER_TOKENIZER),
			ConfigLexicon::ALLOW_SELF_SIGNED_CERT => $this->appConfig->getAppValueBool(ConfigLexicon::ALLOW_SELF_SIGNED_CERT),
			ConfigLexicon::SEARCH_ENGINE => $this->getSearchEngine()->value,
			ConfigLexicon::VECTOR_MODE => $this->getVectorMode()->value,
			ConfigLexicon::VECTOR_SEARCH_MODE => $this->getVectorSearchMode()->value,
			ConfigLexicon::VECTOR_DIMENSION => $this->appConfig->getAppValueInt(ConfigLexicon::VECTOR_DIMENSION),
			ConfigLexicon::VECTOR_K => $this->appConfig->getAppValueInt(ConfigLexicon::VECTOR_K),
			ConfigLexicon::VECTOR_BOOST => $this->appConfig->getAppValueFloat(ConfigLexicon::VECTOR_BOOST),
			ConfigLexicon::VECTOR_MIN_SIMILARITY => $this->appConfig->getAppValueFloat(ConfigLexicon::VECTOR_MIN_SIMILARITY),
			ConfigLexicon::VECTOR_CHUNK_SIZE => $this->appConfig->getAppValueInt(ConfigLexicon::VECTOR_CHUNK_SIZE),
			ConfigLexicon::VECTOR_CHUNK_OVERLAP => $this->appConfig->getAppValueInt(ConfigLexicon::VECTOR_CHUNK_OVERLAP),
			ConfigLexicon::VECTOR_MAX_CHUNKS => $this->appConfig->getAppValueInt(ConfigLexicon::VECTOR_MAX_CHUNKS),
			ConfigLexicon::NATIVE_MODEL_ID => $this->appConfig->getAppValueString(ConfigLexicon::NATIVE_MODEL_ID),
			ConfigLexicon::VECTOR_TYPE => $this->getVectorType()->value,
			ConfigLexicon::NATIVE_QUERY_MODEL_ID => $this->appConfig->getAppValueString(ConfigLexicon::NATIVE_QUERY_MODEL_ID),
			ConfigLexicon::NATIVE_QUERY_ANALYZER => $this->appConfig->getAppValueString(ConfigLexicon::NATIVE_QUERY_ANALYZER),
			ConfigLexicon::VECTOR_SPARSE_MIN_SCORE => $this->appConfig->getAppValueFloat(ConfigLexicon::VECTOR_SPARSE_MIN_SCORE),
			ConfigLexicon::NATIVE_HIGHLIGHT_MODEL_ID => $this->appConfig->getAppValueString(ConfigLexicon::NATIVE_HIGHLIGHT_MODEL_ID),
			ConfigLexicon::EMBEDDING_API_URL => $this->appConfig->getAppValueString(ConfigLexicon::EMBEDDING_API_URL),
			ConfigLexicon::EMBEDDING_API_KEY => ($this->getEmbeddingApiKey() === '') ? '' : self::SECRET_MASK,
			ConfigLexicon::EMBEDDING_MODEL => $this->appConfig->getAppValueString(ConfigLexicon::EMBEDDING_MODEL),
			ConfigLexicon::EMBEDDING_BATCH_SIZE => $this->appConfig->getAppValueInt(ConfigLexicon::EMBEDDING_BATCH_SIZE),
			ConfigLexicon::EMBEDDING_TIMEOUT => $this->appConfig->getAppValueInt(ConfigLexicon::EMBEDDING_TIMEOUT),
		];
	}

	public function setConfig(array $save): void {
		foreach (array_keys($save) as $k) {
			switch ($k) {
				case ConfigLexicon::FIELDS_LIMIT:
				case ConfigLexicon::VECTOR_DIMENSION:
				case ConfigLexicon::VECTOR_K:
				case ConfigLexicon::VECTOR_CHUNK_SIZE:
				case ConfigLexicon::VECTOR_CHUNK_OVERLAP:
				case ConfigLexicon::VECTOR_MAX_CHUNKS:
				case ConfigLexicon::EMBEDDING_BATCH_SIZE:
				case ConfigLexicon::EMBEDDING_TIMEOUT:
					$this->appConfig->setAppValueInt($k, max(0, (int)$save[$k]));
					break;

				case ConfigLexicon::VECTOR_BOOST:
				case ConfigLexicon::VECTOR_SPARSE_MIN_SCORE:
					$this->appConfig->setAppValueFloat($k, max(0.0, (float)$save[$k]));
					break;

				case ConfigLexicon::VECTOR_MIN_SIMILARITY:
					$this->appConfig->setAppValueFloat($k, min(1.0, max(0.0, (float)$save[$k])));
					break;

				case ConfigLexicon::ELASTIC_HOST:
				case ConfigLexicon::ELASTIC_INDEX:
				case ConfigLexicon::ANALYZER_TOKENIZER:
				case ConfigLexicon::NATIVE_MODEL_ID:
				case ConfigLexicon::NATIVE_QUERY_MODEL_ID:
				case ConfigLexicon::NATIVE_QUERY_ANALYZER:
				case ConfigLexicon::NATIVE_HIGHLIGHT_MODEL_ID:
				case ConfigLexicon::EMBEDDING_API_URL:
				case ConfigLexicon::EMBEDDING_MODEL:
					$this->appConfig->setAppValueString($k, trim((string)$save[$k]));
					break;

				case ConfigLexicon::EMBEDDING_API_KEY:
					// the masked value sent back by the admin form must not overwrite the stored secret
					if ($save[$k] !== self::SECRET_MASK) {
						$this->appConfig->setAppValueString($k, trim((string)$save[$k]), sensitive: true);
					}
					break;

				case ConfigLexicon::SEARCH_ENGINE:
					$this->appConfig->setAppValueString($k, (SearchEngine::tryFrom((string)$save[$k]) ?? SearchEngine::AUTO)->value);
					$this->runtimeEngine = null;
					break;

				case ConfigLexicon::VECTOR_MODE:
					$this->appConfig->setAppValueString($k, (VectorMode::tryFrom((string)$save[$k]) ?? VectorMode::DISABLED)->value);
					break;

				case ConfigLexicon::VECTOR_TYPE:
					$this->appConfig->setAppValueString($k, (VectorType::tryFrom((string)$save[$k]) ?? VectorType::DENSE)->value);
					break;

				case ConfigLexicon::VECTOR_SEARCH_MODE:
					$this->appConfig->setAppValueString($k, (VectorSearchMode::tryFrom((string)$save[$k]) ?? VectorSearchMode::HYBRID)->value);
					break;

				case ConfigLexicon::ELASTIC_LOGGER_ENABLED:
				case ConfigLexicon::ALLOW_SELF_SIGNED_CERT:
					$this->appConfig->setAppValueBool($k, (bool)$save[$k]);
					break;
			}
		}
	}

	public function getElasticIndex(): string {
		$index = $this->appConfig->getAppValueString(ConfigLexicon::ELASTIC_INDEX);
		if ($index === '') {
			throw new ConfigurationException('Your ElasticSearchPlatform is not configured properly');
		}

		return $index;
	}

	public function checkConfig(array $data): bool {
		return true;
	}

	/**
	 * engine as configured by the admin (can be AUTO)
	 */
	public function getSearchEngine(): SearchEngine {
		return SearchEngine::tryFrom($this->appConfig->getAppValueString(ConfigLexicon::SEARCH_ENGINE))
			?? SearchEngine::AUTO;
	}

	/**
	 * set by the platform once connected and the engine detected
	 */
	public function setRuntimeEngine(SearchEngine $engine): void {
		$this->runtimeEngine = $engine;
	}

	/**
	 * engine currently in use: the detected one if the platform is connected, the configured one otherwise.
	 * AUTO is considered as Elasticsearch.
	 */
	public function getEngine(): SearchEngine {
		$engine = $this->runtimeEngine ?? $this->getSearchEngine();

		return ($engine === SearchEngine::AUTO) ? SearchEngine::ELASTICSEARCH : $engine;
	}

	/**
	 * name of the engine in use, for messages displayed to the admin
	 */
	public function getEngineLabel(): string {
		return $this->isOpenSearch() ? 'OpenSearch' : 'Elasticsearch';
	}

	public function isOpenSearch(): bool {
		return $this->getEngine() === SearchEngine::OPENSEARCH;
	}

	public function getVectorMode(): VectorMode {
		return VectorMode::tryFrom($this->appConfig->getAppValueString(ConfigLexicon::VECTOR_MODE))
			?? VectorMode::DISABLED;
	}

	public function getVectorType(): VectorType {
		return VectorType::tryFrom($this->appConfig->getAppValueString(ConfigLexicon::VECTOR_TYPE))
			?? VectorType::DENSE;
	}

	public function getVectorSearchMode(): VectorSearchMode {
		return VectorSearchMode::tryFrom($this->appConfig->getAppValueString(ConfigLexicon::VECTOR_SEARCH_MODE))
			?? VectorSearchMode::HYBRID;
	}

	public function getEmbeddingApiKey(): string {
		return $this->appConfig->getAppValueString(ConfigLexicon::EMBEDDING_API_KEY);
	}

	public function getInt(string $key): int {
		return $this->appConfig->getAppValueInt($key);
	}

	public function getFloat(string $key): float {
		return $this->appConfig->getAppValueFloat($key);
	}

	public function getString(string $key): string {
		return $this->appConfig->getAppValueString($key);
	}

	public function setString(string $key, string $value): void {
		$this->appConfig->setAppValueString($key, $value);
	}
}

<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2018 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\FullTextSearch_Elasticsearch\Service;

use OCA\FullTextSearch_Elasticsearch\Client\OpenSearchClient;
use OCA\FullTextSearch_Elasticsearch\ConfigLexicon;
use OCA\FullTextSearch_Elasticsearch\Exceptions\AccessIsEmptyException;
use OCA\FullTextSearch_Elasticsearch\Exceptions\ConfigurationException;
use OCA\FullTextSearch_Elasticsearch\Vendor\Elastic\Elasticsearch\Client;
use OCA\FullTextSearch_Elasticsearch\Vendor\Elastic\Elasticsearch\Exception\ClientResponseException;
use OCA\FullTextSearch_Elasticsearch\Vendor\Elastic\Elasticsearch\Exception\MissingParameterException;
use OCA\FullTextSearch_Elasticsearch\Vendor\Elastic\Elasticsearch\Exception\ServerResponseException;
use OCA\FullTextSearch_Elasticsearch\Vendor8\Elastic\Elasticsearch\Client as Client8;
use OCA\FullTextSearch_Elasticsearch\Vendor8\Elastic\Elasticsearch\Exception\ClientResponseException as ClientResponseException8;
use OCA\FullTextSearch_Elasticsearch\Vendor8\Elastic\Elasticsearch\Exception\MissingParameterException as MissingParameterException8;
use OCA\FullTextSearch_Elasticsearch\Vendor8\Elastic\Elasticsearch\Exception\ServerResponseException as ServerResponseException8;
use OCP\AppFramework\Services\IAppConfig;
use OCP\FullTextSearch\Model\IIndexDocument;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Class IndexMappingService
 *
 * @package OCA\FullTextSearch_Elasticsearch\Service
 */
class IndexMappingService {

	public const INGEST_PIPELINE_ID = 'attachment';

	/**
	 * Bump this whenever generateGlobalIngest() changes, so existing installations
	 * get their pipeline updated on the next index run.
	 */
	public const INGEST_PIPELINE_VERSION = 1;

	/** Set on every document processed by the current pipeline */
	public const INGEST_PIPELINE_VERSION_FIELD = 'ingest_pipeline_version';

	public function __construct(
		private ConfigService $configService,
		private readonly IAppConfig $appConfig,
		private readonly VectorService $vectorService,
		private readonly EmbeddingService $embeddingService,
		private readonly LoggerInterface $logger,
	) {
	}

	/**
	 * @param Client|Client8|OpenSearchClient $client
	 * @param IIndexDocument $document
	 *
	 * @return array
	 * @throws AccessIsEmptyException
	 * @throws ConfigurationException
	 * @throws ClientResponseException|ClientResponseException8
	 * @throws MissingParameterException|MissingParameterException8
	 * @throws ServerResponseException|ServerResponseException8
	 */
	public function indexDocumentNew(
		Client|Client8|OpenSearchClient $client,
		IIndexDocument $document,
		?string $skipEmbeddingsReason = null,
	): array {
		$index = [
			'index'
				=> [
					'index' => $this->configService->getElasticIndex(),
					'id' => $document->getProviderId() . ':' . $document->getId(),
					'body' => $this->generateIndexBody($document)
				]
		];

		$this->onIndexingDocument($document, $index);

		if ($skipEmbeddingsReason !== null) {
			// the embedding pipeline ignores documents with an embedding error
			$index['index']['body'][VectorService::FIELD_EMBEDDING_ERROR] = mb_substr($skipEmbeddingsReason, 0, 1000);
			$result = $client->index($index['index']);

			return $result->asArray();
		}

		// external embeddings: plain text content can be embedded right away
		$plainContent = $this->vectorService->isExternal()
			&& $document->getContent() !== ''
			&& $document->isContentEncoded() !== IIndexDocument::ENCODED_BASE64;
		if ($plainContent) {
			$index['index']['body'] = array_merge(
				$index['index']['body'],
				$this->generateExternalEmbeddings($document->getContent())
			);
		}

		$result = $client->index($index['index']);

		// external embeddings: base64 content is extracted by the attachment pipeline first,
		// the extracted text is read back from the index and the embeddings added to the document
		if ($this->vectorService->isExternal() && !$plainContent && $document->getContent() !== '') {
			$this->addExternalEmbeddings($client, $index['index']['index'], $index['index']['id']);
		}

		return $result->asArray();
	}

	/**
	 * generate the chunks and their embeddings. On failure, the document is still indexed
	 * (searchable using full-text search) and the error is stored in the document.
	 */
	private function generateExternalEmbeddings(string $content): array {
		try {
			$chunks = $this->embeddingService->chunk($content);
			$vectors = $this->embeddingService->embed($chunks);
		} catch (Throwable $e) {
			$this->logger->warning('could not generate the embeddings of a document', ['exception' => $e]);

			return [VectorService::FIELD_EMBEDDING_ERROR => mb_substr($e->getMessage(), 0, 1000)];
		}

		$nested = [];
		foreach ($chunks as $i => $chunk) {
			$nested[] = ['text' => $chunk, 'embedding' => $vectors[$i]];
		}

		return [VectorService::FIELD_CHUNKS => $nested];
	}

	private function addExternalEmbeddings(Client|Client8|OpenSearchClient $client, string $indexName, string $id): void {
		try {
			$source = $client->get([
				'index' => $indexName,
				'id' => $id,
				'_source_includes' => 'content',
			])->asArray();
			$content = $source['_source']['content'] ?? '';
			if (!is_string($content) || trim($content) === '') {
				return;
			}

			$client->update([
				'index' => $indexName,
				'id' => $id,
				'body' => ['doc' => $this->generateExternalEmbeddings($content)],
			]);
		} catch (Throwable $e) {
			$this->logger->warning('could not add embeddings to document ' . $id, ['exception' => $e]);
		}
	}

	/**
	 * @param Client|Client8|OpenSearchClient $client
	 * @param IIndexDocument $document
	 *
	 * @return array
	 * @throws AccessIsEmptyException
	 * @throws ClientResponseException|ClientResponseException8
	 * @throws ConfigurationException
	 * @throws MissingParameterException|MissingParameterException8
	 * @throws ServerResponseException|ServerResponseException8
	 */
	public function indexDocumentUpdate(Client|Client8|OpenSearchClient $client, IIndexDocument $document): array {
		$index = [
			'index'
				=> [
					'index' => $this->configService->getElasticIndex(),
					'id' => $document->getProviderId() . ':' . $document->getId(),
					'body' => ['doc' => $this->generateIndexBody($document)]
				]
		];

		$this->onIndexingDocument($document, $index);
		try {
			$result = $client->update($index['index']);

			return $result->asArray();
		} catch (ClientResponseException|ClientResponseException8 $e) {
			return $this->indexDocumentNew($client, $document);
		}
	}

	/**
	 * @param Client|Client8|OpenSearchClient $client
	 * @param string $providerId
	 * @param string $documentId
	 *
	 * @throws ConfigurationException
	 * @throws MissingParameterException|MissingParameterException8
	 * @throws ServerResponseException|ServerResponseException8
	 */
	public function indexDocumentRemove(Client|Client8|OpenSearchClient $client, string $providerId, string $documentId): void {
		$index = [
			'index'
				=> [
					'index' => $this->configService->getElasticIndex(),
					'id' => $providerId . ':' . $documentId,
				]
		];

		try {
			$client->delete($index['index']);
		} catch (ClientResponseException|ClientResponseException8 $e) {
		}
	}

	/**
	 * @param IIndexDocument $document
	 * @param array $arr
	 */
	public function onIndexingDocument(IIndexDocument $document, array &$arr): void {
		if ($document->getContent() === '') {
			return;
		}

		if ($document->isContentEncoded() === IIndexDocument::ENCODED_BASE64) {
			// the attachment pipeline calls the embedding pipeline when native vector search is enabled
			$arr['index']['pipeline'] = self::INGEST_PIPELINE_ID;
		} elseif ($this->vectorService->isNative()) {
			$arr['index']['pipeline'] = VectorService::EMBEDDING_PIPELINE_ID;
		}
	}

	/**
	 * @param IIndexDocument $document
	 *
	 * @return array
	 * @throws AccessIsEmptyException
	 */
	public function generateIndexBody(IIndexDocument $document): array {
		$access = $document->getAccess();

		// TODO: check if we can just update META or just update CONTENT.
		//		$index = $document->getIndex();
		//		$body = [];

		// TODO: isStatus ALL or META (uncomment condition)
		//		if ($index->isStatus(IIndex::INDEX_META)) {
		$body = [
			'owner' => $access->getOwnerId(),
			'users' => $access->getUsers(),
			'groups' => $access->getGroups(),
			'circles' => $access->getCircles(),
			'links' => $access->getLinks(),
			'metatags' => $document->getMetaTags(),
			'subtags' => $document->getSubTags(true),
			'tags' => $document->getTags(),
			'hash' => $document->getHash(),
			'provider' => $document->getProviderId(),
			'lastModified' => $document->getModifiedTime(),
			'source' => $document->getSource(),
			'title' => $document->getTitle(),
			'parts' => $document->getParts(),
		];
		//		}

		// TODO: isStatus ALL or CONTENT (uncomment condition)
		//		if ($index->isStatus(IIndex::INDEX_CONTENT)) {
		$body['content'] = $document->getContent();
		//		}
		return array_merge($document->getInfoAll(), $body);
	}

	/**
	 * @param bool $complete
	 *
	 * @return array
	 * @throws ConfigurationException
	 */
	public function generateGlobalMap(bool $complete = true): array {
		$params = [
			'index' => $this->configService->getElasticIndex()
		];

		if ($complete === false) {
			return $params;
		}

		$params['body'] = [
			'settings' => [
				'index.mapping.total_fields.limit' => $this->appConfig->getAppValueInt(ConfigLexicon::FIELDS_LIMIT),
				'analysis' => [
					'filter' => [
						'shingle' => [
							'type' => 'shingle'
						]
					],
					'char_filter' => [
						'pre_negs' => [
							'type' => 'pattern_replace',
							'pattern' => '(\\w+)\\s+((?i:never|no|nothing|nowhere|noone|none|not|havent|hasnt|hadnt|cant|couldnt|shouldnt|wont|wouldnt|dont|doesnt|didnt|isnt|arent|aint))\\b',
							'replacement' => '~$1 $2'
						],
						'post_negs' => [
							'type' => 'pattern_replace',
							'pattern' => '\\b((?i:never|no|nothing|nowhere|noone|none|not|havent|hasnt|hadnt|cant|couldnt|shouldnt|wont|wouldnt|dont|doesnt|didnt|isnt|arent|aint))\\s+(\\w+)',
							'replacement' => '$1 ~$2'
						]
					],
					'analyzer' => [
						'analyzer' => [
							'type' => 'custom',
							'tokenizer' => $this->appConfig->getAppValueString(ConfigLexicon::ANALYZER_TOKENIZER),
							'filter' => ['lowercase', 'stop', 'kstem']
						]
					]
				]
			] + $this->vectorService->getIndexSettings(),
			'mappings' => [
				'dynamic' => true,
				'properties' => [
					'source' => [
						'type' => 'keyword'
					],
					'title' => [
						'type' => 'text',
						'analyzer' => 'keyword',
						'term_vector' => 'with_positions_offsets',
					],
					'provider' => [
						'type' => 'keyword'
					],
					'lastModified' => [
						'type' => 'integer',
					],
					'tags' => [
						'type' => 'keyword'
					],
					'metatags' => [
						'type' => 'keyword'
					],
					'subtags' => [
						'type' => 'keyword'
					],
					'content' => [
						'type' => 'text',
						'analyzer' => 'analyzer',
						'term_vector' => 'with_positions_offsets',
					],
					'owner' => [
						'fields' => [
							'keyword' => [
								'type' => 'keyword'
							]
						],
						'type' => 'keyword'
					],
					'users' => [
						'fields' => [
							'keyword' => [
								'type' => 'keyword'
							]
						],
						'type' => 'keyword'
					],
					'groups' => [
						'fields' => [
							'keyword' => [
								'type' => 'keyword'
							]
						],
						'type' => 'keyword'
					],
					'circles' => [
						'fields' => [
							'keyword' => [
								'type' => 'keyword'
							]
						],
						'type' => 'keyword'
					],
					'links' => [
						'type' => 'keyword'
					],
					'hash' => [
						'type' => 'keyword'
					],
					self::INGEST_PIPELINE_VERSION_FIELD => [
						'type' => 'integer'
					]
				]
			]
		];

		$params['body']['mappings']['properties'] = array_merge(
			$params['body']['mappings']['properties'],
			$this->vectorService->getMappingProperties()
		);

		return $params;
	}

	/**
	 * the description contains the vector settings, so that the pipeline is updated when they change
	 */
	public function getIngestPipelineDescription(): string {
		if (!$this->vectorService->isNative()) {
			return 'attachment';
		}

		return 'attachment + ' . $this->vectorService->getEmbeddingPipelineDescription();
	}

	/**
	 * @param bool $complete
	 *
	 * @return array
	 */
	public function generateGlobalIngest(bool $complete = true): array {
		$params = ['id' => self::INGEST_PIPELINE_ID];

		if ($complete === false) {
			return $params;
		}

		$params['body'] = [
			'description' => $this->getIngestPipelineDescription(),
			'version' => self::INGEST_PIPELINE_VERSION,
			'processors' => [
				[
					'attachment' => [
						'remove_binary' => true,
						'field' => 'content',
						'indexed_chars' => -1
					]
				],
				[
					'convert' => [
						'field' => 'attachment.content',
						'type' => 'string',
						'target_field' => 'content',
						'ignore_failure' => true
					]
				], [
					'remove' => [
						'field' => 'attachment.content',
						'ignore_failure' => true
					]
				], [
					'set' => [
						'field' => self::INGEST_PIPELINE_VERSION_FIELD,
						'value' => self::INGEST_PIPELINE_VERSION
					]
				]
			]
		];

		if ($this->configService->isOpenSearch()) {
			// OpenSearch forked before Elasticsearch added remove_binary to the attachment processor:
			// the base64 content is removed by a dedicated processor, before the extracted text replaces it
			unset($params['body']['processors'][0]['attachment']['remove_binary']);
			array_splice($params['body']['processors'], 1, 0, [
				[
					'remove' => [
						'field' => 'content',
						'ignore_failure' => true
					]
				]
			]);
		}

		if ($this->vectorService->isNative()) {
			// the extracted text goes through the embedding pipeline
			$params['body']['processors'][] = [
				'pipeline' => [
					'name' => VectorService::EMBEDDING_PIPELINE_ID
				]
			];
		}

		return $params;
	}

	/**
	 * Check that the pipeline has the expected structure: one processor per entry,
	 * starting with the attachment processor.
	 *
	 * @param array $pipeline pipeline definition, as returned by Elasticsearch
	 */
	public function isIngestPipelineIncompatible(array $pipeline): bool {
		$processors = $pipeline['processors'] ?? null;
		if (!is_array($processors) || $processors === []) {
			return true;
		}

		foreach ($processors as $processor) {
			if (!is_array($processor) || count($processor) !== 1) {
				return true;
			}
		}

		if ($this->configService->isOpenSearch()) {
			return !is_array($processors[0]['attachment'] ?? null)
				|| (($processors[1]['remove']['field'] ?? null) !== 'content');
		}

		return (($processors[0]['attachment']['remove_binary'] ?? false) !== true);
	}

	/**
	 * @param string $providerId
	 *
	 * @return array
	 * @throws ConfigurationException
	 */
	public function generateDeleteQuery(string $providerId): array {
		$params = [
			'index' => $this->configService->getElasticIndex()
		];

		$params['body']['query']['match'] = ['provider' => $providerId];

		return $params;
	}
}

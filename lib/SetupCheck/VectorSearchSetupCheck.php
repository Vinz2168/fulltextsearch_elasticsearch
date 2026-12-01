<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\FullTextSearch_Elasticsearch\SetupCheck;

use OCA\FullTextSearch_Elasticsearch\ConfigLexicon;
use OCA\FullTextSearch_Elasticsearch\Model\VectorType;
use OCA\FullTextSearch_Elasticsearch\Platform\ElasticSearchPlatform;
use OCA\FullTextSearch_Elasticsearch\Service\ConfigService;
use OCA\FullTextSearch_Elasticsearch\Service\EmbeddingService;
use OCA\FullTextSearch_Elasticsearch\Service\VectorService;
use OCP\IL10N;
use OCP\SetupCheck\ISetupCheck;
use OCP\SetupCheck\SetupResult;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Check the configuration of the vector search
 */
class VectorSearchSetupCheck implements ISetupCheck {
	private const RESET_COMMANDS = 'occ fulltextsearch:reset && occ fulltextsearch:index';

	public function __construct(
		private readonly IL10N $l10n,
		private readonly ConfigService $configService,
		private readonly VectorService $vectorService,
		private readonly EmbeddingService $embeddingService,
		private readonly ElasticSearchPlatform $platform,
		private readonly LoggerInterface $logger,
	) {
	}

	public function getCategory(): string {
		return 'fulltextsearch';
	}

	public function getName(): string {
		return $this->l10n->t('Vector search');
	}

	public function run(): SetupResult {
		if (!$this->vectorService->isEnabled()
			|| $this->configService->getString(ConfigLexicon::ELASTIC_HOST) === '') {
			return SetupResult::success($this->l10n->t('Vector search is disabled.'));
		}

		try {
			$this->platform->loadPlatform();

			if ($this->configService->getVectorType() === VectorType::SPARSE && !$this->vectorService->isSparse()) {
				return SetupResult::warning(
					$this->l10n->t('Sparse vectors are only available with OpenSearch in native mode, dense vectors are used instead.')
				);
			}

			if ($this->vectorService->isExternal()) {
				if (!$this->embeddingService->isConfigured()) {
					return SetupResult::error($this->l10n->t('Vector search uses an external embedding API, but its address or its model is not configured.'));
				}

				// also checks the dimension of the vectors
				$this->embeddingService->embed(['Nextcloud']);
			} else {
				if ($this->configService->getString(ConfigLexicon::NATIVE_MODEL_ID) === '') {
					return SetupResult::error($this->l10n->t('Vector search uses the native pipeline, but no model or inference endpoint is configured.'));
				}

				if ($this->platform->getEmbeddingPipelineDescription() !== $this->vectorService->getEmbeddingPipelineDescription()) {
					return SetupResult::warning(
						$this->l10n->t('The embedding pipeline is missing or outdated. It will be updated on the next run of "%s".', ['occ fulltextsearch:index'])
					);
				}
			}

			if ($this->platform->isVectorIndexOutdated()) {
				return SetupResult::warning(
					$this->l10n->t('The vector search settings changed since the creation of the index. Reset the index and index all documents again by running "%s".', [self::RESET_COMMANDS])
				);
			}

			$errors = $this->platform->countDocumentsWithEmbeddingError();
			if ($errors > 0) {
				return SetupResult::warning(
					$this->l10n->n(
						'The embeddings of %n document could not be generated, it is only searchable using full-text search. Run "%s" once the issue is fixed.',
						'The embeddings of %n documents could not be generated, they are only searchable using full-text search. Run "%s" once the issue is fixed.',
						$errors,
						['occ fulltextsearch:index \'{"force":true}\'']
					)
				);
			}
		} catch (Throwable $e) {
			$this->logger->warning('Could not check the vector search', ['exception' => $e]);

			return SetupResult::warning($this->l10n->t('Could not check the vector search: %s', [$e->getMessage()]));
		}

		return SetupResult::success(
			$this->l10n->t('Vector search is enabled (%1$s mode, %2$s).', [
				$this->vectorService->getMode()->value,
				$this->configService->getEngine()->value,
			])
		);
	}
}

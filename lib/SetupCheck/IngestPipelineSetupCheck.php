<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\FullTextSearch_Elasticsearch\SetupCheck;

use OCA\FullTextSearch_Elasticsearch\ConfigLexicon;
use OCA\FullTextSearch_Elasticsearch\Model\IngestPipelineStatus;
use OCA\FullTextSearch_Elasticsearch\Platform\ElasticSearchPlatform;
use OCA\FullTextSearch_Elasticsearch\Service\ConfigService;
use OCP\AppFramework\Services\IAppConfig;
use OCP\IL10N;
use OCP\SetupCheck\ISetupCheck;
use OCP\SetupCheck\SetupResult;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Check the ingest pipeline used to extract the content of documents.
 */
class IngestPipelineSetupCheck implements ISetupCheck {
	private const REINDEX_COMMAND = 'occ fulltextsearch:index \'{"force":true}\'';

	public function __construct(
		private readonly IL10N $l10n,
		private readonly IAppConfig $appConfig,
		private readonly ElasticSearchPlatform $platform,
		private readonly ConfigService $configService,
		private readonly LoggerInterface $logger,
	) {
	}

	public function getCategory(): string {
		return 'fulltextsearch';
	}

	public function getName(): string {
		return $this->l10n->t('Content extraction of the full-text search');
	}

	public function run(): SetupResult {
		if ($this->appConfig->getAppValueString(ConfigLexicon::ELASTIC_HOST) === '') {
			return SetupResult::success($this->l10n->t('The search engine (Elasticsearch or OpenSearch) is not configured.'));
		}

		try {
			$this->platform->loadPlatform();
			$status = $this->platform->getIngestPipelineStatus();

			if ($status === IngestPipelineStatus::CURRENT
				&& $this->appConfig->getAppValueBool(ConfigLexicon::REINDEX_REQUIRED)) {
				$count = $this->platform->countDocumentsFromOutdatedPipeline();
				if ($count === 0) {
					$this->appConfig->deleteAppValue(ConfigLexicon::REINDEX_REQUIRED);
				} else {
					return SetupResult::warning(
						$this->l10n->n(
							'%n document needs to be indexed again to be searchable by its content. Run "%s".',
							'%n documents need to be indexed again to be searchable by their content. Run "%s".',
							$count,
							[self::REINDEX_COMMAND]
						)
					);
				}
			}
		} catch (Throwable $e) {
			$this->logger->warning('Could not check the ingest pipeline of the search engine', ['exception' => $e]);

			return SetupResult::warning(
				$this->l10n->t('Could not check the ingest pipeline on %1$s: %2$s', [$this->configService->getEngineLabel(), $e->getMessage()])
			);
		}

		return match ($status) {
			IngestPipelineStatus::MISSING => SetupResult::warning(
				$this->l10n->t('The ingest pipeline is missing on %1$s, the content of documents cannot be indexed. Create it by running "%2$s".', [$this->configService->getEngineLabel(), 'occ fulltextsearch:index'])
			),
			IngestPipelineStatus::INCOMPATIBLE => SetupResult::warning(
				$this->l10n->t('The ingest pipeline on %1$s is outdated. Update it and index all documents again by running "%2$s".', [$this->configService->getEngineLabel(), self::REINDEX_COMMAND])
			),
			IngestPipelineStatus::OUTDATED => SetupResult::success(
				$this->l10n->t('The ingest pipeline on %1$s will be updated on the next run of "%2$s".', [$this->configService->getEngineLabel(), 'occ fulltextsearch:index'])
			),
			IngestPipelineStatus::CURRENT => SetupResult::success(),
		};
	}
}

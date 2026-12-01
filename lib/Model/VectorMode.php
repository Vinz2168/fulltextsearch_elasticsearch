<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\FullTextSearch_Elasticsearch\Model;

enum VectorMode: string {
	/** full-text search only */
	case DISABLED = 'disabled';

	/** embeddings are computed by Nextcloud using an external, OpenAI-compatible, embedding API */
	case EXTERNAL = 'external';

	/**
	 * embeddings are computed by the search engine itself:
	 *  - OpenSearch: ingest pipeline with text_chunking + text_embedding processors (ML Commons model)
	 *  - Elasticsearch: semantic_text field bound to an inference endpoint
	 */
	case NATIVE = 'native';
}

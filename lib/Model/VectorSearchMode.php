<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\FullTextSearch_Elasticsearch\Model;

enum VectorSearchMode: string {
	/** a document matches on its text OR on the similarity of its embeddings */
	case HYBRID = 'hybrid';

	/** only the similarity of the embeddings is used */
	case SEMANTIC = 'semantic';
}

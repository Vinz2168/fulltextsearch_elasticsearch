<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\FullTextSearch_Elasticsearch\Model;

enum SearchEngine: string {
	/** detected from the response of the root endpoint */
	case AUTO = 'auto';
	case ELASTICSEARCH = 'elasticsearch';
	case OPENSEARCH = 'opensearch';
}

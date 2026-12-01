<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\FullTextSearch_Elasticsearch\Model;

enum VectorType: string {
	/** dense embeddings (knn_vector / dense_vector), similarity of meaning */
	case DENSE = 'dense';

	/**
	 * learned sparse vectors (OpenSearch neural sparse, native mode only): weighted tokens over
	 * the vocabulary of the model, served by an inverted index. Asymmetric models (ie.
	 * opensearch-neural-sparse-encoding-asym-v1) use a different, smaller, model for the queries,
	 * inference-free models only tokenize the queries using an analyzer.
	 */
	case SPARSE = 'sparse';
}

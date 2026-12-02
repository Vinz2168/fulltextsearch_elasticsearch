/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

export interface IAdminSettingsConfig {
	elastic_host: string
	elastic_index: string
	analyzer_tokenizer: string
	search_engine: 'auto' | 'elasticsearch' | 'opensearch' | string
	vector_mode: 'disabled' | 'external' | 'native' | string
	vector_search_mode: 'hybrid' | 'semantic' | string
	vector_dimension: number
	vector_k: number
	vector_boost: number
	vector_min_similarity: number
	vector_chunk_size: number
	vector_chunk_overlap: number
	vector_max_chunks: number
	native_model_id: string
	vector_type: 'dense' | 'sparse' | string
	native_query_model_id: string
	native_query_analyzer: string
	vector_sparse_min_score: number
	embedding_api_url: string
	/** masked (********) when a key is stored */
	embedding_api_key: string
	embedding_model: string
}

/**
 * Detail payload of the `fulltextsearch:settings-admin-updated` window event, broadcast by the
 * main fulltextsearch app's admin settings page. See its src/constants.ts for the full contract.
 */
export interface ISettingsUpdatedEventDetail {
	platform: string
	providers: string[]
}

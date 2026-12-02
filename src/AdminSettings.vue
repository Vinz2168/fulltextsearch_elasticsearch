<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<template>
	<div v-show="visible">
		<NcSettingsSection
			:name="t('fulltextsearch_elasticsearch', 'Elasticsearch / OpenSearch')">
			<NcFormBox>
				<NcSelect
					v-model="searchEngine"
					:inputLabel="t('fulltextsearch_elasticsearch', 'Search engine')"
					:options="searchEngineOptions"
					:clearable="false"
					@update:modelValue="saveSettings" />

				<NcTextField
					v-model="config.elastic_host"
					:label="t('fulltextsearch_elasticsearch', 'Address of the Servlet')"
					:helperText="t('fulltextsearch_elasticsearch', 'Include your credential in case authentication is required.')"
					placeholder="http://username:password@localhost:9200/"
					@blur="saveSettings" />

				<NcTextField
					v-model="config.elastic_index"
					:label="t('fulltextsearch_elasticsearch', 'Index')"
					:helperText="t('fulltextsearch_elasticsearch', 'Name of your index.')"
					placeholder="my_index"
					@blur="saveSettings" />

				<NcTextField
					v-model="config.analyzer_tokenizer"
					:label="t('fulltextsearch_elasticsearch', '[Advanced] Analyzer tokenizer')"
					:helperText="t('fulltextsearch_elasticsearch', 'Some language might need a specific tokenizer.')"
					@blur="saveSettings" />
			</NcFormBox>
		</NcSettingsSection>

		<NcSettingsSection
			:name="t('fulltextsearch_elasticsearch', 'Vector search')"
			:description="t('fulltextsearch_elasticsearch', 'Find documents by meaning, using embeddings. Changing these settings requires to reset the index and to index all documents again (occ fulltextsearch:reset, then occ fulltextsearch:index).')">
			<NcFormBox>
				<NcSelect
					v-model="vectorMode"
					:inputLabel="t('fulltextsearch_elasticsearch', 'Embeddings')"
					:options="vectorModeOptions"
					:clearable="false"
					@update:modelValue="saveSettings" />

				<template v-if="config.vector_mode !== 'disabled'">
					<NcSelect
						v-model="vectorSearchMode"
						:inputLabel="t('fulltextsearch_elasticsearch', 'Search mode')"
						:options="vectorSearchModeOptions"
						:clearable="false"
						@update:modelValue="saveSettings" />

					<template v-if="config.vector_mode === 'external'">
						<NcTextField
							v-model="config.embedding_api_url"
							:label="t('fulltextsearch_elasticsearch', 'Embedding API address')"
							:helperText="t('fulltextsearch_elasticsearch', 'Base address of an OpenAI-compatible API (OpenAI, Ollama, LocalAI, vLLM, LiteLLM…). /embeddings is appended.')"
							placeholder="http://localhost:11434/v1"
							@blur="saveSettings" />

						<NcPasswordField
							v-model="config.embedding_api_key"
							:label="t('fulltextsearch_elasticsearch', 'API key')"
							:helperText="t('fulltextsearch_elasticsearch', 'Leave empty if the API does not require authentication.')"
							@blur="saveSettings" />

						<NcTextField
							v-model="config.embedding_model"
							:label="t('fulltextsearch_elasticsearch', 'Embedding model')"
							placeholder="nomic-embed-text"
							@blur="saveSettings" />
					</template>

					<NcSelect
						v-if="config.vector_mode === 'native' && config.search_engine !== 'elasticsearch'"
						v-model="vectorType"
						:inputLabel="t('fulltextsearch_elasticsearch', 'Vector type (OpenSearch)')"
						:options="vectorTypeOptions"
						:clearable="false"
						@update:modelValue="saveSettings" />

					<NcTextField
						v-if="config.vector_mode === 'native'"
						v-model="config.native_model_id"
						:label="t('fulltextsearch_elasticsearch', 'Model ID / inference endpoint')"
						:helperText="t('fulltextsearch_elasticsearch', 'OpenSearch: ID of a deployed ML Commons model, used to encode the documents. Elasticsearch: ID of an inference endpoint (semantic_text).')"
						@blur="saveSettings" />

					<NcTextField
						v-if="config.vector_mode === 'native' && config.search_engine !== 'elasticsearch'"
						v-model="config.native_query_model_id"
						:label="t('fulltextsearch_elasticsearch', '[Asymmetric models] Query model ID')"
						:helperText="t('fulltextsearch_elasticsearch', 'ML Commons model encoding the search queries, if different from the document model (ie. the query encoder of opensearch-neural-sparse-encoding-asym-v1).')"
						@blur="saveSettings" />

					<NcTextField
						v-if="isSparse"
						v-model="config.native_query_analyzer"
						:label="t('fulltextsearch_elasticsearch', '[Inference-free models] Query analyzer')"
						:helperText="t('fulltextsearch_elasticsearch', 'Tokenize the queries with an analyzer instead of a model (ie. bert-uncased for the opensearch-neural-sparse-encoding-doc models).')"
						@blur="saveSettings" />

					<NcInputField
						v-if="showDimension"
						v-model="config.vector_dimension"
						type="number"
						min="1"
						:label="t('fulltextsearch_elasticsearch', 'Vector dimension')"
						:helperText="t('fulltextsearch_elasticsearch', 'Must match the output of the model (ie. 384, 768, 1024, 1536).')"
						@blur="saveSettings" />

					<NcInputField
						v-if="!isSparse"
						v-model="config.vector_k"
						type="number"
						min="1"
						:label="t('fulltextsearch_elasticsearch', '[Advanced] Nearest neighbours (k)')"
						@blur="saveSettings" />

					<NcInputField
						v-if="!isSparse && (config.vector_mode === 'external' || config.search_engine !== 'elasticsearch')"
						v-model="config.vector_min_similarity"
						type="number"
						min="0"
						max="1"
						step="0.05"
						:label="t('fulltextsearch_elasticsearch', 'Minimum similarity')"
						:helperText="t('fulltextsearch_elasticsearch', 'Between 0 and 1. Documents less similar to the search are ignored. With 0, the nearest documents are always returned, even when unrelated. The right value depends on the model (often between 0.3 and 0.7).')"
						@blur="saveSettings" />

					<NcInputField
						v-if="isSparse"
						v-model="config.vector_sparse_min_score"
						type="number"
						min="0"
						step="0.05"
						:label="t('fulltextsearch_elasticsearch', 'Minimum score (sparse)')"
						:helperText="t('fulltextsearch_elasticsearch', 'Documents sharing only marginal tokens with the search are ignored. 0 returns every document with at least one token in common.')"
						@blur="saveSettings" />

					<NcInputField
						v-if="config.vector_search_mode === 'hybrid'"
						v-model="config.vector_boost"
						type="number"
						min="0"
						step="0.1"
						:label="t('fulltextsearch_elasticsearch', '[Advanced] Weight of the vector search')"
						:helperText="t('fulltextsearch_elasticsearch', 'Increase it if documents matching by meaning should rank higher than documents matching the words.')"
						@blur="saveSettings" />

					<NcInputField
						v-if="showChunking"
						v-model="config.vector_chunk_size"
						type="number"
						min="1"
						:label="t('fulltextsearch_elasticsearch', '[Advanced] Chunk size (words)')"
						@blur="saveSettings" />

					<NcInputField
						v-if="showChunking"
						v-model="config.vector_chunk_overlap"
						type="number"
						min="0"
						:label="t('fulltextsearch_elasticsearch', '[Advanced] Chunk overlap (words)')"
						@blur="saveSettings" />
				</template>
			</NcFormBox>
		</NcSettingsSection>
	</div>
</template>

<script setup lang="ts">
import type { IAdminSettingsConfig, ISettingsUpdatedEventDetail } from './types.d.ts'

import axios from '@nextcloud/axios'
import { loadState } from '@nextcloud/initial-state'
import { t } from '@nextcloud/l10n'
import { generateUrl } from '@nextcloud/router'
import { computed, onBeforeUnmount, onMounted, ref } from 'vue'
import NcFormBox from '@nextcloud/vue/components/NcFormBox'
import NcInputField from '@nextcloud/vue/components/NcInputField'
import NcPasswordField from '@nextcloud/vue/components/NcPasswordField'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import NcSettingsSection from '@nextcloud/vue/components/NcSettingsSection'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import { ELASTICSEARCH_PLATFORM_ID, SETTINGS_UPDATED_EVENT } from './constants.ts'
import { logger } from './logger.ts'

interface IOption {
	id: string
	label: string
}

const config = ref(loadState<IAdminSettingsConfig>('fulltextsearch_elasticsearch', 'adminConfig'))
const visible = ref(window.OCA?.FullTextSearch?.settings?.platform === ELASTICSEARCH_PLATFORM_ID)

const searchEngineOptions: IOption[] = [
	{ id: 'auto', label: t('fulltextsearch_elasticsearch', 'Detect automatically') },
	{ id: 'elasticsearch', label: 'Elasticsearch' },
	{ id: 'opensearch', label: 'OpenSearch' },
]

const vectorModeOptions: IOption[] = [
	{ id: 'disabled', label: t('fulltextsearch_elasticsearch', 'Disabled (full-text search only)') },
	{ id: 'external', label: t('fulltextsearch_elasticsearch', 'External embedding API') },
	{ id: 'native', label: t('fulltextsearch_elasticsearch', 'Native pipeline of the search engine') },
]

const vectorTypeOptions: IOption[] = [
	{ id: 'dense', label: t('fulltextsearch_elasticsearch', 'Dense (embeddings)') },
	{ id: 'sparse', label: t('fulltextsearch_elasticsearch', 'Sparse (neural sparse, weighted tokens)') },
]

const vectorSearchModeOptions: IOption[] = [
	{ id: 'hybrid', label: t('fulltextsearch_elasticsearch', 'Hybrid (full-text + vector)') },
	{ id: 'semantic', label: t('fulltextsearch_elasticsearch', 'Vector only') },
]

/**
 * Two-way binding between a string setting and an NcSelect option.
 *
 * @param key setting
 * @param options available options
 */
function optionModel(key: 'search_engine' | 'vector_mode' | 'vector_search_mode' | 'vector_type', options: IOption[]) {
	return computed<IOption>({
		get: () => options.find((option) => option.id === config.value[key]) ?? options[0]!,
		set: (option: IOption | null) => {
			if (option) {
				config.value[key] = option.id
			}
		},
	})
}

const searchEngine = optionModel('search_engine', searchEngineOptions)
const vectorMode = optionModel('vector_mode', vectorModeOptions)
const vectorSearchMode = optionModel('vector_search_mode', vectorSearchModeOptions)
const vectorType = optionModel('vector_type', vectorTypeOptions)

/** OpenSearch neural sparse: no dimension, no minimum similarity (dot product of weighted tokens) */
const isSparse = computed(() => config.value.vector_mode === 'native' && config.value.search_engine !== 'elasticsearch' && config.value.vector_type === 'sparse')

/** the dimension is not needed for Elasticsearch semantic_text fields */
const showDimension = computed(() => !isSparse.value && (config.value.vector_mode === 'external' || config.value.search_engine !== 'elasticsearch'))
/** chunking is done by Nextcloud (external) or by the OpenSearch text_chunking processor */
const showChunking = computed(() => config.value.vector_mode === 'external' || config.value.search_engine !== 'elasticsearch')

/**
 * Show or hide this section based on the platform selected on the main fulltextsearch app's admin
 * settings page.
 *
 * @param detail Event detail, or the value of window.OCA.FullTextSearch.settings.
 */
function onSettingsUpdated(detail: ISettingsUpdatedEventDetail): void {
	visible.value = detail.platform === ELASTICSEARCH_PLATFORM_ID
}

/**
 * @param event The fulltextsearch:settings-admin-updated CustomEvent.
 */
function handleSettingsUpdatedEvent(event: Event): void {
	onSettingsUpdated((event as CustomEvent<ISettingsUpdatedEventDetail>).detail)
}

onMounted(() => {
	window.addEventListener(SETTINGS_UPDATED_EVENT, handleSettingsUpdatedEvent)
})

onBeforeUnmount(() => {
	window.removeEventListener(SETTINGS_UPDATED_EVENT, handleSettingsUpdatedEvent)
})

/**
 * Persist the settings on the backend and refresh local state from the response.
 */
async function saveSettings(): Promise<void> {
	try {
		const { data } = await axios.post<IAdminSettingsConfig>(generateUrl('/apps/fulltextsearch_elasticsearch/admin/settings'), {
			data: {
				elastic_host: config.value.elastic_host,
				elastic_index: config.value.elastic_index,
				analyzer_tokenizer: config.value.analyzer_tokenizer,
				search_engine: config.value.search_engine,
				vector_mode: config.value.vector_mode,
				vector_search_mode: config.value.vector_search_mode,
				vector_dimension: Number(config.value.vector_dimension),
				vector_k: Number(config.value.vector_k),
				vector_boost: Number(config.value.vector_boost),
				vector_min_similarity: Number(config.value.vector_min_similarity),
				vector_chunk_size: Number(config.value.vector_chunk_size),
				vector_chunk_overlap: Number(config.value.vector_chunk_overlap),
				native_model_id: config.value.native_model_id,
				vector_type: config.value.vector_type,
				native_query_model_id: config.value.native_query_model_id,
				native_query_analyzer: config.value.native_query_analyzer,
				vector_sparse_min_score: Number(config.value.vector_sparse_min_score),
				embedding_api_url: config.value.embedding_api_url,
				embedding_api_key: config.value.embedding_api_key,
				embedding_model: config.value.embedding_model,
			},
		})
		config.value = data
	} catch (error) {
		logger.error('Failed to save Elasticsearch settings', { error })
	}
}
</script>

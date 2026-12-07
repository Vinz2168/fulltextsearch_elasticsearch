<!--
  - SPDX-FileCopyrightText: 2017 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
# Full text search - Elasticsearch

[![REUSE status](https://api.reuse.software/badge/github.com/nextcloud/fulltextsearch_elasticsearch)](https://api.reuse.software/info/github.com/nextcloud/fulltextsearch_elasticsearch)
[![Scrutinizer Code Quality](https://scrutinizer-ci.com/g/nextcloud/fulltextsearch_elasticsearch/badges/quality-score.png?b=master)](https://scrutinizer-ci.com/g/nextcloud/fulltextsearch_elasticsearch/?branch=master)

_Full text search - Elasticsearch_ is an extension to the _Full text search_ framework

It allows you to index your content into an Elasticsearch platform.

## Compatibility

- Elasticsearch 8 and 9 (8.12 or newer for vector search, 8.15 or newer for native vector search)
- OpenSearch 2.x and 3.x (2.13 or newer for native vector search; tested with 2.19 and 3.10), with the `ingest-attachment` plugin installed

The search engine is detected automatically (`search_engine` = `auto`), it can also be forced to
`elasticsearch` or `opensearch`.


## Vector search

Besides full-text search, documents can be found by meaning, using embeddings: a search for
_automobile_ finds documents about a _car_. Vector search respects the same access rules as
full-text search.

| Setting (occ / admin page) | Values |
|---|---|
| `vector_mode` | `disabled` (default), `external`, `native` |
| `vector_search_mode` | `hybrid` (full-text OR vector, default), `semantic` (vector only) |
| `vector_dimension` | dimension of the vectors produced by the model (not needed for Elasticsearch native) |
| `vector_min_similarity` | 0–1, documents less similar are ignored. 0 = always return the `vector_k` nearest documents |
| `vector_k`, `vector_boost` | number of neighbours, weight of the vector part in hybrid mode |
| `vector_chunk_size`, `vector_chunk_overlap` | documents are split in chunks of words, each chunk is embedded |

### External embedding API

Nextcloud splits the content in chunks and gets their embeddings from any OpenAI-compatible
`/embeddings` endpoint (OpenAI, Ollama, LocalAI, vLLM, LiteLLM, …). For files, the text extracted by
the attachment pipeline is read back from the index and the embeddings are added to the document.

```bash
occ fulltextsearch_elasticsearch:configure '{"vector_mode":"external","embedding_api_url":"http://localhost:11434/v1","embedding_model":"nomic-embed-text","vector_dimension":768}'
```

`embedding_api_key` is stored as a sensitive value.

### Native pipeline

The search engine generates the embeddings itself, nothing is sent from Nextcloud to an embedding API.

- **OpenSearch**: deploy a model with ML Commons (local or remote connector), then set its id. The
  app creates an ingest pipeline (`text_chunking` + `text_embedding` processors) and searches using
  the `neural` query (requires the `neural-search` and `k-NN` plugins, included in the default distribution).
- **Elasticsearch** (8.15+): create an inference endpoint, then set its id. The content is copied in a
  `semantic_text` field, Elasticsearch takes care of chunking and embeddings.

```bash
occ fulltextsearch_elasticsearch:configure '{"vector_mode":"native","native_model_id":"<model id or inference id>","vector_dimension":768}'
```

### OpenSearch neural sparse (asymmetric and inference-free models)

With OpenSearch, the native mode also supports learned sparse models (`"vector_type":"sparse"`):
each chunk is encoded as weighted tokens (with expansion, ie. _automobile_ also gives _car_,
_vehicle_) by the `sparse_encoding` processor, and searched using the `neural_sparse` query.

- **Asymmetric models**, like
  [opensearch-neural-sparse-encoding-asym-v1](https://huggingface.co/opensearch-project/opensearch-neural-sparse-encoding-asym-v1):
  deploy the document encoder and the query encoder as two ML Commons models; the documents are
  encoded by `native_model_id`, the queries by `native_query_model_id`.
- **Inference-free models** (`opensearch-neural-sparse-encoding-doc-*`): the queries are only
  tokenized, set `native_query_analyzer` (ie. `bert-uncased`) instead of a query model.

```bash
occ fulltextsearch_elasticsearch:configure '{"vector_mode":"native","vector_type":"sparse","native_model_id":"<document model id>","native_query_model_id":"<query model id>"}'
```

`native_query_model_id` also works with asymmetric dense models. The score of sparse vectors is a
dot product, `vector_min_similarity` does not apply to them: `vector_sparse_min_score` (default 0.1)
ignores the documents sharing only marginal tokens with the search.

If the model is unavailable at search time, the search falls back to full-text search.

### Multilingual search

The sparse models and the highlighter above are trained on English. For other languages use a
multilingual dense model, for example
[multilingual-e5-base](https://huggingface.co/intfloat/multilingual-e5-base) as document and query
model (`vector_type` `dense`, `vector_dimension` 768): searches also find documents written in
another language. See [docs/model-servers](docs/model-servers/README.md#multilingual-search-multilingual-e5)
for a reference server, which also offers multilingual sentence highlighting.

### Excerpts of vector matches (OpenSearch, native mode)

Documents found by meaning show the best matching chunk as excerpt. To show the relevant
sentences instead of the beginning of the chunk:

- use smaller chunks (`vector_chunk_size` 100, `vector_chunk_overlap` 20): more precise excerpts,
  but about 3 times more chunks to encode;
- or set `native_highlight_model_id` to a sentence highlighting model deployed in ML Commons
  ([opensearch-semantic-highlighter-v1](https://huggingface.co/opensearch-project/opensearch-semantic-highlighter-v1)),
  called with `{"question", "context"}` and returning `{"highlights": [{"start", "end"}]}`. This
  model is trained on questions: it works well with searches like _"Is there a session about blood
  pressure?"_, but usually selects no sentence for keyword searches, the excerpt is then the
  beginning of the chunk.

### Applying the settings

Changing the vector settings changes the structure of the index (the admin overview shows a warning):

```bash
occ fulltextsearch:reset
occ fulltextsearch:index
```

If an embedding cannot be generated (model or API unavailable), the document is still indexed and
searchable using full-text search; the error is stored in the `embedding_error` field and reported in
the admin overview. Run `occ fulltextsearch:index '{"force":true}'` once the issue is fixed.


### Documentation

[Can be found on the Wiki](https://github.com/nextcloud/fulltextsearch_elasticsearch/wiki)


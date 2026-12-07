<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
# Model servers (reference implementation)

Small HTTP servers exposing the models used with OpenSearch native vector search as
**ML Commons remote models**. They are the ones used to test the app; for production,
run them behind a process manager, on a GPU if possible, or deploy the models in ML Commons directly.

Requirements: Python 3.10+, `torch`, `transformers>=5.22.1`, `huggingface_hub`.

| Server | Model | Endpoints | Output |
|---|---|---|---|
| `sparse_encoder_server.py` | [opensearch-neural-sparse-encoding-asym-v1](https://huggingface.co/opensearch-project/opensearch-neural-sparse-encoding-asym-v1) | `POST /doc`, `POST /query` with `{"input": [texts]}` | `{"response": [{"token": weight}]}` |
| `highlighter_server.py` | [opensearch-semantic-highlighter-v1](https://huggingface.co/opensearch-project/opensearch-semantic-highlighter-v1) + `bert-base-uncased` tokenizer | `POST /highlight` with `{"question", "context"}` | `{"highlights": [{"start", "end"}]}` |
| `e5_server.py` | [multilingual-e5-base](https://huggingface.co/intfloat/multilingual-e5-base) (or `-small`, `-large`) | `POST /doc`, `POST /query` with `{"input": [texts]}`; `POST /highlight` with `{"question", "context"}` | `[[floats]]`; `{"highlights": [{"start", "end"}]}` |

```bash
huggingface-cli download opensearch-project/opensearch-neural-sparse-encoding-asym-v1 --local-dir asym-v1
huggingface-cli download opensearch-project/opensearch-semantic-highlighter-v1 --local-dir highlighter
huggingface-cli download bert-base-uncased --include "*.json" "*.txt" --local-dir bert-base-uncased

python sparse_encoder_server.py check asym-v1     # prints score 18.19, as in the model card
python sparse_encoder_server.py 8100 asym-v1
python highlighter_server.py 8101 highlighter bert-base-uncased
```

## Multilingual search (multilingual-e5)

The models above are trained on English. For documents in other languages, `e5_server.py` serves
[multilingual-e5-base](https://huggingface.co/intfloat/multilingual-e5-base) (about 100 languages,
768 dimensions) as a dense asymmetric model: documents are encoded with the `passage: ` prefix
(`/doc`), searches with the `query: ` prefix (`/query`). A search in one language also finds
documents written in another one.

`/highlight` has the API of opensearch-semantic-highlighter-v1 and works in any language: it returns
the sentences of the chunk most similar to the search (`HL_MIN`, default 0.78). Sentence embeddings
are cached, highlighting costs almost nothing once the excerpts have been computed once.

```bash
huggingface-cli download intfloat/multilingual-e5-base --include "*.json" "*.model" "model.safetensors" --local-dir multilingual-e5-base

python e5_server.py check multilingual-e5-base    # the seafood sentence wins, for the Italian and the English question
python e5_server.py 8102 multilingual-e5-base
```

Connectors (`credential` is required by ML Commons, `trusted_connector_endpoints_regex` must allow the URLs):

| Model | URL | `request_body` | `pre_process_function` | `post_process_function` |
|---|---|---|---|---|
| document | `http://<host>:8102/doc` | `{ "input": ${parameters.input} }` | `connector.pre_process.default.embedding` | `connector.post_process.default.embedding` |
| query | `http://<host>:8102/query` | `{ "input": ${parameters.input} }` | `connector.pre_process.default.embedding` | `connector.post_process.default.embedding` |
| highlighter | `http://<host>:8102/highlight` | `${parameters.inputs}` | | |

```bash
occ fulltextsearch_elasticsearch:configure '{"vector_mode":"native","vector_type":"dense","vector_dimension":768,
  "native_model_id":"<document model>","native_query_model_id":"<query model>",
  "native_highlight_model_id":"<highlighter model>","vector_min_similarity":0.76}'
occ fulltextsearch:reset && occ fulltextsearch:index
```

The cosine similarities of e5 are close to each other (about 0.82 for a relevant passage, 0.75 for
an unrelated one): with `vector_min_similarity` 0 every search returns the `vector_k` nearest
documents. 0.76 gave the best results on a small English and Italian test set.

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

```bash
huggingface-cli download opensearch-project/opensearch-neural-sparse-encoding-asym-v1 --local-dir asym-v1
huggingface-cli download opensearch-project/opensearch-semantic-highlighter-v1 --local-dir highlighter
huggingface-cli download bert-base-uncased --include "*.json" "*.txt" --local-dir bert-base-uncased

python sparse_encoder_server.py check asym-v1     # prints score 18.19, as in the model card
python sparse_encoder_server.py 8100 asym-v1
python highlighter_server.py 8101 highlighter bert-base-uncased
```

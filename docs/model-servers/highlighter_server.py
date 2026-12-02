# SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
# SPDX-License-Identifier: AGPL-3.0-or-later
"""Serves opensearch-semantic-highlighter-v1 for OpenSearch ML Commons (remote model).
Usage: python highlighter_server.py <port> <model directory> <bert-base-uncased tokenizer directory>
POST /highlight {"inputs": {"question": str, "context": str}}
  -> {"highlights": [{"start": int, "end": int}]}  (character offsets of the relevant sentences in context)
Model code adapted from the model card (single example, no stride)."""
import json, re, sys, torch
import torch.nn as nn
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from transformers import AutoTokenizer, BertModel, BertPreTrainedModel

class BertTaggerForSentenceExtractionWithBackoff(BertPreTrainedModel):
    def __init__(self, config):
        super().__init__(config)
        self.bert = BertModel(config)
        self.dropout = nn.Dropout(config.hidden_dropout_prob)
        self.classifier = nn.Linear(config.hidden_size, config.num_labels)
        self.post_init()

    def forward(self, input_ids, attention_mask, token_type_ids, sentence_ids, threshold=0.5, alpha=0.05):
        seq = self.bert(input_ids, attention_mask=attention_mask, token_type_ids=token_type_ids)[0]
        ids = sentence_ids[0]
        n_sent = int(ids.max()) + 1
        agg = torch.stack([seq[0, ids == j].mean(dim=0) for j in range(n_sent)])
        probs = torch.softmax(self.classifier(agg), dim=-1)[:, 1]
        hits = (probs >= threshold).int()
        if hits.sum() == 0 and probs.max().item() >= alpha:
            hits[probs.argmax()] = 1
        return [int(i) for i in torch.where(hits == 1)[0]], probs.tolist()

def split_sentences(text):
    """(start, end) of each sentence: split after . ! ? or on new lines."""
    spans, start = [], 0
    for m in re.finditer(r"[.!?]+(?=\s)|\n+", text):
        end = m.end()
        if text[start:end].strip():
            spans.append((start, end))
        start = end
    if text[start:].strip():
        spans.append((start, len(text)))
    return spans

tok = AutoTokenizer.from_pretrained(sys.argv[3])
model = BertTaggerForSentenceExtractionWithBackoff.from_pretrained(sys.argv[2]).eval()

def highlight(question, context):
    spans = split_sentences(context)
    words, word_sent = [], []
    for sid, (s, e) in enumerate(spans):
        for w in context[s:e].split():
            words.append(w); word_sent.append(sid)
    if not words:
        return []
    enc = tok([question.split()], [words], is_split_into_words=True, truncation="only_second", max_length=510, return_tensors="pt")
    seq_ids, word_ids = enc.sequence_ids(0), enc.word_ids(0)
    sent_ids = [word_sent[w] if (s == 1 and w is not None) else -100 for s, w in zip(seq_ids, word_ids)]
    with torch.no_grad():
        picked, _ = model(enc["input_ids"], enc["attention_mask"], enc["token_type_ids"], torch.tensor([sent_ids]))
    return [{"start": spans[i][0], "end": spans[i][1]} for i in picked if i < len(spans)]

class H(BaseHTTPRequestHandler):
    def do_POST(self):
        body = json.loads(self.rfile.read(int(self.headers["Content-Length"])))
        inp = body.get("inputs", body)
        data = json.dumps({"highlights": highlight(inp["question"], inp["context"])}).encode()
        self.send_response(200); self.send_header("Content-Type", "application/json")
        self.send_header("Content-Length", str(len(data))); self.end_headers(); self.wfile.write(data)
    def log_message(self, *a):
        pass

if __name__ == "__main__":
    ThreadingHTTPServer(("0.0.0.0", int(sys.argv[1])), H).serve_forever()

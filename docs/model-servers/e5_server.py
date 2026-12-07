# SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
# SPDX-License-Identifier: AGPL-3.0-or-later
"""Dense embedding server for intfloat/multilingual-e5-* as an ML Commons remote model.

POST /doc       {"input": [texts]} -> [[floats]]   (texts prefixed with "passage: ")
POST /query     {"input": [texts]} -> [[floats]]   (texts prefixed with "query: ")
POST /highlight {"question", "context"} -> {"highlights": [{"start", "end"}]}
                multilingual sentence highlighting, same API as opensearch-semantic-highlighter-v1:
                the sentences of the context most similar to the question (cosine >= HL_MIN, default
                0.78, and within HL_DELTA, default 0.02, of the best one; at most HL_MAX, default 2).
                Sentence embeddings are kept in an LRU cache of HL_CACHE entries (default 20000).

Mean pooling over the last hidden state, L2 normalized (as in the model card).
Usage: python e5_server.py <port> <model dir>
       python e5_server.py check <model dir>
"""
import json
import os
import re
import sys
import threading
from collections import OrderedDict
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer

import torch
import torch.nn.functional as F
from transformers import AutoModel, AutoTokenizer

PREFIX = {"/doc": "passage: ", "/query": "query: "}
LOCK = threading.Lock()


def load(path):
    tok = AutoTokenizer.from_pretrained(path)
    model = AutoModel.from_pretrained(path).eval()
    torch.set_num_threads(max(1, torch.get_num_threads()))
    return tok, model


def embed(tok, model, texts, prefix):
    batch = tok([prefix + t for t in texts], max_length=512, padding=True, truncation=True,
                return_tensors="pt")
    with LOCK, torch.inference_mode():
        out = model(**batch).last_hidden_state
    mask = batch["attention_mask"].unsqueeze(-1).to(out.dtype)
    pooled = (out * mask).sum(1) / mask.sum(1)
    return F.normalize(pooled, p=2, dim=1).tolist()


HL_MIN = float(os.environ.get("HL_MIN", "0.78"))
HL_DELTA = float(os.environ.get("HL_DELTA", "0.02"))
HL_MAX = int(os.environ.get("HL_MAX", "2"))
# end of a sentence: . ! ? … followed by spaces, or a line break
SENTENCE_END = re.compile(r"(?<=[.!?…])\s+|\n+")


def sentences(text):
    """(start, end) offsets, in characters, of the sentences of text"""
    spans, pos = [], 0
    for m in SENTENCE_END.finditer(text):
        if text[pos:m.start()].strip():
            spans.append((pos, m.start()))
        pos = m.end()
    if text[pos:].strip():
        spans.append((pos, len(text.rstrip())))
    return spans


CACHE_SIZE = int(os.environ.get("HL_CACHE", "20000"))  # ~3 KB per sentence
_cache = OrderedDict()
_cache_lock = threading.Lock()


def embed_cached(tok, model, texts, prefix):
    """embeddings of texts, as tensors, computing only those not in the LRU cache (one batch)"""
    keys = [prefix + t for t in texts]
    with _cache_lock:
        missing = list(dict.fromkeys(k for k in keys if k not in _cache))
    if missing:
        vecs = embed(tok, model, [k[len(prefix):] for k in missing], prefix)
        with _cache_lock:
            for k, v in zip(missing, vecs):
                _cache[k] = torch.tensor(v)
            while len(_cache) > CACHE_SIZE:
                _cache.popitem(last=False)
    with _cache_lock:
        for k in keys:
            if k in _cache:
                _cache.move_to_end(k)
        return [_cache.get(k) for k in keys]


def highlight(tok, model, question, context):
    spans = sentences(context)
    if not spans or not question.strip():
        return [], []
    q = embed_cached(tok, model, [question], "query: ")[0]
    vecs = embed_cached(tok, model, [context[s:e] for s, e in spans], "passage: ")
    scores = [float(torch.dot(q, v)) for v in vecs]
    best = max(scores)
    if best < HL_MIN or len(spans) == 1:
        return [], scores
    chosen = sorted(range(len(spans)), key=lambda i: -scores[i])[:HL_MAX]
    chosen = sorted(i for i in chosen if scores[i] >= best - HL_DELTA)
    return [{"start": spans[i][0], "end": spans[i][1]} for i in chosen], scores


def main():
    if sys.argv[1] == "check-highlight":
        tok, model = load(sys.argv[2])
        for question, context in json.load(sys.stdin):
            hl, scores = highlight(tok, model, question, context)
            print(repr(question), [round(s, 3) for s in scores], "->",
                  [context[h["start"]:h["end"]][:70] for h in hl])
        return
    if sys.argv[1] == "check":
        tok, model = load(sys.argv[2])
        q = embed(tok, model, ["dove posso mangiare pesce?", "where can I eat fish?"], "query: ")
        d = embed(tok, model, ["Ristorante di frutti di mare vicino al porto.",
                               "Rinnovo del contratto di affitto dell'appartamento."], "passage: ")
        for i, qq in enumerate(("it", "en")):
            print(qq, [round(sum(a * b for a, b in zip(q[i], dd)), 4) for dd in d])
        print("dimension", len(q[0]))
        return

    tok, model = load(sys.argv[2])

    class H(BaseHTTPRequestHandler):
        def do_POST(self):
            if self.path != "/highlight" and self.path not in PREFIX:
                self.send_error(404)
                return
            body = json.loads(self.rfile.read(int(self.headers["Content-Length"])))
            if self.path == "/highlight":
                hl, _ = highlight(tok, model, body.get("question", ""), body.get("context", ""))
                result = {"highlights": hl}
            else:
                texts = body["input"]
                if isinstance(texts, str):
                    texts = [texts]
                result = embed(tok, model, texts, PREFIX[self.path])
            data = json.dumps(result).encode()
            self.send_response(200)
            self.send_header("Content-Type", "application/json")
            self.send_header("Content-Length", str(len(data)))
            self.end_headers()
            self.wfile.write(data)

        def log_message(self, *args):
            pass

    print("e5 server ready on", sys.argv[1], flush=True)
    ThreadingHTTPServer(("0.0.0.0", int(sys.argv[1])), H).serve_forever()


if __name__ == "__main__":
    main()

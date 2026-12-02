# SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
# SPDX-License-Identifier: AGPL-3.0-or-later
"""Serves the two towers of opensearch-neural-sparse-encoding-asym-v1 for OpenSearch ML Commons remote models.
Usage: python sparse_encoder_server.py <port> <model directory>   (or: check <model directory>)
POST /doc and /query with {"input": [texts]} -> {"response": [{"token": weight, ...}, ...]} (neural-search sparse format).
Encoding code taken from the model card."""
import json, sys, torch
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from transformers import AutoModelForMaskedLM, AutoTokenizer

local = sys.argv[2]
torch.set_num_threads(4)
tokenizer = AutoTokenizer.from_pretrained(f"{local}/query_0_MLMTransformer")
models = {
    "/query": (AutoModelForMaskedLM.from_pretrained(f"{local}/query_0_MLMTransformer").eval(), 256),
    "/doc": (AutoModelForMaskedLM.from_pretrained(local).eval(), 512),
}
id2token = {i: t for t, i in tokenizer.get_vocab().items()}

def encode(model, texts, max_length):
    feat = tokenizer(texts, return_tensors="pt", truncation=True, max_length=max_length, padding=True)
    feat.pop("token_type_ids", None)
    with torch.no_grad():
        logits = model(**feat).logits
    return (torch.log1p(torch.relu(logits)) * feat["attention_mask"].unsqueeze(-1)).max(dim=1).values

def to_tokens(vec):
    idx = torch.nonzero(vec > 0).squeeze(-1).tolist()
    weights = {id2token[i]: round(float(vec[i]), 4) for i in idx}
    return {t: w for t, w in weights.items() if w > 0}  # neural-search rejects weights <= 0

class H(BaseHTTPRequestHandler):
    def do_POST(self):
        model, max_length = models[self.path]
        body = json.loads(self.rfile.read(int(self.headers["Content-Length"])))
        texts = body["input"] if isinstance(body["input"], list) else [body["input"]]
        vecs = encode(model, texts, max_length)
        data = json.dumps({"response": [to_tokens(v) for v in vecs]}).encode()
        self.send_response(200)
        self.send_header("Content-Type", "application/json")
        self.send_header("Content-Length", str(len(data)))
        self.end_headers()
        self.wfile.write(data)
        sys.stderr.write(f"{self.path} {len(texts)} texts\n")
    def log_message(self, *a):
        pass

if __name__ == "__main__":
    if sys.argv[1] == "check":
        q = encode(models["/query"][0], ["What's the weather in New York now?"], 256)
        d = encode(models["/doc"][0], ["Currently New York is rainy."], 512)
        print("score", round((q * d).sum().item(), 2))
        top = sorted(to_tokens(q[0]).items(), key=lambda x: -x[1])[:8]
        print("query tokens", top)
    else:
        ThreadingHTTPServer(("0.0.0.0", int(sys.argv[1])), H).serve_forever()

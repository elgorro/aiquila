#!/usr/bin/env python3
# SPDX-License-Identifier: AGPL-3.0-or-later
"""A canned OpenAI-compatible endpoint for the upgrade test and the frontend E2E suite.

The app's "local" provider speaks /v1/models and /v1/chat/completions (plain
and SSE). This answers both with a fixed reply and fixed token usage, so a chat
and a Coworker run work, and write usage rows, without a real model. Anything
else is a 404, which the provider's backend detection treats as "plain OpenAI".

For the MCP sign-in test it is also an OAuth-protected MCP server (/mcp, which only
answers 401) and its authorization server: metadata, registration and token
endpoints that accept anything. The test answers for /authorize itself, as the
browser cannot reach this server.

Environment:
  MOCK_MODEL           model id it lists and answers as (default: upgrade-mock)
  MOCK_REPLY           the reply (default: upgrade-smoke-ok)
  MOCK_CHUNK_DELAY_MS  when set, a streamed reply goes out one word per chunk with
                       this pause between chunks, so a client can tell an
                       incremental stream from one that arrives in one block.
                       Unset: the whole reply in one chunk.
"""

import json
import os
import re
import time
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer

MODEL = os.environ.get("MOCK_MODEL") or "upgrade-mock"
REPLY = os.environ.get("MOCK_REPLY") or "upgrade-smoke-ok"
CHUNK_DELAY = int(os.environ.get("MOCK_CHUNK_DELAY_MS") or 0) / 1000
USAGE = {"prompt_tokens": 11, "completion_tokens": 3, "total_tokens": 14}


def reply_pieces():
    """The reply as the content deltas of a stream: one, or one per word."""
    if not CHUNK_DELAY:
        return [REPLY]
    # Each word keeps its trailing whitespace, so the pieces join to REPLY.
    return re.findall(r"\S+\s*", REPLY) or [REPLY]


class Handler(BaseHTTPRequestHandler):
    protocol_version = "HTTP/1.1"

    def _json(self, status, body):
        data = json.dumps(body).encode()
        self.send_response(status)
        self.send_header("Content-Type", "application/json")
        self.send_header("Content-Length", str(len(data)))
        self.end_headers()
        self.wfile.write(data)

    def _event(self, chunk, model):
        chunk.update({"id": "chatcmpl-mock", "object": "chat.completion.chunk", "model": model})
        self.wfile.write(b"data: " + json.dumps(chunk).encode() + b"\n\n")
        self.wfile.flush()

    def do_GET(self):
        if self.path.rstrip("/") in ("/v1/models", "/models"):
            self._json(200, {"object": "list", "data": [{"id": MODEL, "object": "model", "owned_by": "mock-llm"}]})
        elif self.path == "/.well-known/oauth-authorization-server":
            origin = "http://" + self.headers.get("Host", "")
            self._json(200, {
                "issuer": origin,
                "authorization_endpoint": origin + "/authorize",
                "token_endpoint": origin + "/token",
                "registration_endpoint": origin + "/register",
                "response_types_supported": ["code"],
                "code_challenge_methods_supported": ["S256"],
                "token_endpoint_auth_methods_supported": ["none"],
            })
        elif self.path == "/health":
            self._json(200, {"ok": True})
        else:
            self._json(404, {"error": {"message": "not found"}})

    def do_POST(self):
        length = int(self.headers.get("Content-Length") or 0)
        try:
            body = json.loads(self.rfile.read(length) or b"{}")
        except json.JSONDecodeError:
            body = {}
        if self.path == "/mcp":
            self._json(401, {"error": "invalid_token"})
            return
        if self.path == "/register":
            self._json(201, {**body, "client_id": "mock-client"})
            return
        if self.path == "/token":
            self._json(200, {"access_token": "mock-token", "token_type": "Bearer", "expires_in": 3600})
            return
        if self.path.rstrip("/") not in ("/v1/chat/completions", "/chat/completions"):
            self._json(404, {"error": {"message": "not found"}})
            return
        model = body.get("model") or MODEL
        if not body.get("stream"):
            self._json(200, {
                "id": "chatcmpl-mock",
                "object": "chat.completion",
                "model": model,
                "choices": [{"index": 0, "message": {"role": "assistant", "content": REPLY}, "finish_reason": "stop"}],
                "usage": USAGE,
            })
            return
        self.send_response(200)
        self.send_header("Content-Type", "text/event-stream")
        self.send_header("Cache-Control", "no-cache")
        self.send_header("Connection", "close")
        self.end_headers()
        for i, piece in enumerate(reply_pieces()):
            if i and CHUNK_DELAY:
                time.sleep(CHUNK_DELAY)
            delta = {"role": "assistant", "content": piece} if i == 0 else {"content": piece}
            self._event({"choices": [{"index": 0, "delta": delta, "finish_reason": None}]}, model)
        self._event({"choices": [{"index": 0, "delta": {}, "finish_reason": "stop"}]}, model)
        self._event({"choices": [], "usage": USAGE}, model)
        self.wfile.write(b"data: [DONE]\n\n")
        self.wfile.flush()
        self.close_connection = True

    def log_message(self, fmt, *args):
        print("mock-llm:", fmt % args, flush=True)


if __name__ == "__main__":
    ThreadingHTTPServer(("0.0.0.0", 8000), Handler).serve_forever()

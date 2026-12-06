#!/usr/bin/env python3
# SPDX-License-Identifier: AGPL-3.0-or-later
"""Seed the released app with data through its own API, and check it afterwards.

    seed.py seed   SNAPSHOT   # before the upgrade: create data, write what was read back
    seed.py verify SNAPSHOT   # after the upgrade: everything in SNAPSHOT is still there,
                              # and a chat, a Coworker run and the MCP server still work

Going through the API rather than SQL keeps the fixtures valid as the schema
changes: the released version decides what its rows look like.

Environment: NC_URL, NC_USER/NC_PASS (the user who owns the data), NC_ADMIN/
NC_ADMIN_PASS, and for `seed` MCP_URL (as Nextcloud reaches it) and MCP_TOKEN
(a bearer token for it).
"""

import base64
import json
import os
import sys
import urllib.error
import urllib.parse
import urllib.request

API = os.environ["NC_URL"].rstrip("/") + "/index.php/apps/aiquila/api"
USER = (os.environ["NC_USER"], os.environ["NC_PASS"])
ADMIN = (os.environ["NC_ADMIN"], os.environ["NC_ADMIN_PASS"])
REPLY = "upgrade-smoke-ok"  # what mock-llm answers


def fail(msg):
    print(f"FAIL: {msg}", file=sys.stderr)
    sys.exit(1)


def call(method, path, body=None, auth=USER, query=None, timeout=120):
    url = API + path + ("?" + urllib.parse.urlencode(query) if query else "")
    data = json.dumps(body).encode() if body is not None else None
    req = urllib.request.Request(url, data=data, method=method)
    token = base64.b64encode(f"{auth[0]}:{auth[1]}".encode()).decode()
    req.add_header("Authorization", f"Basic {token}")
    # Basic auth plus this header passes Nextcloud's CSRF check.
    req.add_header("OCS-APIRequest", "true")
    req.add_header("Accept", "application/json")
    if data is not None:
        req.add_header("Content-Type", "application/json")
    try:
        with urllib.request.urlopen(req, timeout=timeout) as resp:
            raw = resp.read()
    except urllib.error.HTTPError as e:
        fail(f"{method} {path} → {e.code}: {e.read()[:500].decode(errors='replace')}")
    return json.loads(raw) if raw else None


def messages_of(conv_id):
    conv = call("GET", f"/conversations/{conv_id}")
    return conv, conv.get("messages", [])


def snapshot():
    """What the checks compare: ids, titles and contents a user would notice missing."""
    convs = {}
    for c in call("GET", "/conversations"):
        conv, msgs = messages_of(c["id"])
        convs[str(c["id"])] = {
            "title": conv.get("title"),
            "messages": [[m.get("role"), m.get("content")] for m in msgs],
        }
    coworkers = {}
    for cw in call("GET", "/coworkers"):
        runs = call("GET", f"/coworkers/{cw['id']}/runs")
        coworkers[str(cw["id"])] = {
            "title": cw.get("title"),
            "taskType": cw.get("taskType"),
            "runs": {str(r["id"]): r.get("status") for r in runs},
        }
    usage = call("GET", "/usage/export", query={"format": "json"})
    rows = usage if isinstance(usage, list) else usage.get("rows", usage.get("data", []))
    return {
        "conversations": convs,
        "coworkers": coworkers,
        "projects": {str(p["id"]): p.get("title") for p in call("GET", "/projects")},
        "prompts": {str(p["id"]): p.get("title") for p in prompt_list()},
        "mcpServers": {
            str(s["id"]): {
                "displayName": s.get("display_name"),
                "url": s.get("url"),
                "authType": s.get("auth_type"),
                "hasToken": s.get("auth_token_masked") is not None,
            }
            for s in call("GET", "/admin/mcp-servers", auth=ADMIN)
        },
        "usageRows": len(rows),
    }


def prompt_list():
    data = call("GET", "/prompts")
    # The caller's own prompts; instance prompts may come alongside.
    if isinstance(data, dict):
        return data.get("user", data.get("prompts", []))
    return data


def chat(conv_id, prompt):
    res = call("POST", f"/conversations/{conv_id}/messages", {"prompt": prompt})
    if REPLY not in json.dumps(res):
        fail(f"chat in conversation {conv_id} did not return the mock reply: {json.dumps(res)[:500]}")


def run_coworker(cw_id):
    run = call("POST", f"/coworkers/{cw_id}/run", timeout=300)
    status = run.get("status")
    if status not in ("success", "completed", "done", "pending", "running"):
        fail(f"Coworker {cw_id} run ended with status {status!r}: {json.dumps(run)[:500]}")
    return run


def seed(path):
    print("Seeding: conversations and messages (usage rows come with them)")
    for title, prompts in (("Upgrade seed A", ["first", "second"]), ("Upgrade seed B", ["third"])):
        conv = call("POST", "/conversations", {"provider": "local"})
        for p in prompts:
            chat(conv["id"], f"upgrade seed: {p}")
        call("PUT", f"/conversations/{conv['id']}", {"title": title})

    print("Seeding: project and prompt")
    call("POST", "/projects", {"title": "Upgrade seed project", "description": "seeded before the upgrade"})
    call("POST", "/prompts", {"title": "Upgrade seed prompt", "content": "Say hello."})

    print("Seeding: Coworker and a run")
    cw = call("POST", "/coworkers", {
        "title": "Upgrade seed coworker",
        "task_type": "agent:run",
        "provider": "local",
        "custom_prompt": "Reply with one word.",
        "cron_schedule": "0 3 * * *",
        "output_type": "none",
        "options": {"tools": []},
    })
    run_coworker(cw["id"])

    print("Seeding: MCP server with a bearer token (stored encrypted)")
    server = call("POST", "/admin/mcp-servers", {
        "displayName": "Upgrade seed MCP",
        "url": os.environ["MCP_URL"],
        "authType": "bearer",
        "authToken": os.environ["MCP_TOKEN"],
    }, auth=ADMIN)
    check_mcp_server(server["id"])

    snap = snapshot()
    for key in ("conversations", "coworkers", "projects", "prompts", "mcpServers"):
        if not snap[key]:
            fail(f"nothing to compare after seeding: {key} is empty")
    if snap["usageRows"] == 0:
        fail("seeding wrote no usage rows")
    with open(path, "w") as f:
        json.dump(snap, f, indent=2)
    print(json.dumps(snap, indent=2))


def check_mcp_server(server_id):
    res = call("POST", f"/admin/mcp-servers/{server_id}/test", auth=ADMIN)
    if not res.get("success"):
        fail(f"MCP server {server_id} test failed: {json.dumps(res)[:500]}")
    tools = call("GET", f"/admin/mcp-servers/{server_id}/tools", auth=ADMIN)
    names = [t.get("name") for t in (tools if isinstance(tools, list) else tools.get("tools", []))]
    if "list_files" not in names:
        fail(f"MCP server {server_id} lists no list_files tool: {names[:20]}")
    print(f"MCP server {server_id}: connection ok, {len(names)} tools")


def missing(before, after, where=""):
    """Every key and value in BEFORE must be in AFTER; AFTER may hold more."""
    out = []
    if isinstance(before, dict):
        for k, v in before.items():
            if k not in after:
                out.append(f"{where}/{k} is gone")
            else:
                out += missing(v, after[k], f"{where}/{k}")
    elif isinstance(before, list):
        if after[: len(before)] != before:
            out.append(f"{where} changed: {json.dumps(before)[:300]} → {json.dumps(after)[:300]}")
    elif isinstance(before, int) and isinstance(after, int) and not isinstance(before, bool):
        if after < before:
            out.append(f"{where} dropped from {before} to {after}")
    elif before != after:
        out.append(f"{where} changed: {before!r} → {after!r}")
    return out


def verify(path):
    with open(path) as f:
        before = json.load(f)
    after = snapshot()
    problems = missing(before, after)
    if problems:
        fail("seeded data did not survive the upgrade:\n  " + "\n  ".join(problems))
    print("Seeded data is intact: "
          f"{len(before['conversations'])} conversations, {len(before['coworkers'])} Coworkers, "
          f"{len(before['mcpServers'])} MCP servers, {before['usageRows']} usage rows")

    conv_id = next(iter(before["conversations"]))
    chat(conv_id, "upgrade smoke: after")
    print(f"Smoke chat in seeded conversation {conv_id}: ok")

    cw_id = next(iter(before["coworkers"]))
    run_coworker(cw_id)
    print(f"Seeded Coworker {cw_id} runs: ok")

    for server_id in before["mcpServers"]:
        check_mcp_server(server_id)

    final = snapshot()
    if final["usageRows"] <= after["usageRows"]:
        fail("the smoke chat after the upgrade wrote no usage row")
    print("Usage rows are still written after the upgrade")


if __name__ == "__main__":
    if len(sys.argv) != 3 or sys.argv[1] not in ("seed", "verify"):
        fail(__doc__)
    {"seed": seed, "verify": verify}[sys.argv[1]](sys.argv[2])

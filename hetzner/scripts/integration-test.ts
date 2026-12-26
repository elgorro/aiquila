// SPDX-License-Identifier: MIT
//
// Hetzner integration test: provisions a Nextcloud and an MCP server, runs a
// fixed list of steps against them, and destroys both. With
// INTEGRATION_TARGET=existing it runs the same checks against servers that
// already exist (the UAT server) and neither creates nor destroys anything.
// Every step is a deterministic check with its own outcome; the exit code is
// non-zero when any step failed. An optional Claude agent pass (RUN_AGENT_EXPLORE=true) explores
// the live servers afterwards. Its report is informational and never affects
// the exit code.

import { spawn } from "node:child_process";
import { randomBytes } from "node:crypto";
import { appendFileSync, writeFileSync } from "node:fs";
import { homedir } from "node:os";
import { join, resolve } from "node:path";

const env = process.env;
const flag = (name: string, dflt: boolean): boolean =>
  env[name] === undefined || env[name] === "" ? dflt : env[name] === "true";

const groups = {
  oauth: flag("RUN_OAUTH_TEST", true),
  tools: flag("RUN_TOOLS_TEST", true),
  mcpProtocol: flag("RUN_MCP_PROTOCOL_TEST", true),
  ncApp: flag("RUN_NC_APP_TEST", true),
  connector: flag("RUN_CONNECTOR_TEST", false),
  inference: flag("RUN_INFERENCE_TEST", false),
  infra: flag("RUN_INFRA_TEST", true),
  agent: flag("RUN_AGENT_EXPLORE", false),
};

// "existing": test the servers at NC_DOMAIN / MCP_DOMAIN as they are, signed in
// as NC_ADMIN_USER with NC_ADMIN_PASSWORD (`aiquila-hetzner uat credentials`
// prints all of them). Provisioning and destroying are skipped.
const EXISTING = env.INTEGRATION_TARGET === "existing";
if (env.INTEGRATION_TARGET && !EXISTING) {
  process.stderr.write(
    `ERROR: INTEGRATION_TARGET must be "existing" or unset, not "${env.INTEGRATION_TARGET}"\n`,
  );
  process.exit(2);
}

const WORKSPACE = resolve(env.WORKSPACE ?? join(import.meta.dirname, "../.."));
const RESULT_FILE = resolve(
  env.INTEGRATION_RESULT_FILE ?? "integration-result.json",
);
const NC_DOMAIN = required("NC_DOMAIN");
const MCP_DOMAIN = required("MCP_DOMAIN");
const DNS_ZONE = EXISTING ? "" : required("DNS_ZONE");
const NC_SERVER_TYPE = env.NC_SERVER_TYPE || "cpx22";
const MCP_SERVER_TYPE = env.MCP_SERVER_TYPE || "cpx12";
const BIN = "/tmp/aiquila-hetzner";
const SSH_KEY = env.SSH_KEY_PATH || join(homedir(), ".ssh", "aiquila_ed25519");
// Monthly consumption cap of the Inference Token the inference group creates.
// €1 is the lowest Hetzner accepts; it bounds the spend even if a token leaks.
const INFERENCE_COST_CAP = env.INFERENCE_COST_CAP || "1.00";
// Inference Tokens live on the Hetzner API, not the Cloud API. The override is
// the same variable aiquila-hetzner reads.
const HETZNER_API = (
  env.HETZNER_ENDPOINT || "https://api.hetzner.com/v1"
).replace(/\/+$/, "");

const ts = Math.floor(Date.now() / 1000);
const ncName = `nc-inttest-${ts}`;
const mcpName = `mcp-inttest-${ts}`;
const ncAdminUser = EXISTING ? env.NC_ADMIN_USER || "admin" : "admin";
const ncAdminPass = EXISTING
  ? required("NC_ADMIN_PASSWORD")
  : randomBytes(16).toString("hex");
const NC_URL = `https://${NC_DOMAIN}`;
const MCP_URL = `https://${MCP_DOMAIN}`;

function required(name: string): string {
  const value = env[name];
  if (!value) {
    process.stderr.write(`ERROR: ${name} is not set\n`);
    process.exit(2);
  }
  return value;
}

// ── Log masking ──────────────────────────────────────────────────────────────
// GitHub masks a value only after `::add-mask::` for it is printed, so every
// line is scanned for new IPv4 addresses before it is written.

const masked = new Set<string>();
const IPV4_RE = /\b(?:\d{1,3}\.){3}\d{1,3}\b/g;

function mask(value: string): void {
  if (!masked.has(value)) {
    masked.add(value);
    process.stdout.write(`::add-mask::${value}\n`);
  }
}

function log(line: string): void {
  for (const m of line.matchAll(IPV4_RE)) mask(m[0]);
  process.stderr.write(line + "\n");
}

mask(ncAdminPass);

// ── Steps ────────────────────────────────────────────────────────────────────

type Outcome = "pass" | "fail" | "skip" | "blocked";

interface StepResult {
  step: number;
  name: string;
  group: string;
  outcome: Outcome;
  detail?: string;
  durationMs: number;
}

class StepFailure extends Error {}

const results: StepResult[] = [];

function check(cond: unknown, message: string): asserts cond {
  if (!cond) throw new StepFailure(message);
}

/**
 * Runs one step and records its outcome. `enabled: false` records a skip;
 * a false `after` (a failed earlier gate) records it as blocked.
 */
async function step(
  n: number,
  name: string,
  opts: {
    group?: string;
    enabled?: boolean;
    after?: boolean[];
    /** false for steps that run concurrently: log groups cannot interleave */
    fold?: boolean;
    /** provisions or destroys: skipped against an existing target, and the
     * steps behind it run as if it had passed */
    lifecycle?: boolean;
  },
  body: () => Promise<string | void>,
): Promise<boolean> {
  const group = opts.group ?? "core";
  const started = Date.now();
  const fold = opts.fold !== false;
  const record = (outcome: Outcome, detail?: string): boolean => {
    results.push({
      step: n,
      name,
      group,
      outcome,
      detail,
      durationMs: Date.now() - started,
    });
    if (fold) log(`::endgroup::`);
    log(
      `[step ${n}] ${outcome.toUpperCase()} — ${name}${detail ? `: ${detail}` : ""}`,
    );
    return outcome === "pass";
  };

  if (fold) log(`::group::Step ${n} — ${name}`);
  if (opts.lifecycle && EXISTING) {
    record("skip", "existing target");
    return true;
  }
  if (opts.enabled === false) return record("skip", `${group} group disabled`);
  if (opts.after?.some((ok) => !ok))
    return record("blocked", "an earlier step it depends on did not pass");
  try {
    const detail = await body();
    return record("pass", detail || undefined);
  } catch (e) {
    return record("fail", e instanceof Error ? e.message : String(e));
  }
}

/** Runs a command, streams its output through the masker, returns its exit code. */
function run(
  cmd: string,
  args: string[],
  opts: { cwd?: string; env?: NodeJS.ProcessEnv; prefix?: string } = {},
): Promise<{ code: number; output: string }> {
  return new Promise((done) => {
    const child = spawn(cmd, args, {
      cwd: opts.cwd ?? WORKSPACE,
      env: { ...env, ...opts.env },
      stdio: ["ignore", "pipe", "pipe"],
    });
    let output = "";
    let pending = "";
    const onData = (chunk: Buffer): void => {
      const text = chunk.toString();
      output += text;
      pending += text;
      const lines = pending.split("\n");
      pending = lines.pop() ?? "";
      for (const line of lines) log((opts.prefix ?? "") + line);
    };
    child.stdout.on("data", onData);
    child.stderr.on("data", onData);
    child.on("error", (err) => {
      output += String(err);
      log(`${opts.prefix ?? ""}${err.message}`);
    });
    child.on("close", (code) => {
      if (pending) log((opts.prefix ?? "") + pending);
      done({ code: code ?? 1, output });
    });
  });
}

async function runOk(
  cmd: string,
  args: string[],
  opts: Parameters<typeof run>[2] = {},
): Promise<string> {
  const { code, output } = await run(cmd, args, opts);
  check(code === 0, `${cmd} ${args[0] ?? ""} exited ${code}`);
  return output;
}

async function poll(
  what: string,
  timeoutMs: number,
  probe: () => Promise<boolean>,
): Promise<string> {
  const deadline = Date.now() + timeoutMs;
  let attempts = 0;
  while (Date.now() < deadline) {
    attempts++;
    try {
      if (await probe()) return `ready after ${attempts} attempt(s)`;
    } catch {
      // not reachable yet
    }
    await new Promise((r) => setTimeout(r, 10_000));
  }
  throw new StepFailure(`${what} not ready within ${timeoutMs / 60_000} min`);
}

const basicAuth = {
  Authorization:
    "Basic " + Buffer.from(`${ncAdminUser}:${ncAdminPass}`).toString("base64"),
};

// Environment for the docker/standalone test scripts: they read the account
// from the environment when there is no .env, and must not restart a local
// container.
const scriptEnv = {
  TEST_NC_USER: ncAdminUser,
  TEST_NC_PASSWORD: ncAdminPass,
  NEXTCLOUD_URL: NC_URL,
  TEST_OAUTH_RESTART: "false",
};

async function main(): Promise<number> {
  const built = await step(1, "Build aiquila-hetzner", {}, async () => {
    await runOk("go", ["build", "-o", BIN, "./cmd/aiquila-hetzner"], {
      cwd: join(WORKSPACE, "hetzner"),
    });
  });

  await step(2, "Generate server names and admin password", {}, async () => {
    return EXISTING ? "existing target" : `${ncName}, ${mcpName}`;
  });

  // The two servers are provisioned concurrently; each records its own step.
  const [ncUp, mcpUp] = await Promise.all([
    step(
      3,
      "Provision the Nextcloud server",
      { after: [built], fold: false, lifecycle: true },
      async () => {
        await runOk(
          BIN,
          [
            "create",
            "--stack",
            "nextcloud",
            "--nc-domain",
            NC_DOMAIN,
            "--nc-admin-user",
            "admin",
            "--nc-admin-password",
            ncAdminPass,
            "--name",
            ncName,
            "--type",
            NC_SERVER_TYPE,
            "--dns-zone",
            DNS_ZONE,
            "--ssh-allow-any",
            ...(groups.inference
              ? [
                  "--hetzner-inference-create-token",
                  "--hetzner-inference-cost-cap",
                  INFERENCE_COST_CAP,
                ]
              : []),
          ],
          { prefix: "[nc] " },
        );
      },
    ),
    step(
      4,
      "Provision the MCP server",
      { after: [built], fold: false, lifecycle: true },
      async () => {
        await runOk(
          BIN,
          [
            "create",
            "--stack",
            "mcp",
            "--mcp-domain",
            MCP_DOMAIN,
            "--nc-url",
            NC_URL,
            "--name",
            mcpName,
            "--type",
            MCP_SERVER_TYPE,
            "--dns-zone",
            DNS_ZONE,
            "--ssh-allow-any",
          ],
          { prefix: "[mcp] " },
        );
      },
    ),
  ]);

  const ncReady = await step(
    5,
    "Nextcloud status.php reports installed",
    { after: [ncUp] },
    () =>
      poll("Nextcloud", 5 * 60_000, async () => {
        const res = await fetch(`${NC_URL}/status.php`);
        return res.ok && (await res.json()).installed === true;
      }),
  );

  const appInstalled = await step(
    6,
    "AIquila app is installed on Nextcloud",
    { after: [ncReady] },
    async () => {
      const res = await fetch(`${NC_URL}/ocs/v2.php/cloud/apps/aiquila`, {
        headers: {
          ...basicAuth,
          "OCS-APIRequest": "true",
          Accept: "application/json",
        },
      });
      check(res.status === 200, `OCS app info returned HTTP ${res.status}`);
      const body = await res.json();
      check(
        body?.ocs?.data?.id === "aiquila",
        "OCS app info does not describe aiquila",
      );
      return `version ${body.ocs.data.version ?? "?"}`;
    },
  );

  const mcpReady = await step(
    7,
    "MCP authorization server metadata is served",
    { after: [mcpUp] },
    () =>
      poll("MCP server", 5 * 60_000, async () => {
        const res = await fetch(
          `${MCP_URL}/.well-known/oauth-authorization-server`,
        );
        return res.ok && typeof (await res.json()).issuer === "string";
      }),
  );

  const live = [ncReady, appInstalled, mcpReady];
  const script = (name: string) => async () => {
    await runOk("bash", [`docker/standalone/scripts/${name}`, MCP_URL], {
      env: scriptEnv,
    });
  };

  await step(
    8,
    "OAuth 2.1 flow (test-oauth.sh)",
    { group: "oauth", enabled: groups.oauth, after: live },
    script("test-oauth.sh"),
  );
  await step(
    9,
    "MCP tools (test-tools.sh)",
    { group: "tools", enabled: groups.tools, after: live },
    script("test-tools.sh"),
  );
  await step(
    10,
    "MCP JSON-RPC conformance (test-mcp-protocol.sh)",
    { group: "mcp_protocol", enabled: groups.mcpProtocol, after: live },
    script("test-mcp-protocol.sh"),
  );

  await step(
    11,
    "AIquila app REST endpoints",
    { group: "nc_app", enabled: groups.ncApp, after: [ncReady, appInstalled] },
    async () => {
      // OCS-APIRequest exempts a basic-auth call from the CSRF check, which
      // otherwise answers 412.
      const settings = await fetch(`${NC_URL}/apps/aiquila/api/settings`, {
        headers: {
          ...basicAuth,
          "OCS-APIRequest": "true",
          Accept: "application/json",
        },
      });
      check(
        settings.status === 200,
        `GET /apps/aiquila/api/settings returned HTTP ${settings.status}`,
      );
      check(
        (settings.headers.get("content-type") ?? "").includes(
          "application/json",
        ),
        "GET /apps/aiquila/api/settings did not return JSON",
      );
      await settings.json();

      const caps = await fetch(
        `${NC_URL}/ocs/v2.php/cloud/capabilities?format=json`,
        { headers: { ...basicAuth, "OCS-APIRequest": "true" } },
      );
      check(caps.status === 200, `capabilities returned HTTP ${caps.status}`);
      const body = await caps.json();
      check(
        body?.ocs?.data?.capabilities?.aiquila !== undefined,
        "capabilities do not include aiquila",
      );

      return checkHealth();
    },
  );

  await step(
    12,
    "MCP connector round-trip (Anthropic API)",
    { group: "connector", enabled: groups.connector, after: live },
    async () => {
      const dir = join(WORKSPACE, "mcp-server/scripts");
      await runOk("npm", ["install", "--silent"], { cwd: dir });
      await runOk("npx", ["tsx", "test-mcp-connector.ts"], {
        cwd: dir,
        env: { ...scriptEnv, MCP_URL },
      });
    },
  );

  await step(
    13,
    "MCP TLS certificate verifies",
    { group: "infra", enabled: groups.infra, after: [mcpReady] },
    async () => {
      // fetch verifies the chain and host name; a TLS error throws.
      const res = await fetch(`${MCP_URL}/mcp`, { method: "GET" });
      check(
        res.status >= 400 && res.status < 500,
        `GET /mcp returned HTTP ${res.status}, expected 4xx`,
      );
      return `HTTP ${res.status}`;
    },
  );

  await step(
    14,
    "CrowdSec runs on the MCP server",
    { group: "infra", enabled: groups.infra, after: [mcpUp] },
    async () => {
      const out = await runOk(
        "ssh",
        sshArgs(
          MCP_DOMAIN,
          "docker ps --filter name=^aiq-crowdsec$ --filter status=running --format '{{.Names}}'",
        ),
      );
      check(
        out.split("\n").some((l) => l.trim() === "aiq-crowdsec"),
        "aiq-crowdsec is not running",
      );
    },
  );

  await step(
    15,
    "Hetzner Inference answers through the AIquila app",
    {
      group: "inference",
      enabled: groups.inference,
      after: [ncReady, appInstalled],
    },
    async () => {
      // The same path a chat takes: the provider reads the token `create`
      // stored through occ aiquila:configure and calls the default model.
      const out = await runOk(
        "ssh",
        sshArgs(
          NC_DOMAIN,
          "docker compose -f /opt/aiquila/docker-compose.yml exec -T -u www-data nc " +
            "php occ aiquila:test --provider hetzner --no-ansi " +
            "--prompt 'Reply with the single word: pong'",
        ),
      );
      const answer = testResponse(out);
      check(answer !== "", "aiquila:test printed no response");
      const model = /Model: (\S+)/.exec(out)?.[1] ?? "?";
      return `${model}: ${answer.slice(0, 60)}`;
    },
  );

  if (groups.agent && ncReady && mcpReady) await agentExplore();

  // Runs whatever happened above; the workflow's safety-net step covers a crash.
  await step(
    16,
    "Destroy both servers",
    { after: [built], lifecycle: true },
    async () => {
      const errors: string[] = [];
      for (const name of [ncName, mcpName]) {
        const { code } = await run(BIN, [
          "destroy",
          "--name",
          name,
          "--dns-zone",
          DNS_ZONE,
        ]);
        if (code !== 0) errors.push(`${name} (exit ${code})`);
      }
      check(errors.length === 0, `destroy failed for ${errors.join(", ")}`);
    },
  );

  await step(
    17,
    "No Inference Token is left behind",
    // Not gated on step 16: a failed destroy may still have left the token.
    {
      group: "inference",
      enabled: groups.inference,
      after: [built],
      lifecycle: true,
    },
    async () => {
      const left = await inferenceTokens(ncName);
      if (left.length === 0) return;
      // A leftover token keeps billing up to its cap, so delete it, but
      // still fail: destroy should have done it.
      for (const t of left) await deleteInferenceToken(t.id);
      throw new StepFailure(
        `destroy left ${left.map((t) => t.name).join(", ")}; deleted it here`,
      );
    },
  );

  return results.some((r) => r.outcome === "fail" || r.outcome === "blocked")
    ? 1
    : 0;
}

/** The app's own health checks: admin-only, and passing. */
async function checkHealth(): Promise<string> {
  const url = `${NC_URL}/apps/aiquila/api/admin/health`;
  const headers = { "OCS-APIRequest": "true", Accept: "application/json" };

  const anonymous = await fetch(url, { headers });
  check(
    anonymous.status === 401,
    `GET /apps/aiquila/api/admin/health without a login returned HTTP ${anonymous.status}`,
  );

  const res = await fetch(url, { headers: { ...basicAuth, ...headers } });
  check(
    res.status === 200,
    `GET /apps/aiquila/api/admin/health returned HTTP ${res.status}`,
  );
  const { checks } = (await res.json()) as {
    checks?: { id: string; status: string; message: string }[];
  };
  check(checks && checks.length > 0, "the health endpoint lists no checks");

  // A new server has no provider unless the inference group created a token.
  const expected = EXISTING || groups.inference ? [] : ["provider_configured"];
  const failing = checks.filter(
    (c) => !["success", "info"].includes(c.status) && !expected.includes(c.id),
  );
  check(
    failing.length === 0,
    `health checks failing: ${failing.map((c) => `${c.id} (${c.message})`).join(", ")}`,
  );
  return `${checks.length} health checks`;
}

function sshArgs(host: string, command: string): string[] {
  return [
    "-i",
    SSH_KEY,
    "-o",
    "BatchMode=yes",
    "-o",
    "StrictHostKeyChecking=no",
    "-o",
    "UserKnownHostsFile=/dev/null",
    "-o",
    "LogLevel=ERROR",
    `root@${host}`,
    command,
  ];
}

/** The text `occ aiquila:test` prints between its two response rules. */
function testResponse(output: string): string {
  const lines = output.split("\n");
  const start = lines.findIndex((l) => l.trim() === "Response:");
  if (start < 0) return "";
  const body: string[] = [];
  for (const line of lines.slice(start + 2)) {
    if (/^─+$/.test(line.trim())) break;
    body.push(line);
  }
  return body.join("\n").trim();
}

// ── Hetzner API: Inference Tokens ────────────────────────────────────────────
// https://docs.hetzner.cloud/reference/hetzner#tag/inference-tokens

async function hetznerApi(
  path: string,
  init: RequestInit = {},
): Promise<Response> {
  const res = await fetch(`${HETZNER_API}${path}`, {
    ...init,
    headers: { Authorization: `Bearer ${required("HCLOUD_TOKEN")}` },
  });
  check(
    res.ok,
    `Hetzner API ${init.method ?? "GET"} ${path.split("?")[0]} returned HTTP ${res.status}`,
  );
  return res;
}

/** Inference Tokens `create` labelled for the server (aiquila-server=<name>). */
async function inferenceTokens(
  server: string,
): Promise<{ id: number; name: string }[]> {
  const selector = encodeURIComponent(`aiquila-server=${server}`);
  const res = await hetznerApi(
    `/inference_tokens?label_selector=${selector}&per_page=50`,
  );
  const body = (await res.json()) as {
    inference_tokens?: { id: number; name: string }[];
  };
  return body.inference_tokens ?? [];
}

async function deleteInferenceToken(id: number): Promise<void> {
  await hetznerApi(`/inference_tokens/${id}`, { method: "DELETE" });
}

// ── Optional exploratory agent ───────────────────────────────────────────────
// Its report goes into the result file as `agent` and is never parsed for a
// verdict.

let agentReport: { subtype: string; summary: string } | undefined;

async function agentExplore(): Promise<void> {
  log("::group::Exploratory agent (informational)");
  try {
    const { query } = await import("@anthropic-ai/claude-agent-sdk");
    const prompt = `You are exploring a live AIquila test deployment on Hetzner Cloud.
Nextcloud: ${NC_URL} (admin account "admin", password in $NC_ADMIN_PASS).
MCP server: ${MCP_URL}. SSH: ssh -i ${SSH_KEY} root@${MCP_DOMAIN} (or ${NC_DOMAIN}).
The scripted checks already ran. Look for anything they would miss: errors in
container logs (docker compose logs in /opt/aiquila*), failed Nextcloud setup checks,
unexpected HTTP responses. Do not change or destroy anything. End with a short report.`;
    for await (const message of query({
      prompt,
      options: {
        allowedTools: ["Bash"],
        permissionMode: "bypassPermissions",
        cwd: WORKSPACE,
        maxTurns: 60,
        env: { ...env, NC_ADMIN_PASS: ncAdminPass },
        hooks: {
          PreToolUse: [
            {
              hooks: [
                async (input) => {
                  const cmd = String(
                    (input as { tool_input?: { command?: unknown } }).tool_input
                      ?.command ?? "",
                  );
                  log(`$ ${cmd.split("\n")[0]}`);
                  return {};
                },
              ],
            },
          ],
        },
      },
    })) {
      if (message.type === "assistant") {
        for (const block of message.message.content)
          if (block.type === "text") log(block.text);
      } else if (message.type === "result") {
        const summary =
          message.subtype === "success" ? message.result : message.subtype;
        for (const m of summary.matchAll(IPV4_RE)) mask(m[0]);
        agentReport = { subtype: message.subtype, summary };
      }
    }
  } catch (e) {
    agentReport = { subtype: "error", summary: String(e) };
  }
  log("::endgroup::");
}

// ── Report ───────────────────────────────────────────────────────────────────

function report(exitCode: number): void {
  const summary = {
    run: {
      target: EXISTING ? "existing" : "new",
      ...(EXISTING ? {} : { ncName, mcpName }),
      startedAt: new Date(ts * 1000).toISOString(),
    },
    groups,
    passed: exitCode === 0,
    steps: results,
    ...(agentReport ? { agent: agentReport } : {}),
  };
  writeFileSync(RESULT_FILE, JSON.stringify(summary, null, 2) + "\n");

  const icon: Record<Outcome, string> = {
    pass: "✅",
    fail: "❌",
    skip: "⏭️",
    blocked: "⛔",
  };
  const rows = results
    .sort((a, b) => a.step - b.step)
    .map(
      (r) =>
        `| ${r.step} | ${r.name} | ${r.group} | ${icon[r.outcome]} ${r.outcome} | ${(r.detail ?? "").replaceAll("|", "\\|")} |`,
    );
  const md = [
    `### Hetzner integration test: ${exitCode === 0 ? "passed" : "failed"}`,
    "",
    "| Step | Check | Group | Outcome | Detail |",
    "|---|---|---|---|---|",
    ...rows,
    "",
  ].join("\n");
  if (env.GITHUB_STEP_SUMMARY) appendFileSync(env.GITHUB_STEP_SUMMARY, md);
  log(md);
  for (const r of results.filter((r) => r.outcome === "fail"))
    process.stdout.write(
      `::error title=Step ${r.step} failed::${r.name}: ${r.detail ?? ""}\n`,
    );
}

const exitCode = await main().catch((e: unknown) => {
  log(`runner crashed: ${e instanceof Error ? e.stack : String(e)}`);
  return 1;
});
report(exitCode);
process.exit(exitCode);

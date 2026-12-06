// SPDX-License-Identifier: MIT

import https from 'node:https';
import express, { type NextFunction, type Request, type Response } from 'express';
import { createMcpHandler } from '@modelcontextprotocol/server';
import { toNodeHandler } from '@modelcontextprotocol/node';
import { createMcpExpressApp, requireBearerAuth } from '@modelcontextprotocol/express';
import { createServer, SERVER_VERSION } from '../server.js';
import { NextcloudOAuthProvider } from '../auth/provider.js';
import {
  probeStateDir,
  StateDirNotWritableError,
  stateUnwritableMessage,
  markStateUnwritableWarned,
  cimdEnabledFromEnv,
} from '../auth/store.js';
import { authRouter } from '../auth/router.js';
import { nextcloudPublicUrl, publicUrlProblem } from '../auth/login-flow.js';
import {
  cipherFromEnv,
  CredentialBackendUnavailableError,
  CredentialStore,
  OpenBaoCipher,
} from '../auth/credential-store.js';
import { onUserToolFailure, requireIdentityContext, runAs } from '../nc-context.js';
import { serviceAccountConfigured } from '../tools/types.js';
import { LOGIN_STYLESHEET, LOGIN_STYLESHEET_PATH } from '../auth/login-page-css.js';
import { isPublicRequest } from './lazy-auth.js';
import {
  DEFAULT_ANONYMOUS_LIMIT,
  DEFAULT_TOOL_CALL_LIMIT,
  clientAddress,
  countMessages,
  countToolCalls,
  createRateLimiter,
  limitFromEnv,
  rateLimit,
  rateLimitCheck,
} from './rate-limit.js';
import { IdentityScopedEventBus } from './tool-list-changes.js';
import { withToolCallCharge } from '../sequences/budget.js';
import { REQUIRED_SCOPES } from '../auth/scopes.js';
import {
  INTERNAL_TOKEN_REMOVAL_VERSION,
  internalNetworks,
  internalTokenAllowed,
  isInternalToken,
  noteInternalTokenUse,
} from '../auth/internal-token.js';
import { logger } from '../logger.js';
import { SUPPORT_NOTICE } from '../support.js';
import {
  isMetricsToken,
  OPENMETRICS_CONTENT_TYPE,
  recordAuthFailure,
  renderMetrics,
  watchUpstream,
} from '../metrics.js';
import { fetchStatus } from '../client/ocs.js';

const DEFAULT_PORT = 3339;
const MCP_PATH = '/mcp';
// Only scopes for features the server serves: it registers tools, no prompts or
// resources. RFC 8414 §2 / RFC 9728 §2 let a server leave scopes out of
// `scopes_supported`, and MCP 2026-07-28 (Authorization › Scope Selection
// Strategy) reads it as the minimal set for basic functionality. Grants issued
// with a wider scope keep it: refresh uses the scopes stored with the grant.
// `offline_access` stays out (MCP 2026-07-28, Authorization › Refresh Tokens).
// The same set is advertised in the WWW-Authenticate challenge and required of
// every token at the endpoint (auth/scopes.ts).
const SCOPES_SUPPORTED = [...REQUIRED_SCOPES];

// TLS error codes that indicate a self-signed or untrusted certificate.
// Network errors (ECONNREFUSED, ETIMEDOUT) are not included — they mean the
// proxy is not yet reachable, which is transient and should not log a warning.
const TLS_CERT_ERROR_CODES = new Set([
  'DEPTH_ZERO_SELF_SIGNED_CERT',
  'SELF_SIGNED_CERT_IN_CHAIN',
  'CERT_HAS_EXPIRED',
  'CERT_NOT_YET_VALID',
  'UNABLE_TO_VERIFY_LEAF_SIGNATURE',
  'UNABLE_TO_GET_ISSUER_CERT',
  'ERR_TLS_CERT_ALTNAME_INVALID',
]);

/**
 * Advisory TLS certificate check — purely informational, never crashes the server.
 *
 * Most MCP clients require a CA-trusted cert. If the issuer URL still has a
 * self-signed or untrusted cert at startup this is logged as a warning so
 * operators know to fix it, but the MCP server continues running normally.
 *
 * Rationale: crashing or health-check-failing on a bad cert creates a deadlock on
 * fresh deployments — the container goes unhealthy → Traefik removes it from routing →
 * the ACME HTTP-01 challenge can never complete → the cert is never issued → repeat.
 */
async function checkIssuerTls(issuerUrl: string): Promise<void> {
  let url: URL;
  try {
    url = new URL(issuerUrl);
  } catch {
    logger.warn(
      { issuer: issuerUrl },
      '[startup] MCP_AUTH_ISSUER is not a valid URL — skipping TLS check'
    );
    return;
  }

  if (url.protocol !== 'https:') {
    logger.warn(
      { issuer: issuerUrl },
      '[startup] MCP_AUTH_ISSUER uses http:// — plain http exposes OAuth tokens; use https://'
    );
    return;
  }

  return new Promise((resolve) => {
    const req = https.request(
      {
        hostname: url.hostname,
        port: parseInt(url.port || '443', 10),
        path: '/',
        method: 'HEAD',
        rejectUnauthorized: true,
      },
      () => {
        logger.info({ issuer: issuerUrl }, '[startup] TLS certificate valid and trusted');
        resolve();
      }
    );

    req.on('error', (err: NodeJS.ErrnoException) => {
      const code = err.code ?? '';
      if (TLS_CERT_ERROR_CODES.has(code)) {
        logger.warn(
          { issuer: issuerUrl, code },
          `[startup] TLS certificate not yet trusted (${code}). ` +
            `Most MCP clients require a CA-trusted certificate — self-signed certs ` +
            `may cause clients to refuse the connection. ` +
            `Use Let's Encrypt (via Traefik or Caddy with a real domain) or mount a CA-signed cert. ` +
            `The MCP server will keep running; re-deploy once the cert is valid.`
        );
      } else {
        logger.debug(
          { issuer: issuerUrl, code: err.code },
          '[startup] TLS check skipped — could not reach issuer (proxy not ready yet)'
        );
      }
      resolve();
    });

    req.end();
  });
}

/**
 * Builds the HTTP application: CORS, health check, the OAuth authorization
 * server when MCP_AUTH_ENABLED=true, and the MCP endpoint. Reads its
 * configuration from the environment. startHttp() listens on it; tests drive
 * it directly.
 */
export async function createHttpApp(): Promise<express.Express> {
  const host = process.env.MCP_HOST || '0.0.0.0';
  const authEnabled = process.env.MCP_AUTH_ENABLED === 'true';

  // Lazy authentication is off by default: every JSON-RPC method needs a
  // bearer token, so an anonymous scanner doesn't get the tool catalog (#1104).
  // MCP_LAZY_AUTH=true serves the handshake, tools/list and public tools
  // without one, for clients that inspect a connector before signing in.
  const lazyAuthEnabled = process.env.MCP_LAZY_AUTH === 'true';
  // Set again below once OAuth is configured; an app built without it (and
  // stdio) uses the NEXTCLOUD_USER account.
  requireIdentityContext(false);

  if (!authEnabled) {
    if (process.env.MCP_ALLOW_UNAUTHENTICATED !== 'true') {
      throw new Error(
        'HTTP transport requires MCP_AUTH_ENABLED=true. ' +
          'Set MCP_ALLOW_UNAUTHENTICATED=true to override (development only).'
      );
    }
    logger.warn('[startup] Running in UNAUTHENTICATED mode — do not use in production');
  }

  // When auth is enabled, derive allowedHosts from the public issuer URL.
  // This suppresses the MCP SDK's "binding to 0.0.0.0 without DNS rebinding
  // protection" console.warn (which breaks structured-log parsers like jq) and
  // adds an extra layer of host-header validation in front of the bearer-auth
  // middleware.  Local access (localhost / 127.0.0.1) is always included so
  // test scripts and Docker health-checks keep working.
  let allowedHosts: string[] | undefined;
  if (authEnabled) {
    const issuerStr = process.env.MCP_AUTH_ISSUER;
    if (issuerStr) {
      try {
        const issuerHostname = new URL(issuerStr).hostname;
        allowedHosts = [...new Set([issuerHostname, 'localhost', '127.0.0.1'])];
      } catch {
        // Malformed issuer URL — the validation below will throw a clear error.
      }
    }
  }

  // MCP_ALLOWED_HOSTS lets operators add extra trusted hostnames (e.g. Docker
  // service names like "mcp") so that container-to-container requests pass the
  // SDK's DNS rebinding protection.  Comma-separated, whitespace-trimmed.
  const extraHosts = process.env.MCP_ALLOWED_HOSTS;
  if (extraHosts) {
    const extras = extraHosts
      .split(',')
      .map((h) => h.trim())
      .filter(Boolean);
    if (allowedHosts) {
      allowedHosts = [...new Set([...allowedHosts, ...extras])];
    } else {
      allowedHosts = [...new Set(['localhost', '127.0.0.1', ...extras])];
    }
  }

  // Explicit CORS. Browser-based MCP clients need these headers; previously the
  // server sent none and relied entirely on the reverse proxy. The issuer origin
  // is trusted by default (it serves the login page), and MCP_CORS_ORIGINS adds
  // extra origins — comma-separated, whitespace-trimmed, same idiom as
  // MCP_ALLOWED_HOSTS. Origins are matched exactly and echoed back; the wildcard
  // '*' is never sent, since these endpoints are credentialed.
  const allowedOrigins = new Set<string>();
  const issuerForCors = process.env.MCP_AUTH_ISSUER;
  if (authEnabled && issuerForCors) {
    try {
      allowedOrigins.add(new URL(issuerForCors).origin);
    } catch {
      // Malformed issuer URL — the validation below will throw a clear error.
    }
  }
  const extraOrigins = process.env.MCP_CORS_ORIGINS;
  if (extraOrigins) {
    for (const raw of extraOrigins.split(',')) {
      const trimmed = raw.trim();
      if (!trimmed) continue;
      try {
        allowedOrigins.add(new URL(trimmed).origin);
      } catch {
        logger.warn({ origin: trimmed }, '[startup] Ignoring malformed MCP_CORS_ORIGINS entry');
      }
    }
  }

  const app = createMcpExpressApp({ host, allowedHosts });

  // Mounted ahead of every other route so that preflights are answered before
  // the auth chain runs — an OPTIONS request carries no Authorization header
  // and would otherwise be rejected with 401 by requireBearerAuth.
  app.use((req: Request, res: Response, next: NextFunction) => {
    const origin = req.headers?.origin;
    if (typeof origin === 'string' && allowedOrigins.has(origin)) {
      res.setHeader('Access-Control-Allow-Origin', origin);
      res.setHeader('Access-Control-Allow-Credentials', 'true');
      res.setHeader(
        'Access-Control-Allow-Headers',
        'Authorization, Content-Type, Mcp-Protocol-Version, Mcp-Method, Mcp-Name, Mcp-Session-Id, Last-Event-ID'
      );
      res.setHeader('Access-Control-Expose-Headers', 'Mcp-Session-Id, WWW-Authenticate');
      res.setHeader('Access-Control-Allow-Methods', 'GET, POST, DELETE, OPTIONS');
      res.setHeader('Access-Control-Max-Age', '86400');
    }
    // Always vary on Origin: the response differs per origin even when no
    // headers are added, so a shared cache must not reuse one for another.
    res.setHeader('Vary', 'Origin');
    if (req.method === 'OPTIONS') {
      res.status(204).end();
      return;
    }
    next();
  });

  // Stylesheet for the OAuth login page. Served as its own document so the page
  // needs no inline <style>, which lets its CSP drop 'unsafe-inline'. Must stay
  // ahead of the auth middleware — the login page is shown to anonymous users.
  app.get(LOGIN_STYLESHEET_PATH, (_req: Request, res: Response) => {
    res
      .set('Content-Type', 'text/css; charset=utf-8')
      .set('Cache-Control', 'public, max-age=86400')
      .set('X-Content-Type-Options', 'nosniff')
      .status(200)
      .send(LOGIN_STYLESHEET);
  });

  // Simple health check — bypasses all auth middleware so Docker health checks
  // work even before OAuth is fully configured or TLS is verified.
  app.get('/health', (_req: Request, res: Response) => {
    res.status(200).json({ status: 'ok' });
  });

  // OpenMetrics for Prometheus (docs/monitoring.md). Off unless
  // MCP_METRICS_TOKEN is set, and then only with that bearer token: the
  // series reveal which tools are used and how often. Behind the same host
  // guard and CORS handling as every other route; HTTP transport only.
  const metricsToken = process.env.MCP_METRICS_TOKEN?.trim();
  watchUpstream(process.env.NEXTCLOUD_URL);
  app.get('/metrics', (req: Request, res: Response) => {
    if (!metricsToken) {
      res.status(404).end();
      return;
    }
    const header = req.headers.authorization;
    const presented =
      typeof header === 'string' && /^Bearer /i.test(header) ? header.slice(7).trim() : '';
    if (!presented || !isMetricsToken(presented, metricsToken)) {
      // RFC 6750 §3: no error code when no token was sent.
      res
        .status(401)
        .set(
          'WWW-Authenticate',
          presented ? 'Bearer realm="metrics", error="invalid_token"' : 'Bearer realm="metrics"'
        )
        .end();
      return;
    }
    res
      .status(200)
      .set('Content-Type', OPENMETRICS_CONTENT_TYPE)
      .set('Cache-Control', 'no-store')
      .send(renderMetrics(SERVER_VERSION));
  });

  // When running behind a reverse proxy (e.g. Traefik, nginx, Caddy), the proxy
  // adds X-Forwarded-For headers. Without trust proxy being set, express-rate-limit
  // throws ERR_ERL_UNEXPECTED_X_FORWARDED_FOR. Set MCP_TRUST_PROXY to configure this:
  //   MCP_TRUST_PROXY=1      → trust one hop (recommended for a single reverse proxy)
  //   MCP_TRUST_PROXY=true   → same as 1 (boolean true rejected by express-rate-limit v8)
  //   MCP_TRUST_PROXY=false  → disabled (default)
  const trustProxy = process.env.MCP_TRUST_PROXY;
  if (trustProxy && trustProxy !== 'false') {
    if (trustProxy === 'true') {
      // express-rate-limit v8 rejects the boolean `true` with ERR_ERL_PERMISSIVE_TRUST_PROXY.
      // Treat 'true' as 1 (single proxy hop) — correct for a single Traefik/nginx in front.
      app.set('trust proxy', 1);
    } else if (/^\d+$/.test(trustProxy)) {
      app.set('trust proxy', Number(trustProxy));
    } else {
      app.set('trust proxy', trustProxy);
    }
  }

  // Dual-era and stateless. A request carrying the per-request `_meta`
  // envelope is served as 2026-07-28; anything else (the `initialize`
  // handshake and every 2025-era request after it) goes to the legacy leg,
  // which answers each request from a fresh server over a session-less
  // streamable transport — the same model this server has always used, so
  // distributed clients (Claude.ai, Cursor, …) can reach it from several IPs
  // without a shared session. Both legs answer GET and DELETE with 405.
  // `toNodeHandler` forwards `req.auth` (set by requireBearerAuth) and the
  // already-parsed `req.body`.
  //
  // tools.listChanged is advertised to 2026-07-28 requests only: their
  // `subscriptions/listen` streams receive list_changed, scoped to the account
  // whose list changed (tool-list-changes.ts). The stateless legacy leg has
  // no stream to send it on, so 2025-era clients are told `false` and see
  // changes on their next tools/list (MCP 2026-07-28, Tools: listChanged
  // says whether the server will emit the notification).
  const toolListBus = new IdentityScopedEventBus();
  const mcpHandler = toNodeHandler(
    createMcpHandler((ctx) => createServer({ toolsListChanged: ctx.era === 'modern' }), {
      legacy: 'stateless',
      bus: toolListBus,
      onerror: (err) => logger.warn({ err: err.message }, '[mcp] Request error'),
    })
  );
  // A sequence's steps after the first count against the same tool-call
  // budget as the call that started it (sequences/budget.ts).
  const handleMcpRequest = (req: Request, res: Response, budgetKey?: string) =>
    budgetKey && toolCallLimiter
      ? withToolCallCharge(
          () => toolCallLimiter.hit(budgetKey, 1).allowed,
          () => mcpHandler(req, res, req.body)
        )
      : mcpHandler(req, res, req.body);

  // MCP 2026-07-28, Tools › Security Considerations: rate limit tool
  // invocations. See rate-limit.ts for the keys and what counts.
  const toolCallLimit = limitFromEnv('MCP_RATE_LIMIT', DEFAULT_TOOL_CALL_LIMIT);
  const anonymousLimit = limitFromEnv('MCP_RATE_LIMIT_ANONYMOUS', DEFAULT_ANONYMOUS_LIMIT);
  const toolCallLimiter = toolCallLimit === null ? null : createRateLimiter(toolCallLimit);
  const anonymousLimiter = anonymousLimit === null ? null : createRateLimiter(anonymousLimit);
  const limitAnonymous = rateLimitCheck(
    anonymousLimiter,
    (req) => `ip:${clientAddress(req)}`,
    (req) => countMessages(req.body),
    'unauthenticated requests'
  );

  // MCP 2026-07-28, Streamable HTTP, Security §1: the Origin header MUST be
  // validated on every request to the MCP endpoint, and one that is present
  // and not allowed is answered 403 (DNS rebinding). Requests without Origin
  // (server-side clients, the Nextcloud app) are unaffected. The allowed set
  // is the CORS one: the issuer origin plus MCP_CORS_ORIGINS.
  const checkOrigin = (req: Request, res: Response, next: NextFunction) => {
    const origin = req.headers?.origin;
    if (typeof origin === 'string' && !allowedOrigins.has(origin)) {
      logger.warn({ origin }, '[mcp] Request from a disallowed Origin rejected');
      res.status(403).json({
        jsonrpc: '2.0',
        error: { code: -32600, message: 'Origin not allowed' },
      });
      return;
    }
    next();
  };
  app.use(MCP_PATH, checkOrigin);
  app.all('/', checkOrigin);

  const registrationEnabled = process.env.MCP_REGISTRATION_ENABLED === 'true';
  const hasStaticClient = !!process.env.MCP_CLIENT_ID;
  const registrationToken = process.env.MCP_REGISTRATION_TOKEN;
  const cimdEnabled = cimdEnabledFromEnv();

  if (authEnabled) {
    const issuerUrl = process.env.MCP_AUTH_ISSUER;
    if (!issuerUrl) {
      throw new Error('MCP_AUTH_ISSUER must be set when MCP_AUTH_ENABLED=true');
    }
    if (!process.env.MCP_AUTH_SECRET) {
      throw new Error('MCP_AUTH_SECRET must be set when MCP_AUTH_ENABLED=true');
    }

    try {
      probeStateDir();
    } catch (err) {
      if (err instanceof StateDirNotWritableError) {
        // Degrade gracefully rather than crash-loop: the server still serves
        // requests, it just can't persist OAuth tokens until the operator fixes
        // the volume. Crashing here was un-fixable under `restart: unless-stopped`
        // because `docker compose exec` needs a running container (discussion #342).
        logger.warn(
          { dir: err.dir, code: err.cause.code },
          stateUnwritableMessage(err.dir, err.cause.code)
        );
        markStateUnwritableWarned();
      } else {
        throw err;
      }
    }

    // Grants' Nextcloud app passwords are encrypted at rest; fail at startup,
    // not at the first sign-in, when no key is configured.
    const cipher = cipherFromEnv();
    if (cipher instanceof OpenBaoCipher) {
      // An unreachable OpenBao must not crash-loop the server: sign-ins and
      // tool calls fail until it answers, everything else keeps working.
      await cipher
        .start()
        .then(() => logger.info('[startup] OpenBao Transit reachable — credentials are kept there'))
        .catch((err) =>
          logger.error({ err: (err as Error).message }, '[startup] OpenBao Transit unreachable')
        );
    }
    // A malformed NEXTCLOUD_PUBLIC_URL fails here rather than at the first sign-in.
    if (process.env.NEXTCLOUD_PUBLIC_URL) nextcloudPublicUrl();
    const publicUrlWarning = publicUrlProblem();
    if (publicUrlWarning) logger.warn(`[startup] ${publicUrlWarning}`);

    const provider = new NextcloudOAuthProvider(undefined, {
      credentials: CredentialStore.fromEnv(cipher),
    });
    const internalTokens = internalNetworks();
    const resourceMetadataUrl = new URL('/.well-known/oauth-protected-resource/mcp', issuerUrl)
      .href;
    // RFC 6750 §3: the same parameters as the SDK's own challenge.
    const invalidTokenChallenge = (description: string) =>
      `Bearer error="invalid_token", error_description="${description}", scope="${REQUIRED_SCOPES.join(' ')}", resource_metadata="${resourceMetadataUrl}"`;
    onUserToolFailure((user) => provider.recheckAfterFailure(user));

    // From here on Nextcloud is reached only as the identity of the request
    // being served (see nc-context.ts).
    requireIdentityContext();
    if (process.env.MCP_INTERNAL_TOKEN) {
      logger.warn(
        `[startup] DEPRECATED: MCP_INTERNAL_TOKEN is removed in ${INTERNAL_TOKEN_REMOVAL_VERSION}. It acts ` +
          'as the NEXTCLOUD_USER account for every caller; OAuth sign-ins never use it. Each ' +
          'use is logged (at most every 10 minutes) and counted in ' +
          'aiquila_mcp_internal_token_requests_total.'
      );
    } else if (serviceAccountConfigured()) {
      logger.warn(
        '[startup] NEXTCLOUD_USER / NEXTCLOUD_PASSWORD are ignored with OAuth on: every tool ' +
          'call acts as the signed-in user. They are only used by MCP_INTERNAL_TOKEN (deprecated).'
      );
    }

    if (!registrationEnabled && !hasStaticClient && !cimdEnabled) {
      logger.warn(
        'No clients configured. Set MCP_CLIENT_ID, MCP_REGISTRATION_ENABLED=true or MCP_CIMD_ENABLED=true'
      );
    }

    // OAuth discovery + authorization server endpoints
    const oauthPaths = ['/.well-known', '/register', '/authorize', '/token', '/revoke'];
    for (const p of oauthPaths) {
      app.use(p, (req: Request, _res: Response, next: NextFunction) => {
        logger.debug({ method: req.method, path: req.path }, '[oauth] Request');
        next();
      });
    }
    app.use(
      authRouter({
        provider,
        issuerUrl: new URL(issuerUrl),
        resourceServerUrl: new URL(MCP_PATH, issuerUrl),
        serviceDocumentationUrl: new URL('https://github.com/elgorro/aiquila'),
        scopesSupported: SCOPES_SUPPORTED,
        registrationToken: registrationEnabled ? registrationToken : undefined,
      })
    );

    // Fallback: serve protected resource metadata at the root well-known path too,
    // so clients that use the server root URL (without /mcp) can discover the resource.
    // authRouter only mounts it at /.well-known/oauth-protected-resource/mcp per RFC 9728.
    app.get('/.well-known/oauth-protected-resource', (_req, res) => {
      res.json({
        resource: new URL(MCP_PATH, issuerUrl).href,
        authorization_servers: [issuerUrl],
        scopes_supported: SCOPES_SUPPORTED,
        resource_documentation: 'https://github.com/elgorro/aiquila',
      });
    });

    // Protect /mcp (and / as alias) with Bearer token auth
    const authMiddleware = [
      (req: Request, res: Response, next: NextFunction) => {
        res.on('finish', () => {
          if (res.statusCode === 401 || res.statusCode === 403) {
            recordAuthFailure(
              res.statusCode === 403
                ? 'insufficient_scope'
                : req.headers.authorization
                  ? 'invalid_token'
                  : 'missing_token'
            );
            logger.warn(
              { status: res.statusCode, rpcMethod: req.body?.method },
              '[mcp] Request rejected'
            );
          }
        });
        next();
      },

      // Lazy-auth gate: the handshake, capability listings, and public tools are
      // served anonymously so clients can inspect the connector before sign-in.
      // Everything else falls through to requireBearerAuth below.
      // Mounted only when MCP_LAZY_AUTH=true. Without it, every JSON-RPC
      // method requires a bearer token.
      ...(lazyAuthEnabled
        ? [
            async (req: Request, res: Response, next: NextFunction) => {
              if (!req.headers.authorization && isPublicRequest(req.body)) {
                logger.debug(
                  { rpcMethod: req.body?.method },
                  '[mcp] Public request (unauthenticated)'
                );
                if (!limitAnonymous(req, res)) return;
                await runAs({ kind: 'anonymous' }, () => handleMcpRequest(req, res));
                return;
              }
              next();
            },
          ]
        : []),

      // MCP_INTERNAL_TOKEN works only on a direct connection from an internal
      // address; through the reverse proxy it is an invalid token.
      (req: Request, res: Response, next: NextFunction) => {
        const header = req.headers.authorization;
        const token =
          typeof header === 'string' && /^Bearer /i.test(header) ? header.slice(7).trim() : '';
        if (!token || !isInternalToken(token)) {
          next();
          return;
        }
        if (internalTokenAllowed(req, internalTokens)) {
          noteInternalTokenUse('accepted');
        } else {
          noteInternalTokenUse('rejected');
          logger.warn(
            { address: req.socket?.remoteAddress },
            '[auth] MCP_INTERNAL_TOKEN used from outside the internal network — rejected'
          );
          res
            .status(401)
            .set('WWW-Authenticate', invalidTokenChallenge('Invalid token'))
            .json({ error: 'invalid_token', error_description: 'Invalid token' });
          return;
        }
        next();
      },

      // MCP 2026-07-28, Authorization › Runtime Insufficient Scope Errors /
      // RFC 6750 §3.1: a token without mcp:tools gets 403 insufficient_scope,
      // with the scope it needs and resource_metadata. The SDK also puts the
      // scope in every 401 challenge (Scope Selection Strategy).
      requireBearerAuth({
        verifier: provider,
        requiredScopes: REQUIRED_SCOPES,
        resourceMetadataUrl,
      }),
      // Keyed by the signed-in user, never by address: one user's clients
      // share a budget, and other users are unaffected.
      rateLimit(
        rateLimitCheck(
          toolCallLimiter,
          (req) =>
            req.auth?.extra?.service === true
              ? 'service'
              : `user:${String(req.auth?.extra?.userId)}`,
          (req) => countToolCalls(req.body),
          'tool calls'
        )
      ),
      async (req: Request, res: Response) => {
        logger.debug({ method: req.method, rpcMethod: req.body?.method }, '[mcp] Request received');
        if (req.auth?.extra?.service === true) {
          await runAs({ kind: 'service' }, () => handleMcpRequest(req, res, 'service'));
          return;
        }
        // Tools act as the signed-in user, with the app password Nextcloud
        // issued for this grant. Without one the grant is over: answer as for
        // any invalid token, so the client signs in again (RFC 6750 §3.1).
        let user;
        try {
          // requireBearerAuth above sets req.auth or answers 401 itself.
          user = await provider.credentialFor(req.auth!);
        } catch (err) {
          if (!(err instanceof CredentialBackendUnavailableError)) throw err;
          // The key service is down: the grant is fine, the request just
          // cannot be served now (RFC 9110 §15.6.4).
          logger.error({ err: err.message }, '[mcp] Credential store unavailable');
          res
            .status(503)
            .set('Retry-After', '10')
            .json({
              jsonrpc: '2.0',
              error: { code: -32603, message: 'Credential store unavailable, try again shortly' },
            });
          return;
        }
        if (!user) {
          res
            .status(401)
            .set('WWW-Authenticate', invalidTokenChallenge('Sign in to Nextcloud again'))
            .json({ error: 'invalid_token', error_description: 'Sign in to Nextcloud again' });
          return;
        }
        await runAs({ kind: 'user', user }, () =>
          handleMcpRequest(req, res, `user:${String(req.auth?.extra?.userId)}`)
        );
      },
    ];
    app.all(MCP_PATH, ...authMiddleware);
    app.all('/', ...authMiddleware);
  } else {
    const mcpHandler = async (req: Request, res: Response) => {
      await handleMcpRequest(req, res, `ip:${clientAddress(req)}`);
    };
    // Without OAuth every caller acts as NEXTCLOUD_USER; key by address.
    const limitToolCalls = rateLimit(
      rateLimitCheck(
        toolCallLimiter,
        (req) => `ip:${clientAddress(req)}`,
        (req) => countToolCalls(req.body),
        'tool calls'
      )
    );
    app.all(MCP_PATH, limitToolCalls, mcpHandler);
    app.all('/', limitToolCalls, mcpHandler);
  }

  return app;
}

export async function startHttp(): Promise<void> {
  const port = parseInt(process.env.MCP_PORT || String(DEFAULT_PORT), 10);
  const host = process.env.MCP_HOST || '0.0.0.0';
  const authEnabled = process.env.MCP_AUTH_ENABLED === 'true';
  const lazyAuthEnabled = process.env.MCP_LAZY_AUTH === 'true';
  const registrationEnabled = process.env.MCP_REGISTRATION_ENABLED === 'true';
  const hasStaticClient = !!process.env.MCP_CLIENT_ID;
  const registrationToken = process.env.MCP_REGISTRATION_TOKEN;
  const cimdEnabled = cimdEnabledFromEnv();

  const app = await createHttpApp();
  app.listen(port, host, () => {
    logger.info(
      { version: SERVER_VERSION, host, port, path: MCP_PATH },
      'AIquila MCP server running (http transport)'
    );
    if (authEnabled) {
      const tp = process.env.MCP_TRUST_PROXY;
      logger.info({ issuer: process.env.MCP_AUTH_ISSUER }, 'OAuth 2.0 authentication enabled');
      logger.info(
        { lazyAuth: lazyAuthEnabled },
        lazyAuthEnabled
          ? 'Lazy auth enabled — tools/list and public tools are readable without a token (unset MCP_LAZY_AUTH to require one)'
          : 'Lazy auth disabled — every JSON-RPC method requires a bearer token (set MCP_LAZY_AUTH=true to serve tools/list without one)'
      );
      logger.info(
        { trustProxy: tp && tp !== 'false' ? tp : 'disabled' },
        'Trust proxy setting (set MCP_TRUST_PROXY=1 if behind a reverse proxy)'
      );
      if (hasStaticClient) {
        logger.info({ clientId: process.env.MCP_CLIENT_ID }, 'Static OAuth client configured');
      }
      if (registrationEnabled) {
        logger.info({ gated: !!registrationToken }, 'Dynamic client registration enabled');
      }
      logger.info(
        { cimd: cimdEnabled },
        cimdEnabled
          ? 'Client ID Metadata Documents enabled — https:// client_ids are fetched and validated'
          : 'Client ID Metadata Documents disabled'
      );
    }
    if (process.env.MCP_INTERNAL_TOKEN) {
      logger.info('Internal bearer token configured (MCP_INTERNAL_TOKEN)');
    }
    logger.info('View logs: docker compose logs -f   or   make logs-follow');
    logger.info(SUPPORT_NOTICE);
    void (async () => {
      // Advisory TLS check — logs a warning if the cert is self-signed or untrusted,
      // but never crashes the server or delays startup.
      if (authEnabled) {
        await checkIssuerTls(process.env.MCP_AUTH_ISSUER!);
      }
      // Nextcloud reachability probe
      try {
        const t0 = Date.now();
        await fetchStatus();
        logger.info(
          { nc: process.env.NEXTCLOUD_URL, ms: Date.now() - t0 },
          '[startup] Nextcloud reachable'
        );
      } catch (err) {
        logger.warn(
          {
            nc: process.env.NEXTCLOUD_URL,
            err: err instanceof Error ? err.message : String(err),
          },
          '[startup] Nextcloud unreachable'
        );
      }
    })();
  });
}

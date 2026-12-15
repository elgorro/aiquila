// SPDX-License-Identifier: MIT

import { _resetCapabilitiesCache, getCapabilities } from './client/capabilities.js';
import { fetchOCS } from './client/ocs.js';
import { logger } from './logger.js';
import { currentIdentity, type RequestIdentity } from './nc-context.js';
import type { Tool } from './tools/types.js';

// System tools (always available)
import { fileSystemTools } from './tools/system/files.js';
import { statusTools } from './tools/system/status.js';
import { appsTools } from './tools/system/apps.js';
import { securityTools } from './tools/system/security.js';
import { occTools } from './tools/system/occ.js';
import { tagsTools } from './tools/system/tags.js';
import { searchTools } from './tools/system/search.js';

// App-specific tools
import { tasksTools } from './tools/apps/tasks.js';
import { calendarTools } from './tools/apps/calendar.js';
import { cookbookTools } from './tools/apps/cookbook.js';
import { deckTools } from './tools/apps/deck.js';
import { notesTools } from './tools/apps/notes.js';
import { newsTools } from './tools/apps/news.js';
import { aiquilaTools } from './tools/apps/aiquila.js';
import { coworkTools } from './tools/apps/cowork.js';
import { usersTools } from './tools/apps/users.js';
import { groupsTools } from './tools/apps/groups.js';
import { circlesTools } from './tools/apps/circles.js';
import { officeTools } from './tools/apps/office.js';
import { tablesTools } from './tools/apps/tables.js';
import { photosTools } from './tools/apps/photos.js';
import { recognizeTools } from './tools/apps/recognize.js';
import { sharesTools } from './tools/apps/shares.js';
import { contactsTools } from './tools/apps/contacts.js';
import { mailTools } from './tools/apps/mail.js';
import { bookmarksTools } from './tools/apps/bookmarks.js';
import { mapsTools } from './tools/apps/maps.js';
import { assistantTools } from './tools/apps/assistant.js';
import { translateTools } from './tools/apps/translate.js';
import { talkTools } from './tools/apps/talk.js';
import { userStatusTools } from './tools/apps/user-status.js';
import { absenceTools } from './tools/apps/absence.js';
import { notificationsTools } from './tools/apps/notifications.js';
import { activityTools } from './tools/apps/activity.js';
import { announcementTools } from './tools/apps/announcements.js';
import { registrationTools } from './tools/apps/registration.js';
import { termsOfServiceTools } from './tools/apps/terms-of-service.js';
import { trashTools } from './tools/apps/trash.js';
import { versionsTools } from './tools/apps/versions.js';
import { projectsTools } from './tools/apps/projects.js';
import { pollsTools } from './tools/apps/polls.js';
import { formsTools } from './tools/apps/forms.js';
import { textTools } from './tools/apps/text.js';
import { commentsTools } from './tools/apps/comments.js';
import { recommendationsTools } from './tools/apps/recommendations.js';
import { socialSharingTools } from './tools/apps/social-sharing.js';
import { socialTools } from './tools/apps/social.js';
import { passmanTools } from './tools/apps/passman.js';
import { configureSequences, sequenceTools } from './sequences/tools.js';
import { _resetSequenceCache } from './sequences/store.js';

type ToolArray = Tool[];

interface ToolSetEntry {
  /** Category name, usable in MCP_TOOLS */
  category: string;
  /** Nextcloud app IDs that must be enabled, or null for always-available */
  appIds: string[] | null;
  /** The tool array */
  tools: ToolArray;
  /**
   * Environment variable that must be `true` before the category registers at
   * all, through app detection or MCP_TOOLS. For categories that handle
   * especially sensitive data; the sequence catalogue carries it too.
   */
  optIn?: string;
}

/**
 * Single source of truth for tool-to-Nextcloud-app mapping.
 *
 * Entries with `appIds: null` are core tools — always registered.
 * Entries with `appIds` are only registered when at least one of
 * the listed Nextcloud apps is enabled (or when MCP_TOOLS includes them).
 */
export const TOOL_REGISTRY: ToolSetEntry[] = [
  // Core — always available
  { category: 'files', appIds: null, tools: fileSystemTools },
  { category: 'status', appIds: null, tools: statusTools },
  { category: 'apps', appIds: null, tools: appsTools },
  { category: 'tags', appIds: null, tools: tagsTools },
  { category: 'search', appIds: null, tools: searchTools },
  { category: 'users', appIds: null, tools: usersTools },
  { category: 'groups', appIds: null, tools: groupsTools },
  { category: 'shares', appIds: null, tools: sharesTools },
  { category: 'absence', appIds: null, tools: absenceTools },
  { category: 'trash', appIds: null, tools: trashTools },
  { category: 'versions', appIds: null, tools: versionsTools },
  // Built-in sequences need no app; the organization's and users' own come
  // from the AIquila app when it is there (src/sequences/store.ts).
  { category: 'sequences', appIds: null, tools: sequenceTools },

  // Requires AIquila Nextcloud app
  { category: 'aiquila', appIds: ['aiquila'], tools: aiquilaTools },
  { category: 'security', appIds: ['aiquila'], tools: securityTools },
  { category: 'occ', appIds: ['aiquila'], tools: occTools },
  { category: 'projects', appIds: ['aiquila'], tools: projectsTools },
  { category: 'cowork', appIds: ['aiquila'], tools: coworkTools },

  // Requires specific Nextcloud apps
  { category: 'calendar', appIds: ['calendar'], tools: calendarTools },
  { category: 'tasks', appIds: ['tasks'], tools: tasksTools },
  { category: 'contacts', appIds: ['contacts'], tools: contactsTools },
  { category: 'notes', appIds: ['notes'], tools: notesTools },
  { category: 'news', appIds: ['news'], tools: newsTools },
  { category: 'mail', appIds: ['mail'], tools: mailTools },
  { category: 'deck', appIds: ['deck'], tools: deckTools },
  { category: 'passman', appIds: ['passman'], tools: passmanTools },
  { category: 'cookbook', appIds: ['cookbook'], tools: cookbookTools },
  { category: 'maps', appIds: ['maps'], tools: mapsTools },
  { category: 'photos', appIds: ['photos'], tools: photosTools },
  // Face data is biometric data (GDPR Art. 9): every call hands person names,
  // file paths and GPS positions to the AI provider behind the client, so the
  // admin opts in on top of the app being installed.
  {
    category: 'recognize',
    appIds: ['recognize'],
    tools: recognizeTools,
    optIn: 'MCP_FACE_TOOLS_ENABLED',
  },
  { category: 'talk', appIds: ['spreed'], tools: talkTools },
  { category: 'circles', appIds: ['circles'], tools: circlesTools },
  { category: 'office', appIds: ['richdocuments'], tools: officeTools },
  { category: 'tables', appIds: ['tables'], tools: tablesTools },
  { category: 'bookmarks', appIds: ['bookmarks'], tools: bookmarksTools },
  { category: 'polls', appIds: ['polls'], tools: pollsTools },
  { category: 'forms', appIds: ['forms'], tools: formsTools },
  { category: 'text', appIds: ['text'], tools: textTools },
  { category: 'comments', appIds: ['comments'], tools: commentsTools },
  { category: 'assistant', appIds: ['assistant'], tools: assistantTools },
  {
    category: 'translate',
    appIds: ['translate2', 'aiquila', 'text_translate', 'translate'],
    tools: translateTools,
  },
  { category: 'user_status', appIds: ['user_status'], tools: userStatusTools },
  { category: 'notifications', appIds: ['notifications'], tools: notificationsTools },
  { category: 'activity', appIds: ['activity'], tools: activityTools },
  { category: 'announcements', appIds: ['announcementcenter'], tools: announcementTools },
  { category: 'registration', appIds: ['registration'], tools: registrationTools },
  {
    category: 'terms_of_service',
    appIds: ['terms_of_service'],
    tools: termsOfServiceTools,
  },
  { category: 'recommendations', appIds: ['recommendations'], tools: recommendationsTools },
  { category: 'social', appIds: ['social'], tools: socialTools },
  {
    category: 'social_sharing',
    appIds: [
      'socialsharing_email',
      'socialsharing_twitter',
      'socialsharing_facebook',
      'socialsharing_telegram',
      'socialsharing_whatsapp',
      'socialsharing_bluesky',
      'socialsharing_diaspora',
    ],
    tools: socialSharingTools,
  },
];

const ALL_CATEGORIES = new Set(TOOL_REGISTRY.map((e) => e.category));

/** True when the entry needs no opt-in, or its opt-in variable is `true`. */
function optedIn(entry: ToolSetEntry): boolean {
  return !entry.optIn || process.env[entry.optIn] === 'true';
}

/**
 * The categories a request may register: the whole registry, minus every
 * opt-in category whose variable is not `true`. Both the MCP_TOOLS whitelist
 * and app detection choose from this list, which is what keeps those tools
 * off in every configuration but the opt-in.
 */
function gatedRegistry(): ToolSetEntry[] {
  return TOOL_REGISTRY.filter(optedIn);
}

/**
 * Parse MCP_TOOLS env var.
 * Comma-separated list of category names and/or individual tool names.
 * Returns null when unset (= use app auto-detection).
 */
function parseMcpTools(): { categories: Set<string>; toolNames: Set<string> } | null {
  const raw = process.env.MCP_TOOLS;
  if (!raw) return null;

  const categories = new Set<string>();
  const toolNames = new Set<string>();

  for (const token of raw.split(',')) {
    const trimmed = token.trim();
    if (!trimmed) continue;
    if (ALL_CATEGORIES.has(trimmed)) {
      categories.add(trimmed);
    } else {
      toolNames.add(trimmed);
    }
  }

  return { categories, toolNames };
}

/**
 * Apps that show a regular user neither a capability nor a navigation entry,
 * so their presence cannot be detected without admin rights. For non-admins
 * their tools stay listed, and a call reports the app missing if it is.
 */
const UNDETECTABLE_FOR_USERS: ReadonlySet<string> = new Set([
  'text',
  'translate',
  'translate2',
  'text_translate',
  'registration',
  'terms_of_service',
  'assistant',
  'recognize',
  'socialsharing_email',
  'socialsharing_twitter',
  'socialsharing_facebook',
  'socialsharing_telegram',
  'socialsharing_whatsapp',
  'socialsharing_bluesky',
  'socialsharing_diaspora',
]);

/**
 * Apps that publish their capability inside another app's key rather than
 * under their own id: the comments app sets `files.comments`.
 */
function appsFromNestedCapabilities(capabilities: Record<string, unknown>): string[] {
  const files = capabilities.files as { comments?: unknown } | undefined;
  return files?.comments === true ? ['comments'] : [];
}

/**
 * The apps enabled for the account of the request being served. The app list
 * (/cloud/apps) needs admin rights; for anyone else, the apps that publish a
 * capability or a navigation entry to them, plus UNDETECTABLE_FOR_USERS.
 * Returns null on failure (triggers fallback to all tools).
 */
/**
 * The apps enabled on the instance, as the last admin detection saw them.
 * `/cloud/apps?filter=enabled` lists the instance's apps, whoever asks, so it
 * carries nothing about the admin who asked; an anonymous tools/list is
 * filtered by it. Nextcloud tells an anonymous caller too little to detect
 * this without credentials (its public capabilities name a handful of apps).
 */
let instanceApps: { apps: Set<string>; detectedAt: number } | null = null;

/** When the instance's apps were last detected, or null before the first admin detection. */
export function instanceAppsDetectedAt(): number | null {
  return instanceApps?.detectedAt ?? null;
}

function recordInstanceApps(apps: Set<string>): void {
  instanceApps = { apps, detectedAt: Date.now() };
  // The anonymous list is rebuilt from it on the next request, and compared
  // with the previous one there.
  const anonymous = cachedToolSets.get(ANONYMOUS_KEY);
  if (anonymous) anonymous.expiresAt = 0;
}

async function detectEnabledApps(): Promise<Set<string> | null> {
  try {
    const result = await fetchOCS<{ apps: string[] }>('/ocs/v2.php/cloud/apps', {
      queryParams: { filter: 'enabled' },
    });
    const apps = new Set(result.ocs.data.apps);
    logger.info({ count: apps.size }, '[tools] Detected enabled Nextcloud apps');
    recordInstanceApps(apps);
    return apps;
  } catch {
    // Not an admin: fall through to what the account itself can see.
  }
  try {
    const [caps, nav] = await Promise.all([
      getCapabilities(),
      fetchOCS<{ id: string }[]>('/ocs/v2.php/core/navigation/apps'),
    ]);
    if (!caps) throw new Error('capabilities unavailable');
    const apps = new Set([
      ...Object.keys(caps.capabilities),
      ...appsFromNestedCapabilities(caps.capabilities),
      ...nav.ocs.data.map((a) => a.id),
      ...UNDETECTABLE_FOR_USERS,
    ]);
    logger.info({ count: apps.size }, '[tools] Detected apps visible to the account');
    return apps;
  } catch (err) {
    logger.warn(
      { err: err instanceof Error ? err.message : String(err) },
      '[tools] Could not detect enabled apps — registering ALL tools as a fallback. ' +
        'Set MCP_TOOLS to an explicit category/tool whitelist to register only the tools you need.'
    );
    return null;
  }
}

function filterByExplicitList(
  filter: {
    categories: Set<string>;
    toolNames: Set<string>;
  },
  registry: ToolSetEntry[]
): ToolArray[] {
  const result: ToolArray[] = [];

  for (const entry of registry) {
    if (filter.categories.has(entry.category)) {
      result.push(entry.tools);
      continue;
    }

    // Check for individual tool names in this set
    if (filter.toolNames.size > 0) {
      const matched = entry.tools.filter((t) => filter.toolNames.has(t.name));
      if (matched.length > 0) {
        result.push(matched);
      }
    }
  }

  return result;
}

function filterByEnabledApps(
  enabledApps: Set<string> | null,
  registry: ToolSetEntry[]
): ToolArray[] {
  // Detection failed — register everything the gate allows
  if (enabledApps === null) {
    return registry.map((e) => e.tools);
  }

  return registry
    .filter((entry) => entry.appIds === null || entry.appIds.some((id) => enabledApps.has(id)))
    .map((e) => e.tools);
}

// Cached results, keyed by the account they were detected for. The
// environment account's never expires; a signed-in user's is refreshed after
// USER_CACHE_TTL_MS, so an app enabled later shows up without a restart.
export const USER_CACHE_TTL_MS = 10 * 60 * 1000;
const ANONYMOUS_KEY = 'anonymous';
const MAX_CACHED_USERS = 500;
const cachedToolSets = new Map<
  string,
  { toolSets: ToolArray[]; expiresAt: number; fingerprint: string }
>();

// Called with the cache key of an account whose tool list changed on
// re-detection (an app enabled or disabled in Nextcloud). Not called for a
// first detection, which has nothing to compare with.
const toolSetChangeListeners = new Set<(key: string) => void>();

/** Registers a listener for tool-list changes; returns an unsubscribe function. */
export function onToolSetChange(listener: (key: string) => void): () => void {
  toolSetChangeListeners.add(listener);
  return () => toolSetChangeListeners.delete(listener);
}

/**
 * The key tool lists are cached and compared under for `identity`: one per
 * signed-in user, one for anonymous requests, and one for the environment
 * account (stdio, HTTP without OAuth, MCP_INTERNAL_TOKEN). Per account under
 * MCP_TOOLS too: the list still differs by the user's own sequences.
 */
export function toolSetKey(identity: RequestIdentity | undefined): string {
  if (identity?.kind === 'user') return `user:${identity.user.userId}`;
  if (identity?.kind === 'anonymous') return ANONYMOUS_KEY;
  return 'env';
}

function fingerprint(toolSets: ToolArray[]): string {
  return toolSets
    .flatMap((ts) => ts.map((t) => t.name))
    .sort()
    .join(',');
}

/**
 * When the cached tool list under `key` is next re-detected, in epoch ms:
 * Infinity for a list that never expires (environment account, MCP_TOOLS,
 * anonymous), undefined when nothing is cached.
 */
export function toolSetExpiresAt(key: string): number | undefined {
  return cachedToolSets.get(key)?.expiresAt;
}

/** Whether MCP_TOOLS fixes the tool list instead of app detection. */
export function hasExplicitToolList(): boolean {
  return parseMcpTools() !== null;
}

/**
 * Tool count above which we warn. Not a protocol limit — no MCP client documents one —
 * but very large tool lists are worth flagging, and reaching this number usually means
 * app-detection fell back to registering everything.
 */
export const HIGH_TOOL_COUNT = 100;

function countTools(toolSets: ToolArray[]): number {
  return toolSets.reduce((sum, ts) => sum + ts.length, 0);
}

/**
 * Returns filtered tool arrays based on MCP_TOOLS env var or auto-detection.
 *
 * Detection runs as the account of the request being served: under OAuth,
 * per signed-in user (cached per user). Nothing can be asked of Nextcloud for
 * a request without a token, so it gets the tools of the apps enabled on the
 * instance, as the last admin detection saw them, and every tool before one.
 */
export async function getFilteredToolSets(): Promise<ToolArray[]> {
  const mcpToolsFilter = parseMcpTools();
  const identity = currentIdentity();
  const cacheKey = toolSetKey(identity);
  const cached = cachedToolSets.get(cacheKey);
  if (cached && cached.expiresAt > Date.now()) {
    // Re-inserted, so the map's insertion order is least recently used first.
    cachedToolSets.delete(cacheKey);
    cachedToolSets.set(cacheKey, cached);
    return cached.toolSets;
  }

  let toolSets: ToolArray[];
  let source: string;
  const registry = gatedRegistry();
  if (mcpToolsFilter) {
    // A silent empty result here would leave the administrator guessing.
    for (const entry of TOOL_REGISTRY) {
      if (!entry.optIn || optedIn(entry)) continue;
      const asked =
        mcpToolsFilter.categories.has(entry.category) ||
        entry.tools.some((t) => mcpToolsFilter.toolNames.has(t.name));
      if (asked) {
        logger.warn(
          { category: entry.category },
          `[tools] MCP_TOOLS names the ${entry.category} tools, but ${entry.optIn} is not true, ` +
            `so they are not registered. Set ${entry.optIn}=true to expose them.`
        );
      }
    }
  }
  if (mcpToolsFilter) {
    toolSets = filterByExplicitList(mcpToolsFilter, registry);
    source = 'MCP_TOOLS';
  } else if (identity?.kind === 'anonymous') {
    toolSets = filterByEnabledApps(instanceApps?.apps ?? null, registry);
    source = instanceApps ? 'instance apps (not signed in)' : 'all (not signed in)';
  } else {
    const enabledApps = await detectEnabledApps();
    toolSets = filterByEnabledApps(enabledApps, registry);
    source = enabledApps ? 'app-detection' : 'all (fallback)';
  }

  const isUser = cacheKey.startsWith('user:');
  cachedToolSets.delete(cacheKey);
  if (isUser && cachedToolSets.size >= MAX_CACHED_USERS) {
    const now = Date.now();
    for (const [k, v] of cachedToolSets) if (v.expiresAt <= now) cachedToolSets.delete(k);
    // Still full: drop the least recently used user's entry.
    if (cachedToolSets.size >= MAX_CACHED_USERS) {
      const oldest = [...cachedToolSets.keys()].find((k) => k.startsWith('user:'));
      if (oldest) cachedToolSets.delete(oldest);
    }
  }
  const print = fingerprint(toolSets);
  cachedToolSets.set(cacheKey, {
    toolSets,
    expiresAt: isUser ? Date.now() + USER_CACHE_TTL_MS : Number.POSITIVE_INFINITY,
    fingerprint: print,
  });
  if (cached && cached.fingerprint !== print) {
    logger.info({ key: cacheKey.split(':')[0] }, '[tools] Tool list changed');
    for (const listener of toolSetChangeListeners) {
      try {
        listener(cacheKey);
      } catch (err) {
        logger.warn({ err: err instanceof Error ? err.message : String(err) }, '[tools] Listener');
      }
    }
  }

  const toolCount = countTools(toolSets);
  logger.info({ tools: toolCount, source }, '[tools] Tool filtering applied');

  if (toolCount > HIGH_TOOL_COUNT && identity?.kind !== 'anonymous') {
    logger.warn(
      { tools: toolCount, threshold: HIGH_TOOL_COUNT, source },
      `[tools] Registering ${toolCount} tools. Set MCP_TOOLS to a category/tool whitelist to ` +
        'narrow this down — some clients degrade on very large tool lists.'
    );
  }

  return toolSets;
}

/**
 * Whether the AIquila app serves the account `toolSets` were filtered for:
 * one of its categories made it through app detection. Under MCP_TOOLS no
 * detection runs, so the app is assumed and a missing one answers 404.
 */
export function aiquilaAppAvailable(toolSets: ToolArray[]): boolean {
  if (parseMcpTools()) return true;
  const names = new Set(toolSets.flatMap((ts) => ts.map((t) => t.name)));
  return TOOL_REGISTRY.some(
    (e) =>
      e.appIds?.length === 1 && e.appIds[0] === 'aiquila' && e.tools.some((t) => names.has(t.name))
  );
}

// Sequences run the caller's own tools: the set this request's tools/list shows.
configureSequences({
  async callerTools() {
    const toolSets = await getFilteredToolSets();
    return {
      tools: toolSets.flat(),
      appAvailable: aiquilaAppAvailable(toolSets),
      key: toolSetKey(currentIdentity()),
    };
  },
  registryTools: () => TOOL_REGISTRY.flatMap((e) => e.tools),
});

/** Expire every cached tool list without forgetting it — for testing only. */
export function _expireCache(): void {
  for (const entry of cachedToolSets.values()) entry.expiresAt = 0;
}

/** Reset cached state — for testing only. */
export function _resetCache(): void {
  cachedToolSets.clear();
  instanceApps = null;
  _resetSequenceCache();
  _resetCapabilitiesCache();
}

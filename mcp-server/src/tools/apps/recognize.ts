// SPDX-License-Identifier: MIT

import { z } from 'zod';
import { fetchCalDAV, nsTagContent, decodeXmlEntities } from '../../client/caldav.js';
import { davFilePath, davPath, davSegment, lastHrefSegment } from '../dav-utils.js';
import { getNextcloudConfig } from '../types.js';

/**
 * Nextcloud Recognize Tools
 *
 * Read access to the face data the Recognize app has already computed — the
 * face clusters (groups of photos of the same person), the photos in a
 * cluster, the faces Recognize detected in a single file, and the faces that
 * sit outside every cluster — plus the two write operations that make the
 * reads usable: naming a cluster and merging two clusters of the same person.
 *
 * Recognize has no REST API for faces. It exposes them through WebDAV
 * collections under /remote.php/dav/recognize/<user>/faces, plus an
 * nc:face-detections property on files in the files tree. Written against
 * the Recognize 13.2.1 source (lib/Dav/Faces/).
 */

// ---------------------------------------------------------------------------
// Helpers
// ---------------------------------------------------------------------------

function text(t: string) {
  return { content: [{ type: 'text' as const, text: t }] };
}

function error(msg: string) {
  return { content: [{ type: 'text' as const, text: msg }], isError: true };
}

function wrapError(action: string, err: unknown) {
  return error(`Error ${action}: ${err instanceof Error ? err.message : String(err)}`);
}

/** PROPFIND against the Recognize DAV collections; returns status and body. */
async function recognizePropfind(
  url: string,
  propfindBody: string,
  depth: '0' | '1'
): Promise<{ status: number; xml: string }> {
  const response = await fetchCalDAV(url, {
    method: 'PROPFIND',
    body: propfindBody,
    headers: { Depth: depth },
  });
  const xml = await response.text();
  return { status: response.status, xml };
}

/**
 * Recognize 12.0.0+ only accepts requests under /remote.php/dav/recognize
 * that carry a server-minted X-Recognize-Api-Key header, which external
 * clients cannot obtain themselves (nextcloud/recognize PR #1393, issue
 * #1493). An admin can allow regular clients through the app's
 * require_api_key config value, so say so instead of showing the bare 403.
 */
function apiKeyRequired(what: string) {
  return error(
    `${what}: this Recognize server requires an API key for its WebDAV API. ` +
      'Since Recognize 12.0.0, requests under /remote.php/dav/recognize must carry a ' +
      'server-minted X-Recognize-Api-Key header, which external clients cannot obtain ' +
      'themselves (nextcloud/recognize issue #1493). One way through is an instance-level ' +
      "decision: setting the app's require_api_key config value to false lifts the gate " +
      'for every WebDAV client on the instance, not just this one, so it is a choice to ' +
      'weigh rather than a fix.'
  );
}

/** Extract all <d:response> blocks from a multistatus XML response. */
function parseResponses(xml: string): string[] {
  return xml.match(/<d:response>[\s\S]*?<\/d:response>/g) || [];
}

/** The href of a response block, still URL-encoded. */
function hrefOf(responseXml: string): string {
  return responseXml.match(/<d:href>([^<]*)<\/d:href>/)?.[1] ?? '';
}

/**
 * Whether a response block describes the queried collection itself rather
 * than one of its children: the server echoes its own href, with a trailing
 * slash, as the first response of a Depth 1 PROPFIND.
 */
function isQueriedCollection(responseXml: string, requestedPath: string): boolean {
  const href = hrefOf(responseXml);
  return href !== '' && href.replace(/\/+$/, '') === requestedPath.replace(/\/+$/, '');
}

/** Extract text content of an XML tag, with optional namespace prefix handling. */
function tagContent(xml: string, localName: string): string {
  const match = xml.match(nsTagContent(localName));
  return match ? decodeXmlEntities(match[1].trim()) : '';
}

/**
 * The user-visible path behind a Recognize realpath. Recognize serves the node
 * path (`$node->getFile()->getPath()`, PropFindPlugin at v13.2.1), which starts
 * with a slash: `/admin/files/Photos/x.jpg` becomes `/Photos/x.jpg`.
 */
function userPath(realpath: string, file: string, user: string): string {
  const prefix = `/${user}/files/`;
  const path = realpath.startsWith('/') ? realpath : `/${realpath}`;
  return path.startsWith(prefix) ? path.slice(prefix.length - 1) : file ? `/${file}` : '';
}

/** The lines under a face photo: date taken and GPS when the metadata exists. */
function photoDetailLines(p: { dateTaken: string; gps: string }): string[] {
  const lines: string[] = [];
  const taken = parseInt(p.dateTaken, 10);
  if (!isNaN(taken)) lines.push(`  Taken: ${new Date(taken * 1000).toISOString()}`);
  if (p.gps) {
    try {
      const gps = JSON.parse(p.gps) as { latitude?: number; longitude?: number };
      if (gps.latitude !== undefined && gps.longitude !== undefined) {
        lines.push(`  GPS: ${gps.latitude}, ${gps.longitude}`);
      }
    } catch {
      // not valid JSON
    }
  }
  return lines;
}

// ---------------------------------------------------------------------------
// PROPFIND bodies
// ---------------------------------------------------------------------------

const CLUSTERS_PROPFIND = `<?xml version="1.0"?>
<d:propfind xmlns:d="DAV:" xmlns:oc="http://owncloud.org/ns" xmlns:nc="http://nextcloud.org/ns">
  <d:prop>
    <nc:nbItems/>
  </d:prop>
</d:propfind>`;

/** Properties of a FacePhoto node: a clustered photo or an unassigned one. */
const FACE_PHOTO_PROPFIND = `<?xml version="1.0"?>
<d:propfind xmlns:d="DAV:" xmlns:oc="http://owncloud.org/ns" xmlns:nc="http://nextcloud.org/ns">
  <d:prop>
    <oc:fileid/>
    <nc:file-name/>
    <nc:realpath/>
    <nc:metadata-photos-original_date_time/>
    <nc:metadata-photos-gps/>
  </d:prop>
</d:propfind>`;

const FILE_FACES_PROPFIND = `<?xml version="1.0"?>
<d:propfind xmlns:d="DAV:" xmlns:oc="http://owncloud.org/ns" xmlns:nc="http://nextcloud.org/ns">
  <d:prop>
    <nc:face-detections/>
  </d:prop>
</d:propfind>`;

// ---------------------------------------------------------------------------
// recognize_list_face_clusters
// ---------------------------------------------------------------------------

export const recognizeListFaceClustersTool = {
  name: 'recognize_list_face_clusters',
  title: 'List Face Clusters',
  annotations: {
    readOnlyHint: true,
    destructiveHint: false,
    idempotentHint: true,
    openWorldHint: false,
  },
  description:
    'List the face clusters (groups of photos showing the same person) that the Recognize app has found. A cluster the user has not named yet is listed under its numeric ID.',
  inputSchema: z.object({}),
  handler: async () => {
    try {
      const config = getNextcloudConfig();
      const url = `${config.url}${davPath('recognize', config.user, 'faces')}`;

      const { status, xml } = await recognizePropfind(url, CLUSTERS_PROPFIND, '1');
      if (status === 403 && xml.includes('X-Recognize-Api-Key')) {
        return apiKeyRequired('Error listing face clusters');
      }
      if (status !== 207 && status !== 200) {
        return error(
          `Error listing face clusters: Recognize DAV API answered ${status}. Is the Recognize app installed and enabled?`
        );
      }

      const requestedPath = new URL(url).pathname;
      const clusters = parseResponses(xml)
        .filter((r) => !isQueriedCollection(r, requestedPath))
        .map((r) => ({
          name: lastHrefSegment(hrefOf(r)),
          nbItems: tagContent(r, 'nbItems'),
        }));

      if (clusters.length === 0) {
        return text('No face clusters found. Recognize may not have analyzed any photos yet.');
      }

      const formatted = clusters
        .map((c) => `- **${c.name || '(unnamed)'}**${c.nbItems ? ` (${c.nbItems} photos)` : ''}`)
        .join('\n');
      return text(`Face clusters (${clusters.length}):\n\n${formatted}`);
    } catch (err) {
      return wrapError('listing face clusters', err);
    }
  },
};

// ---------------------------------------------------------------------------
// recognize_get_face_cluster
// ---------------------------------------------------------------------------

export const recognizeGetFaceClusterTool = {
  name: 'recognize_get_face_cluster',
  title: 'Get Face Cluster',
  annotations: {
    readOnlyHint: true,
    destructiveHint: false,
    idempotentHint: true,
    openWorldHint: false,
  },
  description:
    'List the photos in one face cluster: file IDs, file paths, capture dates and GPS coordinates where available. Use recognize_list_face_clusters to find the cluster names.',
  inputSchema: z.object({
    name: z
      .string()
      .describe('Cluster title or numeric ID, as listed by recognize_list_face_clusters'),
  }),
  handler: async (args: { name: string }) => {
    try {
      if (args.name.trim() === '' || args.name === '.' || args.name === '..') {
        return error(
          'Provide the cluster title or numeric ID, as listed by recognize_list_face_clusters.'
        );
      }
      const config = getNextcloudConfig();
      const url = `${config.url}${davPath('recognize', config.user, 'faces', args.name)}`;

      const { status, xml } = await recognizePropfind(url, FACE_PHOTO_PROPFIND, '1');
      if (status === 403 && xml.includes('X-Recognize-Api-Key')) {
        return apiKeyRequired(`Error getting face cluster "${args.name}"`);
      }
      if (status === 404) {
        return error(`Face cluster not found: ${args.name}`);
      }
      if (status !== 207 && status !== 200) {
        return error(`Error getting face cluster: Recognize DAV API answered ${status}`);
      }

      const requestedPath = new URL(url).pathname;
      const photos = parseResponses(xml)
        .filter((r) => !isQueriedCollection(r, requestedPath))
        .map((r) => ({
          fileId: tagContent(r, 'fileid'),
          file: tagContent(r, 'file-name'),
          realpath: tagContent(r, 'realpath'),
          dateTaken: tagContent(r, 'metadata-photos-original_date_time'),
          gps: tagContent(r, 'metadata-photos-gps'),
        }));

      if (photos.length === 0) {
        return text(`Face cluster "${args.name}" has no photos.`);
      }

      const formatted = photos
        .map((p) => {
          const lines = [
            `- File ID: ${p.fileId || '?'} — ${userPath(p.realpath, p.file, config.user) || p.file || '?'}`,
            ...photoDetailLines(p),
          ];
          return lines.join('\n');
        })
        .join('\n');

      return text(`Photos in face cluster "${args.name}" (${photos.length}):\n\n${formatted}`);
    } catch (err) {
      return wrapError(`getting face cluster "${args.name}"`, err);
    }
  },
};

// ---------------------------------------------------------------------------
// recognize_get_file_faces
// ---------------------------------------------------------------------------

interface FaceDetection {
  id: number;
  clusterId?: number | null;
  title?: string | null;
}

export const recognizeGetFileFacesTool = {
  name: 'recognize_get_file_faces',
  title: 'Get File Face Detections',
  annotations: {
    readOnlyHint: true,
    destructiveHint: false,
    idempotentHint: true,
    openWorldHint: false,
  },
  description:
    'List the faces Recognize has detected in one photo, with the face cluster (person) each detection belongs to.',
  inputSchema: z.object({
    path: z.string().describe('File path in Nextcloud (e.g., "/Photos/sunset.jpg")'),
  }),
  handler: async (args: { path: string }) => {
    try {
      const config = getNextcloudConfig();
      const normalizedPath = args.path.startsWith('/') ? args.path : `/${args.path}`;
      const url = `${config.url}${davPath('files', config.user)}/${davFilePath(normalizedPath)}`;

      const { status, xml } = await recognizePropfind(url, FILE_FACES_PROPFIND, '0');
      if (status === 404) {
        return error(`File not found: ${args.path}`);
      }
      if (status !== 207 && status !== 200) {
        return error(`Error getting face detections: DAV API answered ${status}`);
      }

      const raw = tagContent(xml, 'face-detections');
      if (!raw) {
        return text('No faces recognized in this photo. Recognize may not have analyzed it yet.');
      }

      let detections: FaceDetection[] = [];
      try {
        const parsed = JSON.parse(raw) as unknown;
        if (Array.isArray(parsed)) detections = parsed as FaceDetection[];
      } catch {
        return error('Error getting face detections: unreadable face-detections property');
      }

      if (detections.length === 0) {
        return text('No faces recognized in this photo. Recognize may not have analyzed it yet.');
      }

      const formatted = detections
        .map((d) =>
          d.clusterId !== null && d.clusterId !== undefined && d.clusterId >= 0
            ? `- **${d.title || '(untitled cluster)'}** (cluster ${d.clusterId}, detection ${d.id})`
            : `- Face not assigned to a cluster (detection ${d.id})`
        )
        .join('\n');
      return text(`Faces recognized in ${normalizedPath} (${detections.length}):\n\n${formatted}`);
    } catch (err) {
      return wrapError(`getting face detections for "${args.path}"`, err);
    }
  },
};

// ---------------------------------------------------------------------------
// recognize_list_unassigned_faces
// ---------------------------------------------------------------------------

export const recognizeListUnassignedFacesTool = {
  name: 'recognize_list_unassigned_faces',
  title: 'List Unassigned Faces',
  annotations: {
    readOnlyHint: true,
    destructiveHint: false,
    idempotentHint: true,
    openWorldHint: false,
  },
  description:
    'List the face detections that sit outside every face cluster: faces Recognize could not group with any person, and faces whose cluster was deleted. Each comes with its file, date taken and GPS where available, so the person can be identified. Assigning a face to a cluster is a separate operation this tool does not perform.',
  inputSchema: z.object({
    limit: z
      .number()
      .int()
      .min(1)
      .max(500)
      .optional()
      .describe('Max detections to return (default 50)'),
  }),
  handler: async (args: { limit?: number }) => {
    try {
      const config = getNextcloudConfig();
      const url = `${config.url}${davPath('recognize', config.user, 'unassigned-faces')}`;

      const { status, xml } = await recognizePropfind(url, FACE_PHOTO_PROPFIND, '1');
      if (status === 403 && xml.includes('X-Recognize-Api-Key')) {
        return apiKeyRequired('Error listing unassigned faces');
      }
      if (status !== 207 && status !== 200) {
        return error(
          `Error listing unassigned faces: Recognize DAV API answered ${status}. Is the Recognize app installed and enabled?`
        );
      }

      const requestedPath = new URL(url).pathname;
      const detections = parseResponses(xml)
        .filter((r) => !isQueriedCollection(r, requestedPath))
        .map((r) => ({
          name: lastHrefSegment(hrefOf(r)),
          fileId: tagContent(r, 'fileid'),
          file: tagContent(r, 'file-name'),
          realpath: tagContent(r, 'realpath'),
          dateTaken: tagContent(r, 'metadata-photos-original_date_time'),
          gps: tagContent(r, 'metadata-photos-gps'),
        }));

      if (detections.length === 0) {
        return text(
          'No unassigned face detections: every face Recognize detected belongs to a cluster.'
        );
      }

      const limit = args.limit ?? 50;
      const shown = detections.slice(0, limit);
      const note = detections.length > shown.length ? `; showing the first ${shown.length}` : '';
      const formatted = shown
        .map((d) => {
          const detectionId = d.name.split('-')[0] || '?';
          const lines = [
            `- Detection ${detectionId} — File ID: ${d.fileId || '?'} — ${
              userPath(d.realpath, d.file, config.user) || d.file || '?'
            }`,
            ...photoDetailLines(d),
          ];
          return lines.join('\n');
        })
        .join('\n');

      return text(`Unassigned face detections (${detections.length}${note}):\n\n${formatted}`);
    } catch (err) {
      return wrapError('listing unassigned faces', err);
    }
  },
};

// ---------------------------------------------------------------------------
// recognize_rename_face_cluster
// ---------------------------------------------------------------------------

export const recognizeRenameFaceClusterTool = {
  name: 'recognize_rename_face_cluster',
  title: 'Rename Face Cluster',
  annotations: {
    readOnlyHint: false,
    destructiveHint: true,
    idempotentHint: true,
    openWorldHint: false,
  },
  description:
    'Rename a face cluster: give the person Recognize grouped a name, so the other cluster tools become usable. Until a cluster is named, recognize_list_face_clusters lists it under its numeric ID. The cluster, its photos and their face detections are not touched otherwise.',
  inputSchema: z.object({
    name: z
      .string()
      .describe('Current cluster title or numeric ID, as listed by recognize_list_face_clusters'),
    newName: z.string().describe('New title for the cluster'),
  }),
  handler: async (args: { name: string; newName: string }) => {
    try {
      if (args.name.trim() === '' || args.newName.trim() === '') {
        return error('Provide both the current cluster name and the new name.');
      }
      // Titles become the URL segment of the cluster, so a slash never made a
      // valid name: Recognize itself only ever sets basename($name).
      if (args.name.includes('/') || args.newName.includes('/')) {
        return error('Cluster names cannot contain "/".');
      }
      // Upstream refuses numeric titles when a cluster is created, because
      // the numeric ID is how an unnamed cluster is addressed; a numeric
      // title would be ambiguous to resolve.
      if (/^[0-9]+$/.test(args.newName)) {
        return error(
          'Cluster names cannot be purely numeric: an unnamed cluster is already listed under its numeric ID.'
        );
      }

      const config = getNextcloudConfig();
      const sourceUrl = `${config.url}${davPath('recognize', config.user, 'faces', args.name)}`;
      const destUrl = `${config.url}${davPath('recognize', config.user, 'faces', args.newName)}`;

      // A rename in the faces collection is a MOVE within the same parent
      // (Sabre's Tree::move turns it into FaceRoot::setName), as with photo
      // album renames.
      const response = await fetchCalDAV(sourceUrl, {
        method: 'MOVE',
        headers: { Destination: destUrl, Overwrite: 'F' },
      });

      if (response.status === 403) {
        const body = await response.text();
        if (body.includes('X-Recognize-Api-Key')) {
          return apiKeyRequired(`Error renaming face cluster "${args.name}"`);
        }
        if (body.includes('duplicate') || body.includes('already exists')) {
          return error(`A cluster named "${args.newName}" already exists.`);
        }
        return error(`Error renaming face cluster: ${body.trim() || response.statusText}`);
      }
      if (response.status === 404) {
        return error(`Face cluster not found: ${args.name}`);
      }
      if (response.status === 412) {
        return error(`A cluster named "${args.newName}" already exists.`);
      }
      if (response.status >= 200 && response.status < 300) {
        return text(`Face cluster renamed from "${args.name}" to "${args.newName}".`);
      }
      const body = await response.text();
      return error(
        `Error renaming face cluster: ${response.status} ${response.statusText}\n${body}`
      );
    } catch (err) {
      return wrapError(`renaming face cluster "${args.name}"`, err);
    }
  },
};

// ---------------------------------------------------------------------------
// recognize_merge_face_clusters
// ---------------------------------------------------------------------------

export const recognizeMergeFaceClustersTool = {
  name: 'recognize_merge_face_clusters',
  title: 'Merge Face Clusters',
  annotations: {
    readOnlyHint: false,
    destructiveHint: true,
    idempotentHint: false,
    openWorldHint: false,
  },
  description:
    'Merge two face clusters that hold photos of the same person: every face detection moves from the source cluster to the target, and only once the source is confirmed empty is it deleted. The target keeps its name and its photos. A merge that cannot move everything reports what moved, what failed, and keeps the source cluster.',
  inputSchema: z.object({
    source: z
      .string()
      .describe('Cluster to merge away: its photos move and it is deleted once empty'),
    target: z.string().describe('Cluster that receives the photos and keeps its name'),
  }),
  handler: async (args: { source: string; target: string }) => {
    try {
      if (args.source.trim() === '' || args.target.trim() === '') {
        return error('Provide both the source and the target cluster.');
      }
      if (args.source.includes('/') || args.target.includes('/')) {
        return error('Cluster names cannot contain "/".');
      }
      if (args.source === args.target) {
        return error('The source and the target are the same cluster.');
      }

      const config = getNextcloudConfig();
      const sourceUrl = `${config.url}${davPath('recognize', config.user, 'faces', args.source)}`;
      const targetUrl = `${config.url}${davPath('recognize', config.user, 'faces', args.target)}`;
      const sourcePath = new URL(sourceUrl).pathname;

      // A merge is a MOVE of every photo from one cluster into the other,
      // then a DELETE of the emptied source — the same WebDAV calls the
      // Photos app's "Merge with a different person" makes.
      const list = await recognizePropfind(sourceUrl, FACE_PHOTO_PROPFIND, '1');
      if (list.status === 403 && list.xml.includes('X-Recognize-Api-Key')) {
        return apiKeyRequired(`Error merging "${args.source}" into "${args.target}"`);
      }
      if (list.status === 404) {
        return error(`Face cluster not found: ${args.source}`);
      }
      if (list.status !== 207 && list.status !== 200) {
        return error(
          `Error merging face clusters: Recognize DAV API answered ${list.status}. Is the Recognize app installed and enabled?`
        );
      }

      const photoNames = parseResponses(list.xml)
        .filter((r) => !isQueriedCollection(r, sourcePath))
        .map((r) => lastHrefSegment(hrefOf(r)));

      // Fail fast on a target that does not exist: without this, every MOVE
      // would fail one by one instead.
      const targetCheck = await recognizePropfind(targetUrl, CLUSTERS_PROPFIND, '0');
      if (targetCheck.status === 403 && targetCheck.xml.includes('X-Recognize-Api-Key')) {
        return apiKeyRequired(`Error merging "${args.source}" into "${args.target}"`);
      }
      if (targetCheck.status === 404) {
        return error(`Face cluster not found: ${args.target}`);
      }
      if (targetCheck.status !== 207 && targetCheck.status !== 200) {
        return error(
          `Error merging face clusters: the target cluster could not be read (status ${targetCheck.status}).`
        );
      }

      if (photoNames.length === 0) {
        const del = await fetchCalDAV(sourceUrl, { method: 'DELETE' });
        if (!del.ok) {
          return error(
            `"${args.source}" was already empty, but deleting it failed: ${del.status} ${del.statusText}.`
          );
        }
        return text(`"${args.source}" was already empty; the cluster was deleted.`);
      }

      const failures: string[] = [];
      let moved = 0;
      for (const photo of photoNames) {
        const move = await fetchCalDAV(`${sourceUrl}/${davSegment(photo)}`, {
          method: 'MOVE',
          headers: {
            Destination: `${targetUrl}/${davSegment(photo)}`,
            Overwrite: 'F',
          },
        });
        if (move.status >= 200 && move.status < 300) {
          moved++;
          continue;
        }
        if (move.status === 403) {
          const body = await move.text();
          if (body.includes('X-Recognize-Api-Key')) {
            return apiKeyRequired(
              `Merge incomplete: ${moved} of ${photoNames.length} photo(s) moved to "${args.target}" before the gate stopped it`
            );
          }
          failures.push(`${photo}: ${body.trim() || move.statusText}`);
          continue;
        }
        failures.push(`${photo}: ${move.status} ${move.statusText}`);
      }

      // Never delete a cluster that still holds photos: re-read it and only
      // delete on a confirmed empty listing.
      const verify = await recognizePropfind(sourceUrl, FACE_PHOTO_PROPFIND, '1');
      let remaining = -1;
      if (verify.status === 207 || verify.status === 200) {
        remaining = parseResponses(verify.xml).filter(
          (r) => !isQueriedCollection(r, sourcePath)
        ).length;
      }

      if (failures.length > 0 || remaining !== 0) {
        const detail =
          failures.length > 0
            ? `Failed to move:\n${failures.map((f) => `- ${f}`).join('\n')}`
            : `The source cluster could not be re-read to confirm it is empty (status ${verify.status}).`;
        return error(
          `Merge incomplete: ${moved} of ${photoNames.length} photo(s) moved to "${args.target}". ` +
            `The source cluster "${args.source}" was kept${
              remaining > 0 ? ` with ${remaining} photo(s) still in it` : ''
            }. ${detail}`
        );
      }

      const del = await fetchCalDAV(sourceUrl, { method: 'DELETE' });
      if (!del.ok) {
        return error(
          `All ${moved} photo(s) moved to "${args.target}", but deleting the emptied source cluster failed: ` +
            `${del.status} ${del.statusText}. The empty cluster still exists, hidden from listings.`
        );
      }

      return text(
        `Merged "${args.source}" into "${args.target}": ${moved} photo(s) moved, source cluster deleted.`
      );
    } catch (err) {
      return wrapError(`merging "${args.source}" into "${args.target}"`, err);
    }
  },
};

// ---------------------------------------------------------------------------
// Export
// ---------------------------------------------------------------------------

export const recognizeTools = [
  recognizeListFaceClustersTool,
  recognizeGetFaceClusterTool,
  recognizeGetFileFacesTool,
  recognizeListUnassignedFacesTool,
  recognizeRenameFaceClusterTool,
  recognizeMergeFaceClustersTool,
];

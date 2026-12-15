// SPDX-License-Identifier: MIT

import { describe, it, expect, vi, beforeEach } from 'vitest';

// Mock the CalDAV client module
const mockFetchCalDAV = vi.fn();
vi.mock('../client/caldav.js', () => ({
  fetchCalDAV: (...args: unknown[]) => mockFetchCalDAV(...args),
  nsTagContent: (localName: string) =>
    new RegExp(
      `<(?:[a-zA-Z][a-zA-Z0-9]*:)?${localName}[^>]*>([\\s\\S]*?)</(?:[a-zA-Z][a-zA-Z0-9]*:)?${localName}>`
    ),
  decodeXmlEntities: (text: string) =>
    text
      .replace(/&quot;/g, '"')
      .replace(/&apos;/g, "'")
      .replace(/&lt;/g, '<')
      .replace(/&gt;/g, '>')
      .replace(/&amp;/g, '&'),
  encodeXmlEntities: (text: string) =>
    text
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;')
      .replace(/'/g, '&apos;'),
}));

function mockResponse(status: number, body: string, statusText = 'OK'): Response {
  return {
    ok: status >= 200 && status < 300,
    status,
    statusText,
    text: async () => body,
    headers: new Headers(),
  } as unknown as Response;
}

const FACES_ROOT = '/remote.php/dav/recognize/admin/faces/';

function clusterResponse(name: string, nbItems: string | null): string {
  return `  <d:response>
    <d:href>${FACES_ROOT}${name}/</d:href>
    <d:propstat><d:prop>
      <d:resourcetype><d:collection/></d:resourcetype>
      ${nbItems === null ? '' : `<nc:nbItems>${nbItems}</nc:nbItems>`}
    </d:prop><d:status>HTTP/1.1 200 OK</d:status></d:propstat>
  </d:response>`;
}

function multistatus(responses: string, rootHref: string = FACES_ROOT): string {
  return `<?xml version="1.0"?>
<d:multistatus xmlns:d="DAV:" xmlns:oc="http://owncloud.org/ns" xmlns:nc="http://nextcloud.org/ns">
  <d:response>
    <d:href>${rootHref}</d:href>
    <d:propstat><d:prop></d:prop><d:status>HTTP/1.1 200 OK</d:status></d:propstat>
  </d:response>
${responses}
</d:multistatus>`;
}

describe('Recognize Tools', () => {
  beforeEach(() => {
    vi.clearAllMocks();
    process.env.NEXTCLOUD_URL = 'https://cloud.example.com';
    process.env.NEXTCLOUD_USER = 'admin';
    process.env.NEXTCLOUD_PASSWORD = 'testpass';
  });

  // -------------------------------------------------------------------------
  // recognize_list_face_clusters
  // -------------------------------------------------------------------------

  describe('recognize_list_face_clusters', () => {
    it('should return formatted clusters list', async () => {
      const xml = multistatus(clusterResponse('Alice', '12') + clusterResponse('Bob', '7'));
      mockFetchCalDAV.mockResolvedValue(mockResponse(207, xml));

      const { recognizeTools } = await import('../tools/apps/recognize.js');
      const tool = recognizeTools.find((t) => t.name === 'recognize_list_face_clusters')!;
      const result = await tool.handler({});

      expect(result.content[0].text).toContain('Face clusters (2)');
      expect(result.content[0].text).toContain('**Alice** (12 photos)');
      expect(result.content[0].text).toContain('**Bob** (7 photos)');
      expect(mockFetchCalDAV).toHaveBeenCalledWith(
        'https://cloud.example.com/remote.php/dav/recognize/admin/faces',
        {
          method: 'PROPFIND',
          body: expect.stringContaining('nbItems'),
          headers: { Depth: '1' },
        }
      );
    });

    it('should list an untitled cluster under its numeric ID', async () => {
      const xml = multistatus(clusterResponse('5', '2'));
      mockFetchCalDAV.mockResolvedValue(mockResponse(207, xml));

      const { recognizeTools } = await import('../tools/apps/recognize.js');
      const tool = recognizeTools.find((t) => t.name === 'recognize_list_face_clusters')!;
      const result = await tool.handler({});

      expect(result.content[0].text).toContain('**5** (2 photos)');
    });

    it('should handle no clusters', async () => {
      mockFetchCalDAV.mockResolvedValue(mockResponse(207, multistatus('')));

      const { recognizeTools } = await import('../tools/apps/recognize.js');
      const tool = recognizeTools.find((t) => t.name === 'recognize_list_face_clusters')!;
      const result = await tool.handler({});

      expect(result.content[0].text).toContain('No face clusters found');
    });

    it('should explain the API-key 403 and what lifting the gate opens', async () => {
      mockFetchCalDAV.mockResolvedValue(
        mockResponse(
          403,
          '<?xml version="1.0"?><d:error xmlns:d="DAV:" xmlns:s="http://sabredav.org/ns">You must provide a valid X-Recognize-Api-Key</d:error>',
          'Forbidden'
        )
      );

      const { recognizeTools } = await import('../tools/apps/recognize.js');
      const tool = recognizeTools.find((t) => t.name === 'recognize_list_face_clusters')!;
      const result = await tool.handler({});

      expect(result.isError).toBe(true);
      expect(result.content[0].text).toContain("the app's require_api_key config value");
      expect(result.content[0].text).toContain('every WebDAV client on the instance');
    });

    it('should report when the DAV collection is missing', async () => {
      mockFetchCalDAV.mockResolvedValue(mockResponse(404, 'Not found', 'Not Found'));

      const { recognizeTools } = await import('../tools/apps/recognize.js');
      const tool = recognizeTools.find((t) => t.name === 'recognize_list_face_clusters')!;
      const result = await tool.handler({});

      expect(result.isError).toBe(true);
      expect(result.content[0].text).toContain('installed and enabled');
    });

    it('should handle request errors', async () => {
      mockFetchCalDAV.mockRejectedValue(new Error('fetch failed'));

      const { recognizeTools } = await import('../tools/apps/recognize.js');
      const tool = recognizeTools.find((t) => t.name === 'recognize_list_face_clusters')!;
      const result = await tool.handler({});

      expect(result.isError).toBe(true);
      expect(result.content[0].text).toContain('Error listing face clusters');
    });
  });

  // -------------------------------------------------------------------------
  // recognize_get_face_cluster
  // -------------------------------------------------------------------------

  function photoResponse(
    name: string,
    props: { fileId?: string; file?: string; realpath?: string; dateTaken?: string; gps?: string }
  ): string {
    return `  <d:response>
    <d:href>${FACES_ROOT}Alice/${name}</d:href>
    <d:propstat><d:prop>
      <d:resourcetype/>
      ${props.fileId ? `<oc:fileid>${props.fileId}</oc:fileid>` : ''}
      ${props.file ? `<nc:file-name>${props.file}</nc:file-name>` : ''}
      ${props.realpath ? `<nc:realpath>${props.realpath}</nc:realpath>` : ''}
      ${props.dateTaken ? `<nc:metadata-photos-original_date_time>${props.dateTaken}</nc:metadata-photos-original_date_time>` : ''}
      ${props.gps ? `<nc:metadata-photos-gps>${props.gps}</nc:metadata-photos-gps>` : ''}
    </d:prop><d:status>HTTP/1.1 200 OK</d:status></d:propstat>
  </d:response>`;
  }

  describe('recognize_get_face_cluster', () => {
    it('should list photos with file IDs, paths, dates and GPS', async () => {
      const xml = multistatus(
        photoResponse('345-IMG_1.jpg', {
          fileId: '101',
          file: 'IMG_1.jpg',
          realpath: '/admin/files/Photos/IMG_1.jpg',
          dateTaken: '1751328000',
          gps: '{&quot;latitude&quot;:48.8566,&quot;longitude&quot;:2.3522}',
        }) +
          photoResponse('346-IMG_2.jpg', {
            fileId: '102',
            file: 'IMG_2.jpg',
            realpath: '/admin/files/Photos/IMG_2.jpg',
          }),
        `${FACES_ROOT}Alice/`
      );
      mockFetchCalDAV.mockResolvedValue(mockResponse(207, xml));

      const { recognizeTools } = await import('../tools/apps/recognize.js');
      const tool = recognizeTools.find((t) => t.name === 'recognize_get_face_cluster')!;
      const result = await tool.handler({ name: 'Alice' });

      const out = result.content[0].text as string;
      expect(out).toContain('Photos in face cluster "Alice" (2)');
      expect(out).toContain('File ID: 101 — /Photos/IMG_1.jpg');
      expect(out).toContain('Taken: ' + new Date(1751328000 * 1000).toISOString());
      expect(out).toContain('GPS: 48.8566, 2.3522');
      expect(out).toContain('File ID: 102 — /Photos/IMG_2.jpg');
      expect(out.match(/Taken:/g)?.length).toBe(1);
      expect(out).not.toContain('GPS: undefined');
    });

    it('should url-encode the cluster name', async () => {
      mockFetchCalDAV.mockResolvedValue(
        mockResponse(207, multistatus('', `${FACES_ROOT}Jean%20Pierre/`))
      );

      const { recognizeTools } = await import('../tools/apps/recognize.js');
      const tool = recognizeTools.find((t) => t.name === 'recognize_get_face_cluster')!;
      await tool.handler({ name: 'Jean Pierre' });

      expect(mockFetchCalDAV).toHaveBeenCalledWith(
        'https://cloud.example.com/remote.php/dav/recognize/admin/faces/Jean%20Pierre',
        expect.objectContaining({ method: 'PROPFIND' })
      );
    });

    it('should handle a missing cluster', async () => {
      mockFetchCalDAV.mockResolvedValue(mockResponse(404, 'Not found', 'Not Found'));

      const { recognizeTools } = await import('../tools/apps/recognize.js');
      const tool = recognizeTools.find((t) => t.name === 'recognize_get_face_cluster')!;
      const result = await tool.handler({ name: 'Nobody' });

      expect(result.isError).toBe(true);
      expect(result.content[0].text).toContain('Face cluster not found: Nobody');
    });

    it('should explain the API-key 403 and what lifting the gate opens', async () => {
      mockFetchCalDAV.mockResolvedValue(
        mockResponse(403, 'You must provide a valid X-Recognize-Api-Key', 'Forbidden')
      );

      const { recognizeTools } = await import('../tools/apps/recognize.js');
      const tool = recognizeTools.find((t) => t.name === 'recognize_get_face_cluster')!;
      const result = await tool.handler({ name: 'Alice' });

      expect(result.isError).toBe(true);
      expect(result.content[0].text).toContain('require_api_key');
    });

    it('should reject empty, dot and dot-dot names', async () => {
      const { recognizeTools } = await import('../tools/apps/recognize.js');
      const tool = recognizeTools.find((t) => t.name === 'recognize_get_face_cluster')!;

      for (const name of ['', '  ', '.', '..']) {
        const result = await tool.handler({ name });
        expect(result.isError).toBe(true);
        expect(result.content[0].text).toContain('Provide the cluster title or numeric ID');
      }
      expect(mockFetchCalDAV).not.toHaveBeenCalled();
    });
  });

  // -------------------------------------------------------------------------
  // recognize_get_file_faces
  // -------------------------------------------------------------------------

  function fileResponse(detections: string | null): string {
    return `<?xml version="1.0"?>
<d:multistatus xmlns:d="DAV:" xmlns:oc="http://owncloud.org/ns" xmlns:nc="http://nextcloud.org/ns">
  <d:response>
    <d:href>/remote.php/dav/files/admin/Photos/sunset.jpg</d:href>
    <d:propstat><d:prop>
      ${detections === null ? '' : `<nc:face-detections>${detections}</nc:face-detections>`}
    </d:prop><d:status>HTTP/1.1 200 OK</d:status></d:propstat>
  </d:response>
</d:multistatus>`;
  }

  describe('recognize_get_file_faces', () => {
    it('should list detections with cluster titles', async () => {
      // Upstream marks a rejected or unassigned detection with clusterId -1
      // (FaceDetectionMapper::findRejectedByUserId), never with null here
      const detections =
        '[{&quot;id&quot;:345,&quot;userId&quot;:&quot;admin&quot;,&quot;fileId&quot;:101,&quot;x&quot;:10,&quot;y&quot;:20,&quot;height&quot;:30,&quot;width&quot;:40,&quot;clusterId&quot;:12,&quot;title&quot;:&quot;Alice&quot;},' +
        '{&quot;id&quot;:346,&quot;userId&quot;:&quot;admin&quot;,&quot;fileId&quot;:101,&quot;x&quot;:50,&quot;y&quot;:60,&quot;height&quot;:70,&quot;width&quot;:80,&quot;clusterId&quot;:-1,&quot;title&quot;:null}]';
      mockFetchCalDAV.mockResolvedValue(mockResponse(207, fileResponse(detections)));

      const { recognizeTools } = await import('../tools/apps/recognize.js');
      const tool = recognizeTools.find((t) => t.name === 'recognize_get_file_faces')!;
      const result = await tool.handler({ path: '/Photos/sunset.jpg' });

      const out = result.content[0].text as string;
      expect(out).toContain('Faces recognized in /Photos/sunset.jpg (2)');
      expect(out).toContain('**Alice** (cluster 12, detection 345)');
      expect(out).toContain('Face not assigned to a cluster (detection 346)');
    });

    it('should name an untitled cluster by its id', async () => {
      const detections =
        '[{&quot;id&quot;:350,&quot;clusterId&quot;:5,&quot;title&quot;:&quot;&quot;}]';
      mockFetchCalDAV.mockResolvedValue(mockResponse(207, fileResponse(detections)));

      const { recognizeTools } = await import('../tools/apps/recognize.js');
      const tool = recognizeTools.find((t) => t.name === 'recognize_get_file_faces')!;
      const result = await tool.handler({ path: '/Photos/sunset.jpg' });

      expect(result.content[0].text).toContain('**(untitled cluster)** (cluster 5, detection 350)');
    });

    it('should say so when no faces were detected', async () => {
      mockFetchCalDAV.mockResolvedValue(mockResponse(207, fileResponse('[]')));

      const { recognizeTools } = await import('../tools/apps/recognize.js');
      const tool = recognizeTools.find((t) => t.name === 'recognize_get_file_faces')!;
      const result = await tool.handler({ path: '/Photos/sunset.jpg' });

      expect(result.content[0].text).toContain('No faces recognized in this photo');
    });

    it('should handle a missing face-detections property', async () => {
      mockFetchCalDAV.mockResolvedValue(mockResponse(207, fileResponse(null)));

      const { recognizeTools } = await import('../tools/apps/recognize.js');
      const tool = recognizeTools.find((t) => t.name === 'recognize_get_file_faces')!;
      const result = await tool.handler({ path: '/Photos/sunset.jpg' });

      expect(result.content[0].text).toContain('No faces recognized in this photo');
    });

    it('should handle a missing file', async () => {
      mockFetchCalDAV.mockResolvedValue(mockResponse(404, 'Not found', 'Not Found'));

      const { recognizeTools } = await import('../tools/apps/recognize.js');
      const tool = recognizeTools.find((t) => t.name === 'recognize_get_file_faces')!;
      const result = await tool.handler({ path: '/Photos/missing.jpg' });

      expect(result.isError).toBe(true);
      expect(result.content[0].text).toContain('File not found: /Photos/missing.jpg');
    });
  });

  // -------------------------------------------------------------------------
  // recognize_list_unassigned_faces
  // -------------------------------------------------------------------------

  const UNASSIGNED_ROOT = '/remote.php/dav/recognize/admin/unassigned-faces/';

  function unassignedResponse(
    name: string,
    props: { fileId?: string; file?: string; realpath?: string; dateTaken?: string; gps?: string }
  ): string {
    return `  <d:response>
    <d:href>${UNASSIGNED_ROOT}${name}</d:href>
    <d:propstat><d:prop>
      ${props.fileId ? `<oc:fileid>${props.fileId}</oc:fileid>` : ''}
      ${props.file ? `<nc:file-name>${props.file}</nc:file-name>` : ''}
      ${props.realpath ? `<nc:realpath>${props.realpath}</nc:realpath>` : ''}
      ${props.dateTaken ? `<nc:metadata-photos-original_date_time>${props.dateTaken}</nc:metadata-photos-original_date_time>` : ''}
      ${props.gps ? `<nc:metadata-photos-gps>${props.gps}</nc:metadata-photos-gps>` : ''}
    </d:prop><d:status>HTTP/1.1 200 OK</d:status></d:propstat>
  </d:response>`;
  }

  describe('recognize_list_unassigned_faces', () => {
    it('should list unassigned detections with their files, dates and GPS', async () => {
      const xml = multistatus(
        unassignedResponse('345-IMG_1.jpg', {
          fileId: '101',
          file: 'IMG_1.jpg',
          realpath: '/admin/files/Photos/IMG_1.jpg',
          dateTaken: '1751328000',
          gps: '{&quot;latitude&quot;:48.8566,&quot;longitude&quot;:2.3522}',
        }) +
          unassignedResponse('346-IMG_2.jpg', {
            fileId: '102',
            file: 'IMG_2.jpg',
            realpath: '/admin/files/Photos/IMG_2.jpg',
          }),
        UNASSIGNED_ROOT
      );
      mockFetchCalDAV.mockResolvedValue(mockResponse(207, xml));

      const { recognizeTools } = await import('../tools/apps/recognize.js');
      const tool = recognizeTools.find((t) => t.name === 'recognize_list_unassigned_faces')!;
      const result = await tool.handler({});

      const out = result.content[0].text as string;
      expect(out).toContain('Unassigned face detections (2)');
      expect(out).toContain('Detection 345 — File ID: 101 — /Photos/IMG_1.jpg');
      expect(out).toContain('Taken: ' + new Date(1751328000 * 1000).toISOString());
      expect(out).toContain('GPS: 48.8566, 2.3522');
      expect(out).toContain('Detection 346 — File ID: 102 — /Photos/IMG_2.jpg');
      expect(mockFetchCalDAV).toHaveBeenCalledWith(
        'https://cloud.example.com/remote.php/dav/recognize/admin/unassigned-faces',
        {
          method: 'PROPFIND',
          body: expect.stringContaining('fileid'),
          headers: { Depth: '1' },
        }
      );
    });

    it('should announce truncation beyond the limit', async () => {
      const xml = multistatus(
        unassignedResponse('345-a.jpg', { fileId: '101', file: 'a.jpg' }) +
          unassignedResponse('346-b.jpg', { fileId: '102', file: 'b.jpg' }) +
          unassignedResponse('347-c.jpg', { fileId: '103', file: 'c.jpg' }),
        UNASSIGNED_ROOT
      );
      mockFetchCalDAV.mockResolvedValue(mockResponse(207, xml));

      const { recognizeTools } = await import('../tools/apps/recognize.js');
      const tool = recognizeTools.find((t) => t.name === 'recognize_list_unassigned_faces')!;
      const result = await tool.handler({ limit: 2 });

      const out = result.content[0].text as string;
      expect(out).toContain('Unassigned face detections (3; showing the first 2)');
      expect(out).not.toContain('347-c.jpg');
    });

    it('should bound the limit in the schema', async () => {
      const { recognizeTools } = await import('../tools/apps/recognize.js');
      const tool = recognizeTools.find((t) => t.name === 'recognize_list_unassigned_faces')!;

      expect(tool.inputSchema.safeParse({ limit: 501 }).success).toBe(false);
      expect(tool.inputSchema.safeParse({ limit: 0 }).success).toBe(false);
      expect(tool.inputSchema.safeParse({ limit: 500 }).success).toBe(true);
    });

    it('should report when every face is clustered', async () => {
      mockFetchCalDAV.mockResolvedValue(mockResponse(207, multistatus('', UNASSIGNED_ROOT)));

      const { recognizeTools } = await import('../tools/apps/recognize.js');
      const tool = recognizeTools.find((t) => t.name === 'recognize_list_unassigned_faces')!;
      const result = await tool.handler({});

      expect(result.content[0].text).toContain('No unassigned face detections');
    });

    it('should explain the API-key 403 and what lifting the gate opens', async () => {
      mockFetchCalDAV.mockResolvedValue(
        mockResponse(403, 'You must provide a valid X-Recognize-Api-Key', 'Forbidden')
      );

      const { recognizeTools } = await import('../tools/apps/recognize.js');
      const tool = recognizeTools.find((t) => t.name === 'recognize_list_unassigned_faces')!;
      const result = await tool.handler({});

      expect(result.isError).toBe(true);
      expect(result.content[0].text).toContain("the app's require_api_key config value");
    });

    it('should report when the DAV collection is missing', async () => {
      mockFetchCalDAV.mockResolvedValue(mockResponse(404, 'Not found', 'Not Found'));

      const { recognizeTools } = await import('../tools/apps/recognize.js');
      const tool = recognizeTools.find((t) => t.name === 'recognize_list_unassigned_faces')!;
      const result = await tool.handler({});

      expect(result.isError).toBe(true);
      expect(result.content[0].text).toContain('installed and enabled');
    });

    it('should handle request errors', async () => {
      mockFetchCalDAV.mockRejectedValue(new Error('fetch failed'));

      const { recognizeTools } = await import('../tools/apps/recognize.js');
      const tool = recognizeTools.find((t) => t.name === 'recognize_list_unassigned_faces')!;
      const result = await tool.handler({});

      expect(result.isError).toBe(true);
      expect(result.content[0].text).toContain('Error listing unassigned faces');
    });
  });

  // -------------------------------------------------------------------------
  // recognize_rename_face_cluster
  // -------------------------------------------------------------------------

  describe('recognize_rename_face_cluster', () => {
    it('should rename a cluster with a MOVE within the faces collection', async () => {
      mockFetchCalDAV.mockResolvedValue(mockResponse(201, '', 'Created'));

      const { recognizeTools } = await import('../tools/apps/recognize.js');
      const tool = recognizeTools.find((t) => t.name === 'recognize_rename_face_cluster')!;
      const result = await tool.handler({ name: '5', newName: 'Alice' });

      expect(result.content[0].text).toContain('Face cluster renamed from "5" to "Alice".');
      expect(mockFetchCalDAV).toHaveBeenCalledWith(
        'https://cloud.example.com/remote.php/dav/recognize/admin/faces/5',
        {
          method: 'MOVE',
          headers: {
            Destination: 'https://cloud.example.com/remote.php/dav/recognize/admin/faces/Alice',
            Overwrite: 'F',
          },
        }
      );
    });

    it('should url-encode both names', async () => {
      mockFetchCalDAV.mockResolvedValue(mockResponse(201, '', 'Created'));

      const { recognizeTools } = await import('../tools/apps/recognize.js');
      const tool = recognizeTools.find((t) => t.name === 'recognize_rename_face_cluster')!;
      await tool.handler({ name: '5', newName: 'Jean Pierre' });

      expect(mockFetchCalDAV).toHaveBeenCalledWith(
        'https://cloud.example.com/remote.php/dav/recognize/admin/faces/5',
        {
          method: 'MOVE',
          headers: {
            Destination:
              'https://cloud.example.com/remote.php/dav/recognize/admin/faces/Jean%20Pierre',
            Overwrite: 'F',
          },
        }
      );
    });

    it('should report a name that is already taken', async () => {
      mockFetchCalDAV.mockResolvedValue(
        mockResponse(
          403,
          '<?xml version="1.0"?><d:error xmlns:d="DAV:">The target node already exists and cannot be overwritten</d:error>',
          'Forbidden'
        )
      );

      const { recognizeTools } = await import('../tools/apps/recognize.js');
      const tool = recognizeTools.find((t) => t.name === 'recognize_rename_face_cluster')!;
      const result = await tool.handler({ name: '5', newName: 'Alice' });

      expect(result.isError).toBe(true);
      expect(result.content[0].text).toContain('A cluster named "Alice" already exists.');
    });

    it('should treat 412 as a name that is taken', async () => {
      mockFetchCalDAV.mockResolvedValue(
        mockResponse(412, 'Precondition failed', 'Precondition Failed')
      );

      const { recognizeTools } = await import('../tools/apps/recognize.js');
      const tool = recognizeTools.find((t) => t.name === 'recognize_rename_face_cluster')!;
      const result = await tool.handler({ name: '5', newName: 'Alice' });

      expect(result.isError).toBe(true);
      expect(result.content[0].text).toContain('A cluster named "Alice" already exists.');
    });

    it('should explain the API-key 403 and what lifting the gate opens', async () => {
      mockFetchCalDAV.mockResolvedValue(
        mockResponse(403, 'You must provide a valid X-Recognize-Api-Key', 'Forbidden')
      );

      const { recognizeTools } = await import('../tools/apps/recognize.js');
      const tool = recognizeTools.find((t) => t.name === 'recognize_rename_face_cluster')!;
      const result = await tool.handler({ name: '5', newName: 'Alice' });

      expect(result.isError).toBe(true);
      expect(result.content[0].text).toContain("the app's require_api_key config value");
      expect(result.content[0].text).toContain('every WebDAV client on the instance');
    });

    it('should handle a missing cluster', async () => {
      mockFetchCalDAV.mockResolvedValue(mockResponse(404, 'Not found', 'Not Found'));

      const { recognizeTools } = await import('../tools/apps/recognize.js');
      const tool = recognizeTools.find((t) => t.name === 'recognize_rename_face_cluster')!;
      const result = await tool.handler({ name: 'Nobody', newName: 'Alice' });

      expect(result.isError).toBe(true);
      expect(result.content[0].text).toContain('Face cluster not found: Nobody');
    });

    it('should reject names with a slash or empty names', async () => {
      const { recognizeTools } = await import('../tools/apps/recognize.js');
      const tool = recognizeTools.find((t) => t.name === 'recognize_rename_face_cluster')!;

      const slash = await tool.handler({ name: 'Alice', newName: 'Al/ice' });
      expect(slash.isError).toBe(true);
      expect(slash.content[0].text).toContain('cannot contain');

      const empty = await tool.handler({ name: '  ', newName: 'Alice' });
      expect(empty.isError).toBe(true);
      expect(empty.content[0].text).toContain('Provide both');

      expect(mockFetchCalDAV).not.toHaveBeenCalled();
    });

    it('should refuse a purely numeric new name', async () => {
      const { recognizeTools } = await import('../tools/apps/recognize.js');
      const tool = recognizeTools.find((t) => t.name === 'recognize_rename_face_cluster')!;

      const result = await tool.handler({ name: 'Alice', newName: '42' });
      expect(result.isError).toBe(true);
      expect(result.content[0].text).toContain('cannot be purely numeric');
      expect(mockFetchCalDAV).not.toHaveBeenCalled();
    });

    it('should pass other errors through', async () => {
      mockFetchCalDAV.mockResolvedValue(
        mockResponse(507, 'Insufficient storage', 'Insufficient Storage')
      );

      const { recognizeTools } = await import('../tools/apps/recognize.js');
      const tool = recognizeTools.find((t) => t.name === 'recognize_rename_face_cluster')!;
      const result = await tool.handler({ name: '5', newName: 'Alice' });

      expect(result.isError).toBe(true);
      expect(result.content[0].text).toContain('Error renaming face cluster: 507');
    });

    it('should handle request errors', async () => {
      mockFetchCalDAV.mockRejectedValue(new Error('fetch failed'));

      const { recognizeTools } = await import('../tools/apps/recognize.js');
      const tool = recognizeTools.find((t) => t.name === 'recognize_rename_face_cluster')!;
      const result = await tool.handler({ name: '5', newName: 'Alice' });

      expect(result.isError).toBe(true);
      expect(result.content[0].text).toContain('Error renaming face cluster "5"');
    });
  });

  // -------------------------------------------------------------------------
  // recognize_merge_face_clusters
  // -------------------------------------------------------------------------

  describe('recognize_merge_face_clusters', () => {
    it('should move every photo into the target and delete the emptied source', async () => {
      const listXml = multistatus(
        photoResponse('345-IMG 1.jpg', { fileId: '101', file: 'IMG 1.jpg' }) +
          photoResponse('346-IMG_2.jpg', { fileId: '102', file: 'IMG_2.jpg' }),
        `${FACES_ROOT}Alice/`
      );
      const emptyXml = multistatus('', `${FACES_ROOT}Alice/`);
      const targetOk = mockResponse(207, multistatus('', `${FACES_ROOT}Bob/`));
      mockFetchCalDAV
        .mockResolvedValueOnce(mockResponse(207, listXml))
        .mockResolvedValueOnce(targetOk)
        .mockResolvedValueOnce(mockResponse(201, '', 'Created'))
        .mockResolvedValueOnce(mockResponse(201, '', 'Created'))
        .mockResolvedValueOnce(mockResponse(207, emptyXml))
        .mockResolvedValueOnce(mockResponse(204, '', 'No Content'));

      const { recognizeTools } = await import('../tools/apps/recognize.js');
      const tool = recognizeTools.find((t) => t.name === 'recognize_merge_face_clusters')!;
      const result = await tool.handler({ source: 'Alice', target: 'Bob' });

      expect(result.content[0].text).toContain(
        'Merged "Alice" into "Bob": 2 photo(s) moved, source cluster deleted.'
      );
      // The target is checked before the first move
      expect(mockFetchCalDAV).toHaveBeenNthCalledWith(
        2,
        'https://cloud.example.com/remote.php/dav/recognize/admin/faces/Bob',
        expect.objectContaining({ method: 'PROPFIND' })
      );
      // One MOVE per photo, from the source to the target, encoded as DAV segments
      expect(mockFetchCalDAV).toHaveBeenCalledWith(
        'https://cloud.example.com/remote.php/dav/recognize/admin/faces/Alice/345-IMG%201.jpg',
        {
          method: 'MOVE',
          headers: {
            Destination:
              'https://cloud.example.com/remote.php/dav/recognize/admin/faces/Bob/345-IMG%201.jpg',
            Overwrite: 'F',
          },
        }
      );
      expect(mockFetchCalDAV).toHaveBeenCalledWith(
        'https://cloud.example.com/remote.php/dav/recognize/admin/faces/Alice/346-IMG_2.jpg',
        {
          method: 'MOVE',
          headers: {
            Destination:
              'https://cloud.example.com/remote.php/dav/recognize/admin/faces/Bob/346-IMG_2.jpg',
            Overwrite: 'F',
          },
        }
      );
      // The source cluster is deleted only after the empty re-read
      expect(mockFetchCalDAV).toHaveBeenLastCalledWith(
        'https://cloud.example.com/remote.php/dav/recognize/admin/faces/Alice',
        { method: 'DELETE' }
      );
    });

    it('should fail fast when the target cluster is missing', async () => {
      const listXml = multistatus(
        photoResponse('345-IMG_1.jpg', { fileId: '101', file: 'IMG_1.jpg' }) +
          photoResponse('346-IMG_2.jpg', { fileId: '102', file: 'IMG_2.jpg' }),
        `${FACES_ROOT}Alice/`
      );
      mockFetchCalDAV
        .mockResolvedValueOnce(mockResponse(207, listXml))
        .mockResolvedValueOnce(mockResponse(404, 'Not found', 'Not Found'));

      const { recognizeTools } = await import('../tools/apps/recognize.js');
      const tool = recognizeTools.find((t) => t.name === 'recognize_merge_face_clusters')!;
      const result = await tool.handler({ source: 'Alice', target: 'Bob' });

      expect(result.isError).toBe(true);
      expect(result.content[0].text).toContain('Face cluster not found: Bob');
      const methods = mockFetchCalDAV.mock.calls.map((c) => (c[1] as { method?: string }).method);
      expect(methods).not.toContain('MOVE');
      expect(methods).not.toContain('DELETE');
    });

    it('should delete an already-empty source without moving anything', async () => {
      mockFetchCalDAV
        .mockResolvedValueOnce(mockResponse(207, multistatus('', `${FACES_ROOT}Alice/`)))
        .mockResolvedValueOnce(mockResponse(207, multistatus('', `${FACES_ROOT}Bob/`)))
        .mockResolvedValueOnce(mockResponse(204, '', 'No Content'));

      const { recognizeTools } = await import('../tools/apps/recognize.js');
      const tool = recognizeTools.find((t) => t.name === 'recognize_merge_face_clusters')!;
      const result = await tool.handler({ source: 'Alice', target: 'Bob' });

      expect(result.content[0].text).toContain(
        '"Alice" was already empty; the cluster was deleted.'
      );
      expect(mockFetchCalDAV).toHaveBeenCalledTimes(3);
    });

    it('should keep the source cluster when a move fails', async () => {
      const listXml = multistatus(
        photoResponse('345-IMG_1.jpg', { fileId: '101', file: 'IMG_1.jpg' }) +
          photoResponse('346-IMG_2.jpg', { fileId: '102', file: 'IMG_2.jpg' }),
        `${FACES_ROOT}Alice/`
      );
      const stillOne = multistatus(
        photoResponse('346-IMG_2.jpg', { fileId: '102', file: 'IMG_2.jpg' }),
        `${FACES_ROOT}Alice/`
      );
      mockFetchCalDAV
        .mockResolvedValueOnce(mockResponse(207, listXml))
        .mockResolvedValueOnce(mockResponse(207, multistatus('', `${FACES_ROOT}Bob/`)))
        .mockResolvedValueOnce(mockResponse(201, '', 'Created'))
        .mockResolvedValueOnce(mockResponse(507, 'Insufficient storage', 'Insufficient Storage'))
        .mockResolvedValueOnce(mockResponse(207, stillOne));

      const { recognizeTools } = await import('../tools/apps/recognize.js');
      const tool = recognizeTools.find((t) => t.name === 'recognize_merge_face_clusters')!;
      const result = await tool.handler({ source: 'Alice', target: 'Bob' });

      const out = result.content[0].text as string;
      expect(result.isError).toBe(true);
      expect(out).toContain('Merge incomplete: 1 of 2 photo(s) moved to "Bob"');
      expect(out).toContain('The source cluster "Alice" was kept with 1 photo(s) still in it');
      expect(out).toContain('Failed to move:');
      expect(out).toContain('- 346-IMG_2.jpg: 507');
      // The source was never deleted
      const methods = mockFetchCalDAV.mock.calls.map((c) => (c[1] as { method?: string }).method);
      expect(methods).not.toContain('DELETE');
    });

    it('should keep the source when the empty re-read still shows photos', async () => {
      const listXml = multistatus(
        photoResponse('345-IMG_1.jpg', { fileId: '101', file: 'IMG_1.jpg' }),
        `${FACES_ROOT}Alice/`
      );
      const stillOne = multistatus(
        photoResponse('345-IMG_1.jpg', { fileId: '101', file: 'IMG_1.jpg' }),
        `${FACES_ROOT}Alice/`
      );
      mockFetchCalDAV
        .mockResolvedValueOnce(mockResponse(207, listXml))
        .mockResolvedValueOnce(mockResponse(207, multistatus('', `${FACES_ROOT}Bob/`)))
        .mockResolvedValueOnce(mockResponse(201, '', 'Created'))
        .mockResolvedValueOnce(mockResponse(207, stillOne));

      const { recognizeTools } = await import('../tools/apps/recognize.js');
      const tool = recognizeTools.find((t) => t.name === 'recognize_merge_face_clusters')!;
      const result = await tool.handler({ source: 'Alice', target: 'Bob' });

      expect(result.isError).toBe(true);
      expect(result.content[0].text).toContain('was kept with 1 photo(s) still in it');
      const methods = mockFetchCalDAV.mock.calls.map((c) => (c[1] as { method?: string }).method);
      expect(methods).not.toContain('DELETE');
    });

    it('should keep the source when the empty re-read fails', async () => {
      const listXml = multistatus(
        photoResponse('345-IMG_1.jpg', { fileId: '101', file: 'IMG_1.jpg' }),
        `${FACES_ROOT}Alice/`
      );
      mockFetchCalDAV
        .mockResolvedValueOnce(mockResponse(207, listXml))
        .mockResolvedValueOnce(mockResponse(207, multistatus('', `${FACES_ROOT}Bob/`)))
        .mockResolvedValueOnce(mockResponse(201, '', 'Created'))
        .mockResolvedValueOnce(mockResponse(500, 'Server error', 'Internal Server Error'));

      const { recognizeTools } = await import('../tools/apps/recognize.js');
      const tool = recognizeTools.find((t) => t.name === 'recognize_merge_face_clusters')!;
      const result = await tool.handler({ source: 'Alice', target: 'Bob' });

      expect(result.isError).toBe(true);
      expect(result.content[0].text).toContain('could not be re-read to confirm it is empty');
      const methods = mockFetchCalDAV.mock.calls.map((c) => (c[1] as { method?: string }).method);
      expect(methods).not.toContain('DELETE');
    });

    it('should stop at the API-key gate mid-merge and keep the source', async () => {
      const listXml = multistatus(
        photoResponse('345-IMG_1.jpg', { fileId: '101', file: 'IMG_1.jpg' }) +
          photoResponse('346-IMG_2.jpg', { fileId: '102', file: 'IMG_2.jpg' }),
        `${FACES_ROOT}Alice/`
      );
      mockFetchCalDAV
        .mockResolvedValueOnce(mockResponse(207, listXml))
        .mockResolvedValueOnce(mockResponse(207, multistatus('', `${FACES_ROOT}Bob/`)))
        .mockResolvedValueOnce(
          mockResponse(403, 'You must provide a valid X-Recognize-Api-Key', 'Forbidden')
        );

      const { recognizeTools } = await import('../tools/apps/recognize.js');
      const tool = recognizeTools.find((t) => t.name === 'recognize_merge_face_clusters')!;
      const result = await tool.handler({ source: 'Alice', target: 'Bob' });

      expect(result.isError).toBe(true);
      expect(result.content[0].text).toContain('0 of 2 photo(s) moved');
      expect(result.content[0].text).toContain("the app's require_api_key config value");
      const methods = mockFetchCalDAV.mock.calls.map((c) => (c[1] as { method?: string }).method);
      expect(methods).not.toContain('DELETE');
    });

    it('should reject a merge of a cluster into itself', async () => {
      const { recognizeTools } = await import('../tools/apps/recognize.js');
      const tool = recognizeTools.find((t) => t.name === 'recognize_merge_face_clusters')!;
      const result = await tool.handler({ source: 'Alice', target: 'Alice' });

      expect(result.isError).toBe(true);
      expect(result.content[0].text).toContain('same cluster');
      expect(mockFetchCalDAV).not.toHaveBeenCalled();
    });

    it('should reject names with a slash or empty names', async () => {
      const { recognizeTools } = await import('../tools/apps/recognize.js');
      const tool = recognizeTools.find((t) => t.name === 'recognize_merge_face_clusters')!;

      const slash = await tool.handler({ source: 'Al/ice', target: 'Bob' });
      expect(slash.isError).toBe(true);
      expect(slash.content[0].text).toContain('cannot contain');

      const empty = await tool.handler({ source: '', target: 'Bob' });
      expect(empty.isError).toBe(true);
      expect(empty.content[0].text).toContain('Provide both');
      expect(mockFetchCalDAV).not.toHaveBeenCalled();
    });

    it('should report a missing source cluster', async () => {
      mockFetchCalDAV.mockResolvedValue(mockResponse(404, 'Not found', 'Not Found'));

      const { recognizeTools } = await import('../tools/apps/recognize.js');
      const tool = recognizeTools.find((t) => t.name === 'recognize_merge_face_clusters')!;
      const result = await tool.handler({ source: 'Nobody', target: 'Bob' });

      expect(result.isError).toBe(true);
      expect(result.content[0].text).toContain('Face cluster not found: Nobody');
    });

    it('should explain the API-key 403 on the initial listing', async () => {
      mockFetchCalDAV.mockResolvedValue(
        mockResponse(403, 'You must provide a valid X-Recognize-Api-Key', 'Forbidden')
      );

      const { recognizeTools } = await import('../tools/apps/recognize.js');
      const tool = recognizeTools.find((t) => t.name === 'recognize_merge_face_clusters')!;
      const result = await tool.handler({ source: 'Alice', target: 'Bob' });

      expect(result.isError).toBe(true);
      expect(result.content[0].text).toContain("the app's require_api_key config value");
    });

    it('should handle request errors', async () => {
      mockFetchCalDAV.mockRejectedValue(new Error('fetch failed'));

      const { recognizeTools } = await import('../tools/apps/recognize.js');
      const tool = recognizeTools.find((t) => t.name === 'recognize_merge_face_clusters')!;
      const result = await tool.handler({ source: 'Alice', target: 'Bob' });

      expect(result.isError).toBe(true);
      expect(result.content[0].text).toContain('Error merging "Alice" into "Bob"');
    });
  });
});

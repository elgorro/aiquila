# Nextcloud Recognize Tools

Read-only access to the face data the Recognize app has already computed: the
face clusters (groups of photos showing the same person), the photos in each
cluster, and the faces Recognize detected in a single file. The tools never
classify anything and never download a photo; they only read the index
Recognize built.

Written against the Recognize 13.2.1 source.

## Prerequisites

- The Recognize app must be installed and enabled, and must have classified
  your photos (its background jobs, configured in the admin settings)
- Recognize publishes neither a capability nor a navigation entry, so its
  tools stay listed for every account; a call reports the app missing when it
  is not there

## API

Recognize has no REST API for faces. It exposes them through WebDAV
collections under `/remote.php/dav/recognize/<user>/faces` — every face
cluster is a folder whose children are the photos the person appears in — and
through an `nc:face-detections` property on files in the files tree. The tools
issue PROPFIND requests only.

### The Recognize API key

Since Recognize 10.0.5, requests under `/remote.php/dav/recognize` must carry
a server-minted `X-Recognize-Api-Key` header. External clients cannot mint one
themselves: upstream gates the faces WebDAV API deliberately
([nextcloud/recognize#1493](https://github.com/nextcloud/recognize/issues/1493)).
On such a server `recognize_list_face_clusters` and `recognize_get_face_cluster`
fail with a message explaining the situation. An instance admin can allow
regular clients through the app's documented setting:

```
occ config:app:set --value false recognize require_api_key
```

`recognize_get_file_faces` is unaffected by the key: the `nc:face-detections`
property is served on the files tree, which the gate does not cover.

## Available Tools

### recognize_list_face_clusters

List the face clusters Recognize found, with the number of photos in each. A
cluster nobody has named yet appears under its numeric ID.

**Parameters:** none

**Returns:**
The clusters and their photo counts.

**Example Usage:**
```
Ask Claude: "Which people has Recognize grouped in my photos?"
```

---

### recognize_get_face_cluster

List the photos in one face cluster: file IDs, file paths, capture dates and
GPS coordinates where available. Use `recognize_list_face_clusters` to find
the cluster names.

**Parameters:**
- `name` (string, required): Cluster title or numeric ID

**Returns:**
The cluster's photos with file IDs, paths, dates taken and GPS coordinates.

**Example Usage:**
```
Ask Claude: "Show me the photos where Alice appears"
```

---

### recognize_get_file_faces

List the faces Recognize detected in one photo, with the face cluster (person)
each detection belongs to.

**Parameters:**
- `path` (string, required): File path in Nextcloud (e.g., `/Photos/sunset.jpg`)

**Returns:**
The detected faces, each with its cluster title and cluster and detection IDs.

**Example Usage:**
```
Ask Claude: "Who appears in /Photos/sunset.jpg?"
```

## Limitations

- Read-only: naming a cluster, moving a face between clusters and deleting
  clusters are not exposed.
- On servers where Recognize requires its API key (see above), the two cluster
  tools only work once an admin has allowed regular clients.

## References

- [Recognize app](https://apps.nextcloud.com/apps/recognize)
- [nextcloud/recognize](https://github.com/nextcloud/recognize) — `lib/Dav/Faces/`

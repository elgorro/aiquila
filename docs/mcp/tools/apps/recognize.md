# Nextcloud Recognize Tools

Access to the face data the Recognize app has already computed: the face
clusters (groups of photos showing the same person), the photos in each
cluster, the faces Recognize detected in a single file, and the faces that
sit outside every cluster — plus the two write operations that make the
rest usable, naming a cluster and merging two clusters of the same person.
The tools never classify anything and never download a photo; they only read
(and reshape) the index Recognize built.

Written against the Recognize 13.2.1 source and tested against Recognize 13.2.1 on
Nextcloud 35.0.3.

## Prerequisites

- The Recognize app must be installed and enabled, and must have classified
  your photos (its background jobs, configured in the admin settings)
- The category is opt-in: the tools register only when the admin sets
  `MCP_FACE_TOOLS_ENABLED=true` ([setup](../../setup.md)). Face data is
  biometric data, and every call shares person names, file paths and GPS
  positions with the AI provider behind the client, so installing Recognize
  alone never exposes the face tools
- The switch covers Recognize's face index: a structured record of who
  appears in which file, when and where. Photos themselves are files: with the
  files tools on, `get_file_content` can send one to the model like any other
  file. That line is deliberate. A photo becomes biometric data only once it is
  processed to identify people (GDPR Recital 51), which is what Recognize's
  clusters do, and someone who turns on the files tools expects files to reach
  the model, while Recognize is often installed only for a private photo library
- Recognize publishes neither a capability nor a navigation entry, so its
  tools stay listed for every account when the category is enabled; a call
  reports the app missing when it is not there

## API

Recognize has no REST API for faces. It exposes them through WebDAV
collections under `/remote.php/dav/recognize/<user>/faces` — every face
cluster is a folder whose children are the photos the person appears in — and
through an `nc:face-detections` property on files in the files tree. The four
read tools issue PROPFIND requests only. The rename is a MOVE within the
faces collection (see `recognize_rename_face_cluster`); the merge is one MOVE
per photo into the other cluster's collection followed by a DELETE of the
emptied source (see `recognize_merge_face_clusters`).

One limit of the opt-in: it gates the tools, not their catalogue entry. The
sequence catalogue (`nextcloud-app/lib/Resources/sequence-catalog.json`) lists
every tool whatever `MCP_FACE_TOOLS_ENABLED` says, so the Nextcloud app's
sequence editor will accept `recognize_*` steps; at run time a step whose
tool is not registered is skipped and reported. The catalogue carries tool
metadata only — no face data is involved.

### The Recognize API key

Since Recognize 12.0.0 (the gate landed in
[nextcloud/recognize#1393](https://github.com/nextcloud/recognize/pull/1393)),
requests under `/remote.php/dav/recognize` must carry
a server-minted `X-Recognize-Api-Key` header. External clients cannot mint one
themselves: upstream gates the faces WebDAV API deliberately
([nextcloud/recognize#1493](https://github.com/nextcloud/recognize/issues/1493)).
On such a server `recognize_list_face_clusters`,
`recognize_get_face_cluster`, `recognize_list_unassigned_faces`,
`recognize_rename_face_cluster` and `recognize_merge_face_clusters` fail with
a message explaining the situation.

Lifting the gate is an instance-level decision, not an AIquila setting, and it
is a trade-off rather than a fix: setting the app's `require_api_key` config
value to false

```
occ config:app:set --value false recognize require_api_key
```

opens the faces API to **every** WebDAV client on the instance, not just
AIquila — any app, script or person that can sign in could then walk the face
clusters of their own account. An admin who wants these tools can weigh that
against the alternatives: keeping the gate and going without them, or reading
faces only through clients the instance already trusts.

The gate covers every method, renaming included. `recognize_get_file_faces`
is unaffected by the key: the `nc:face-detections` property is served on the
files tree, which the gate does not cover.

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

---

### recognize_list_unassigned_faces

List the face detections that sit outside every face cluster: faces Recognize
could not group with any person, and faces whose cluster was deleted. Each
comes with its detection ID, file, date taken and GPS where available, so the
person can be identified before the face is assigned somewhere.

The Recognize WebDAV API returns every unassigned detection in a single
response; `limit` only bounds how many this tool reports.

**Parameters:**
- `limit` (number, optional): Max detections to return, between 1 and 500 (default 50)

**Returns:**
The unassigned detections, or a note that every detected face is clustered.

**Example Usage:**
```
Ask Claude: "Show me the face detections Recognize could not group"
```

---

### recognize_rename_face_cluster

Rename a face cluster: give the person Recognize grouped a name. Until a
cluster is named, `recognize_list_face_clusters` lists it under its numeric
ID, so naming clusters is what makes the other two cluster tools usable.

A rename is a MOVE within the faces collection (the same WebDAV mechanism
photo album renames use). The cluster keeps its photos and their face
detections; only the title changes.

**Parameters:**
- `name` (string, required): Current cluster title or numeric ID
- `newName` (string, required): New title; it must not exist yet, and cannot
  be purely numeric (an unnamed cluster is already listed under its numeric ID)

**Returns:**
Confirmation of the rename, or the reason it failed (a cluster with the new
name already exists, the cluster was not found, the API key gate).

**Example Usage:**
```
Ask Claude: "Rename cluster 5 to Alice"
```

---

### recognize_merge_face_clusters

Merge two clusters that hold photos of the same person: every face detection
moves from the source cluster to the target, and the emptied source cluster
is deleted. The target keeps its name and its photos. This is the fix for
Recognize's most common mistake, the same person split across two groups.

**What it does to the data:** one MOVE per photo — the same WebDAV calls the
Photos app's "Merge with a different person" makes — reattaches each face
detection to the target cluster, then a DELETE removes the now-empty source.
The photos move one at a time, in sequence, so a cluster of many thousands of
photos makes one very long request, exactly as it does in the Photos app. A
merge that cannot move everything reports exactly what moved and what
failed and keeps the source cluster: the source is deleted only after a
re-read confirms it holds no photos. Upstream itself is built so that a
deleted cluster's leftover detections land in the unassigned faces, not in
the void.

**Parameters:**
- `source` (string, required): Cluster to merge away; its photos move and it is deleted once empty
- `target` (string, required): Cluster that receives the photos and keeps its name

**Returns:**
How many photos moved and that the source cluster was deleted, or the exact
state of an incomplete merge: what moved, what failed and why, and that the
source cluster was kept.

**Example Usage:**
```
Ask Claude: "Merge the cluster 'Alice 2' into 'Alice'"
```

## Limitations

- Moving a single face detection between clusters, assigning an unassigned
  face, and creating an empty cluster are not exposed; renaming a cluster and
  merging two clusters are the write operations.
- Cluster names cannot contain `/` (they are the cluster's URL segment).
- A new cluster name cannot be purely numeric: an unnamed cluster is already
  listed under its numeric ID, so a numeric title would be ambiguous.
- Recognize builds clusters only once an account has at least 120 face
  detections (`FaceClusterAnalyzer::MIN_DATASET_SIZE` at 13.2.1). Below that,
  every face stays unassigned: `recognize_list_face_clusters` lists nothing and
  `recognize_list_unassigned_faces` holds them all.
- On servers where Recognize requires its API key (see above), the tools that
  hit the faces collections — the rename and the merge included — only work
  once an admin has allowed regular clients.

## References

- [Recognize app](https://apps.nextcloud.com/apps/recognize)
- [nextcloud/recognize](https://github.com/nextcloud/recognize) — `lib/Dav/Faces/`

# aiquila-hetzner — Hetzner Storage Box

← [Overview](README.md)

> Manual steps are provided below for servers that were provisioned without `--storage-box`.

---

## Overview

A [Hetzner Storage Box](https://www.hetzner.com/storage/storage-box/) is a managed
file storage product, reached over SMB/CIFS, SFTP or WebDAV, that exists
independently of any Cloud server. Because Storage Boxes survive server deletion and
re-provisioning, they are the recommended way to keep Nextcloud data across rebuilds.

When `--storage-box` is supplied to `aiquila-hetzner create`, the CLI:

1. Retrieves Storage Box details via the Hetzner Cloud API.
2. Enables Samba/CIFS access if it is not already on.
3. Sets the Storage Box password: the one given with `--storage-box-password`, or else a
   [generated one](#generated-password). This replaces the box's previous password.
4. Writes the login and password to `/root/.aiquila-storagebox.cred` (mode 600) and
   mounts the share at `/mnt/storagebox` on the server via CIFS, encrypted (`seal`).
5. Writes a persistent `/etc/fstab` entry so the share is remounted on reboot.
6. On `nextcloud` and `full` stacks: creates `/mnt/storagebox/nextcloud/` and
   symlinks `/opt/aiquila/data/nc` → `/mnt/storagebox/nextcloud`. That directory is
   the container's `/var/www/html`, so Nextcloud's code, `config/config.php` (with its
   secrets) and all user files live on the Storage Box. The database stays on the
   server's local disk.

Whoever has the Storage Box password can read and change everything above, which
includes code Nextcloud runs. Treat it like the server's root password.

> **CrowdSec always uses local storage.** The `/opt/crowdsec` directory is always
> on the server's local disk; decision data is not stored on the Storage Box.

---

## Automated provisioning

### Prerequisites

- A Hetzner Storage Box purchased from the [Cloud Console](https://console.hetzner.cloud)
  or [Robot panel](https://robot.hetzner.com).
- A Hetzner Cloud API token (`$HCLOUD_TOKEN`) — the same token used for server provisioning.

### CLI flags

| Flag | Env var | Default | Description |
|------|---------|---------|-------------|
| `--storage-box <id>` | — | — | Storage Box ID (integer) |
| `--storage-box-password <pass>` | `HETZNER_STORAGE_BOX_PASSWORD` | generated | Storage Box password, also used for the CIFS mount |

A password you supply must meet Hetzner's
[Storage Box password policy](https://docs.hetzner.cloud/reference/hetzner#tag/storage-boxes/password-policy)
(12–128 characters, at least one lower case letter, upper case letter, digit and
special character), or the API rejects it.

### Generated password

Without `--storage-box-password` the CLI generates 24 characters from the operating
system's cryptographic random source (Go's `crypto/rand`), drawn uniformly from
letters, digits and `- _ . + : ~`. A draw that lacks one of the classes the policy
requires is discarded and redrawn, so every generated password meets the policy. That
is about 146 bits of entropy.

The CLI does not print or log the password. It exists only on the Storage Box and in
the server's `/root/.aiquila-storagebox.cred`; to change it, see
[Changing the password](#changing-the-password).

### Example

```bash
aiquila-hetzner create \
  --stack nextcloud \
  --nc-domain nc.example.com \
  --nc-admin-password secret \
  --storage-box 1234567
```

### Config file

```yaml
storage_box: 1234567
# Optional:
storage_box_password: "<12+ chars: upper, lower, digit, special>"   # generated if omitted
```

---

## Manual setup

Use these steps to mount a Storage Box on a server that was already provisioned
**without** `--storage-box`, or to reproduce the setup manually.

### Step 1 — Enable Samba/CIFS

In the [Cloud Console](https://console.hetzner.cloud) or
[Robot panel](https://robot.hetzner.com), navigate to your Storage Box settings
and enable **Samba**. Note the **Server** hostname (e.g. `u123456.your-storagebox.de`)
and **Login** (e.g. `u123456`).

### Step 2 — Set a CIFS password

Set a password for your Storage Box in the Cloud Console or Robot panel.
This is separate from your Hetzner account password.

### Step 3 — Install cifs-utils on the server

```bash
ssh -i ~/.ssh/aiquila_ed25519 root@<server-ip>

# Debian/Ubuntu:
apt-get install -y cifs-utils

# RHEL/Fedora/Rocky:
dnf install -y cifs-utils
```

### Step 4 — Write a credentials file

```bash
cat > /root/.aiquila-storagebox.cred <<EOF
username=u123456
password=YOUR_CIFS_PASSWORD
EOF
chmod 600 /root/.aiquila-storagebox.cred
```

Replace `u123456` with your Storage Box login and `YOUR_CIFS_PASSWORD` with the
password set in Step 2.

### Step 5 — Mount the share

```bash
mkdir -p /mnt/storagebox

mount -t cifs //u123456.your-storagebox.de/backup /mnt/storagebox \
  -o credentials=/root/.aiquila-storagebox.cred,uid=0,gid=0,file_mode=0755,dir_mode=0755,vers=3.0,seal
```

### Step 6 — Make the mount persistent

```bash
echo '//u123456.your-storagebox.de/backup /mnt/storagebox cifs credentials=/root/.aiquila-storagebox.cred,uid=0,gid=0,file_mode=0755,dir_mode=0755,vers=3.0,seal,nofail,_netdev 0 0' \
  >> /etc/fstab
```

`seal` encrypts the SMB traffic between the server and the Storage Box; Hetzner does
not encrypt SMB connections by default
([Access with SMB/CIFS](https://docs.hetzner.com/storage/storage-box/access/access-smb-cifs/)).
`nofail` prevents a boot failure if the Storage Box is temporarily unreachable.
`_netdev` tells systemd to mount only after the network is up.

Verify:

```bash
umount /mnt/storagebox
mount -a
ls /mnt/storagebox
```

### Step 7 — Symlink Nextcloud data (nextcloud/full stacks only)

If Nextcloud is already running with local data, stop it first and decide whether
to migrate the existing data before proceeding.

```bash
cd /opt/aiquila
docker compose down

mkdir -p /mnt/storagebox/nextcloud /opt/aiquila/data
ln -sf /mnt/storagebox/nextcloud /opt/aiquila/data/nc

docker compose up -d
```

> If you have existing Nextcloud data at `/opt/aiquila/data/nc/`, copy it to the
> Storage Box before creating the symlink:
> ```bash
> cp -a /opt/aiquila/data/nc/. /mnt/storagebox/nextcloud/
> rm -rf /opt/aiquila/data/nc
> ln -sf /mnt/storagebox/nextcloud /opt/aiquila/data/nc
> ```

---

## Verifying the mount

```bash
# Check that the share is mounted
mount | grep storagebox

# Check available space
df -h /mnt/storagebox
```

### Encrypting an existing mount

Servers set up by `create` before 0.5.8, or by hand from older versions of these steps,
mount the share without `seal`. To switch one over (on `nextcloud` and `full` stacks,
stop the stack first as in [Changing the password](#changing-the-password), step 2):

```bash
sed -i 's|,vers=3.0,nofail|,vers=3.0,seal,nofail|' /etc/fstab
umount /mnt/storagebox && mount /mnt/storagebox
grep storagebox /proc/mounts     # the options include seal
```

---

## Re-provisioning with an existing Storage Box

When rebuilding or replacing a server, pass the same `--storage-box <id>` to `create`.
The CLI sets a new password and mounts the share. Any other server that still mounts
the same box with the old password loses access at its next reconnect. Nextcloud data under
`/mnt/storagebox/nextcloud/` is untouched; Nextcloud will resume from where it left off
after the stack starts.

---

## Changing the password

To give an existing server a new Storage Box password, for example after it may have
been exposed, change it at Hetzner and on the server together. On the `nextcloud` and
`full` stacks Nextcloud is down from step 2 until step 4.

1. **Choose a new password** that meets the
   [password policy](https://docs.hetzner.cloud/reference/hetzner#tag/storage-boxes/password-policy),
   such as 24 or more random characters from a password manager.

2. **Stop the stack** (only `nextcloud` and `full`), so nothing writes to the share
   while it is unmounted:

   ```bash
   ssh -i ~/.ssh/aiquila_ed25519 root@<server-ip>
   cd /opt/aiquila && docker compose down
   umount /mnt/storagebox
   ```

3. **Set the password at Hetzner**, in the [Cloud Console](https://console.hetzner.cloud)
   (Storage Box → *Reset password*) or with the API
   ([Reset Password](https://docs.hetzner.cloud/reference/hetzner#storage-box-actions-reset-password)).
   With the API, from your own machine, `read -rs` keeps the password out of the
   shell history and the process list:

   ```bash
   read -rs SB_PASS
   jq -n --arg p "$SB_PASS" '{password: $p}' |
     curl -fsS -X POST https://api.hetzner.com/v1/storage_boxes/<id>/actions/reset_password \
       -H "Authorization: Bearer $HCLOUD_TOKEN" -H 'Content-Type: application/json' --data @-
   unset SB_PASS
   ```

4. **Update the server's mount credentials** and mount again. The `/etc/fstab` entry
   `create` wrote reads them from `/root/.aiquila-storagebox.cred`:

   ```bash
   read -rs SB_PASS
   umask 077
   printf 'username=%s\npassword=%s\n' u123456 "$SB_PASS" > /root/.aiquila-storagebox.cred
   unset SB_PASS
   mount /mnt/storagebox
   ls /mnt/storagebox
   cd /opt/aiquila && docker compose up -d     # nextcloud and full stacks
   ```

   Replace `u123456` with the box's login. `printf` is a shell builtin, so the
   password does not appear in the process list.

5. **Check** that the share is writable and Nextcloud runs on it:

   ```bash
   touch /mnt/storagebox/.write-check && rm /mnt/storagebox/.write-check
   docker compose -f /opt/aiquila/docker-compose.yml exec -T nc php occ status
   ```

   `occ status` should report `installed: true` and no maintenance mode. If the
   mount fails with `Permission denied`, the password on the server and at Hetzner
   differ: repeat steps 3 and 4.

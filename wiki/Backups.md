## What is backed up, and when

| Kind | Contains | When | Kept |
|---|---|---|---|
| Pre-deploy snapshot | the database of the environment | before every deploy to an existing site | the newest 3 per environment (`backup.keep_predeploy`) |
| Backup | the database and the uploaded files (public and private) | production every night (`backup.schedule`), and whenever you start one | by the retention rules (`backup.retention`) |
| Pre-restore snapshot | the database of the environment | before every restore | the newest 2 per environment |
| Off-site copy | the same as a backup | right after each backup, when turned on | the same retention rules |

Snapshots are plain compressed SQL files in `envs/<environment>/backups/`. They exist to undo a deploy or a restore quickly.

Backups are made with [restic](https://restic.net/) into a repository on the host, `shared/restic`. restic stores only what changed since the previous backup and encrypts everything. The first deploy downloads a pinned version of restic and checks its checksum.

Code is not part of a backup. It is in Git, and a release can be rebuilt from any commit.

## The encryption key

The first backup creates a random encryption key and writes it to `shared/backup.php` on the host, readable by the account only. The run says so:

```
Warning: A new backup encryption key was written to …/shared/backup.php.
Keep a copy somewhere safe: without it the backups cannot be read.
```

**Copy that file to a safe place** such as a password manager, over SSH. It is the only thing that can open the backups. For the copies on the host this matters little, since the key sits next to them. For off-site copies it is everything: when the hosting account is lost, the key on the host is lost with it.

Do not paste the key into a workflow, an issue or a chat.

## Making and listing backups

With the **Operations** workflow:

| Operation | Result |
|---|---|
| `backup` | A backup of the chosen environment, labelled `manual`. |
| `backups` | The list of its backups: id, label, time, contents. |

Over SSH:

```bash
active-drupal/my-site/bin/active-drupal backup prod --label=before-migration
active-drupal/my-site/bin/active-drupal backup:list prod
```

A backup id looks like `20261222-090946-prod`.

## Restoring

With the Operations workflow: operation `restore`, the environment, and the name of the environment again in the confirmation field. The argument is a backup id; without one the newest backup is used.

Over SSH:

```bash
active-drupal/my-site/bin/active-drupal restore prod --backup=20261222-090946-prod
```

A restore:

1. closes the environment to visitors (they get "503 Service Unavailable" with a `Retry-After` header),
2. saves the current database as a pre-restore snapshot,
3. replaces the database and the uploaded files with the ones from the backup,
4. rebuilds the caches and opens the environment again.

`--no-files` restores the database only. `--offsite` reads from the off-site repository.

The backup holds the data as it was. If the code changed since then in a way that needs database updates, deploy again after the restore.

## Off-site copies

A backup on the same hosting account does not help when the account itself is the problem: a deleted account, a provider outage, an intruder with access to the account. An off-site copy does. It is off by default.

Any storage restic supports will do. These steps use [Backblaze B2](https://www.backblaze.com/cloud-storage) through its S3-compatible API.

### 1. Create the storage

1. Create a **private** bucket. Note its name and its endpoint, for example `s3.eu-central-003.backblazeb2.com`.
2. Create an application key that is limited to this bucket, with read and write access. Note the key id and the key.

If the storage offers versioning or object lock, turn it on with a retention time. Then a party that holds the key cannot destroy old backups for good, only add new ones.

### 2. Give the credentials to the host

Over SSH. The values are read from standard input, so they do not appear in the process list:

```bash
active-drupal/my-site/bin/active-drupal backup:offsite-credentials
```

Then type or paste one line and end the input with Ctrl-D:

```json
{"AWS_ACCESS_KEY_ID": "<key id>", "AWS_SECRET_ACCESS_KEY": "<application key>"}
```

They are stored in `shared/backup.php`.

### 3. Turn it on

```yaml
backup:
  offsite:
    enabled: true
    repository: 's3:https://s3.eu-central-003.backblazeb2.com/my-bucket/my-site'
```

Commit and deploy. From then on each backup is copied to the bucket after it was made, encrypted with the same key as on the host. The first copy creates the repository in the bucket.

### 4. Check it

Start a backup. The last line of the run reads `Backup … is complete (local and off-site)`. Then list what the bucket holds:

```bash
active-drupal/my-site/bin/active-drupal backup:list prod --offsite
```

Once in a while, restore from the off-site copy into an environment that is not production, to know that it works.

### Restoring after losing the hosting account

1. Set up a new hosting account and deploy the project to it. That gives you a fresh, empty site.
2. Put the saved `shared/backup.php` back in place on the new host. It holds the encryption key and the storage credentials.
3. Run `active-drupal restore prod --offsite`.

## Checking that backups happen

The **Watchdog** workflow fails when the newest production backup is older than `backup.max_age_hours` (36 by default), and GitHub then notifies the people who watch the repository. The `status` operation shows the time of the last backup of every environment.

## Disk space

Backups share the disk of the hosting plan with the site. On a small plan, keep the retention low and prefer the off-site copy for the long history. `status` shows what the project uses.

## The path of a change

```
 git push / pull request / "Run workflow"
        │
        ▼
 ┌─ GitHub Actions ──────────────────────────────────────────────┐
 │  Build job    checks out the code, runs "composer install",   │
 │               packs the release. It has no secrets.           │
 │  Deploy job   uploads the release with rsync over SSH, makes  │
 │               sure the databases exist, then starts the tool  │
 │               on the host.                                    │
 └───────────────────────────────┬───────────────────────────────┘
                                 │ SSH
                                 ▼
 ┌─ Hosting account ─────────────────────────────────────────────┐
 │  active-drupal deploy <environment> <release>                 │
 │    snapshot → switch release → dr deploy → check → done       │
 │    any failure → previous release and snapshot are put back   │
 └───────────────────────────────────────────────────────────────┘
```

Building and deploying are two jobs on purpose. The build job runs the project's own code (Composer scripts and plugins) and is given no secrets. The deploy job holds the SSH key and the API key and runs only the scripts of the toolkit.

The work on the host is done by one program, the `active-drupal` command, which arrives inside every release as a Composer package. The workflows only start it. The same command is what the scheduled jobs on the host run, and what you run by hand over SSH.

## Releases

A release is a complete copy of the built project: code, `vendor/`, everything except uploaded files. Its name is the time it was built and the commit it was built from, for example `20261222-093144-4debe78`.

Releases of an environment sit next to each other. A link named `current` points to the live one, and the web server serves `current/web`. Going live means replacing that link, which the file system does in one step: a request sees the old release or the new one, never a mix.

Uploading uses hard links to the previous release for files that did not change, so a new release costs little disk space and time.

PHP can keep following the old target of the link for a while after the switch. A short block at the top of `web/index.php`, put there by Composer's scaffolding, notices when a request started in a release that is no longer live and passes it on to the live one.

## Layout on the host

Everything lives under one directory in the home directory of the account, by default `active-drupal/<project>`:

```
active-drupal/<project>/
├── bin/
│   ├── active-drupal        starts the command from the live release
│   └── restic               the backup tool
├── shared/
│   ├── databases.php        the databases the project may use, with their passwords
│   ├── backup.php           the backup encryption key and off-site credentials
│   ├── restic/              the backup repository
│   ├── sanitized/           the newest sanitized copy of production
│   └── logs/cron.log        output of the scheduled jobs
└── envs/<environment>/
    ├── env.php              settings of this environment: database, salt, secrets
    ├── releases/<release>/  one directory per release
    ├── current -> releases/<release>
    ├── files/public/        uploaded files (linked into each release)
    ├── files/private/       private files
    ├── tmp/                 temporary files
    ├── backups/             database snapshots taken before deploys and restores
    └── state.json           what was deployed when, and how it went
```

Files that hold passwords can be read by the account only.

On Active24 the web server finds an environment through a link in the directory of the domain:

```
<domain>/web        -> active-drupal/<project>/envs/prod/current/web
<domain>/sub/dev    -> active-drupal/<project>/envs/dev/current/web
<domain>/sub/pr-12  -> active-drupal/<project>/envs/pr-12/current/web
```

If `<domain>/web` is a real directory when production is first deployed, for example the provider's placeholder page, it is renamed and kept next to the link.

## What a deploy does

On the runner:

1. **Plan.** `active-drupal release:plan` reads `active-drupal.yml` and describes the release: its name, where it goes, what is left out of it.
2. **Build.** `composer install --no-dev` in a job without secrets.
3. **Check.** The deploy job compares the plan in the built release with the environment and commit the workflow was started for. A release built for one environment is never deployed to another.
4. **Upload.** rsync over SSH into a new release directory.
5. **Databases.** The host says which databases the environment still needs. On Active24 the workflow creates them through the provider's API. See [[Environments]].

On the host:

6. **Lock.** One deploy per environment at a time.
7. **Environment.** A new environment gets its directories and its `env.php`.
8. **Data.**
   - An existing site: a snapshot of the database is saved.
   - A new environment that is not production: the sanitized copy of production is loaded, when there is one.
   - Otherwise: the site is installed.
9. **Switch.** The `current` link moves to the new release.
10. **Update.** `dr deploy`: database updates, configuration import, cache rebuild, deploy hooks. Then the caches are rebuilt once more in a process of their own, because `dr deploy` can cache classes of a module that the import has just uninstalled.
11. **Check.** The site is requested over HTTP and must answer as `deploy.smoke` says.
12. **Tidy up.** Old releases and old snapshots are removed.

If any step from 8 on fails, the previous release goes live again and the snapshot is restored. The workflow run fails and says so. If nothing was live before, the half-made site is taken offline.

## Scheduled jobs

The first deploy installs these jobs in the account's crontab, between two marker lines that it owns:

| Job | Default time | Setting |
|---|---|---|
| Drupal cron in production and development | every 15 minutes | `cron.drupal` |
| Backup of production | 02:17 | `backup.schedule` |
| Fresh sanitized copy of production | 02:47 | `sanitize.schedule` |

Times are the host's local time. Each deploy brings the jobs in line with `active-drupal.yml`.

The **Watchdog** workflow runs once a day on GitHub and looks at the result from outside. See [[Operations]].

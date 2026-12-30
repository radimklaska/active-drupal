Day-to-day tasks are started in one of two ways:

- from GitHub, with the **Operations** workflow (Actions, Operations, Run workflow),
- over SSH, with the `active-drupal` command on the host.

Both do the same thing: the workflow only starts the command. Use the workflow for routine tasks, since it needs no SSH access and leaves a record of who did what. Use SSH for anything that prints a secret, such as a one-time login link.

## The Operations workflow

Choose an operation and an environment. Some operations take an argument. Operations that replace data run only when the confirmation field holds the name of the environment.

| Operation | What it does | Argument | Confirmation |
|---|---|---|---|
| `status` | Every environment: live release, last deploy, last backup, disk use. | | |
| `databases` | The databases of the project and who uses them. | | |
| `backup` | Backs up the database and uploaded files of the environment. | | |
| `backups` | Lists the backups of the environment. | | |
| `restore` | Restores a backup. | backup id, default the newest | yes |
| `sanitize` | Makes a fresh sanitized copy of production. | | |
| `sync` | Loads the sanitized copy into the environment. | `files` to copy public files too | yes |
| `rollback` | Switches back to the previous release. | release id, default the previous one | |
| `rollback-with-database` | As `rollback`, and restores the pre-deploy database snapshot. | release id | yes |
| `cron` | Runs Drupal cron in the environment. | | |
| `maintenance-on` | Closes the environment to visitors. | | |
| `maintenance-off` | Opens it again. | | |

See [[Deployments]] for rollbacks, [[Backups]] for restores and [[Sanitized data]] for `sanitize` and `sync`.

## The command on the host

After the first deploy the command is at `active-drupal/<project>/bin/active-drupal` in the home directory. It runs the version that the live production release brought, or the live release of another environment when production does not exist yet.

```bash
ssh -p PORT USER@HOST
cd active-drupal/my-site
bin/active-drupal list                    # all commands
bin/active-drupal help restore            # one command in detail
bin/active-drupal status
```

Commands used most:

| Command | Purpose |
|---|---|
| `status` | The same table as the `status` operation. `--json` for scripts. |
| `dr <environment> -- <command>` | Runs a command of `dr` in the live release of an environment. |
| `backup`, `backup:list`, `restore` | See [[Backups]]. |
| `sanitize`, `sync` | See [[Sanitized data]]. |
| `rollback <environment>` | `--to=<release>`, `--with-db`. |
| `maintenance <environment>` | Shows the state; `--on` and `--off` change it. |
| `secret <environment> [<name>]` | Sets, removes or lists secrets. See [[Secrets and settings]]. |
| `database:list`, `database:register` | See [[Environments]]. |
| `env:destroy <environment>` | Removes an environment. |
| `host:setup` | Repairs the directories, the backup tool and the scheduled jobs. Each deploy runs it. |

### Logging in to Drupal

Accounts on copies of production have no password, and the first administrator of a new site has a random one. Use a one-time link:

```bash
bin/active-drupal dr prod -- user:login
bin/active-drupal dr pr-12 -- user:login --name=editor
```

Run this over SSH and never through a workflow: the link is as good as a password, and workflow logs can be read by others.

### Any command of dr

```bash
bin/active-drupal dr dev -- status
bin/active-drupal dr prod -- watchdog:show --count=20
bin/active-drupal dr prod -- config:status
bin/active-drupal dr dev --attach -- sql:cli       # with your terminal, for commands that ask or wait
```

Commands that can empty the database (`sql:drop`, `install`, `site:install`) are refused on production.

From a developer's computer the same is `ddev dr @prod config:status`, see [[Local development]].

## Maintenance mode

`maintenance-on` closes an environment before Drupal starts: every request gets "503 Service Unavailable" with a `Retry-After` header. Restores, `sync` and rollbacks with the database turn it on by themselves while they replace data.

This is not Drupal's own maintenance mode, and it does not need a working database.

## The watchdog

The **Watchdog** workflow runs once a day and can be started by hand. It checks, from outside:

- production answers with HTTP 200 and is not closed for maintenance,
- each site serves what is on its branch,
- the branches `main` and `dev` are protected on GitHub,
- environments that must be protected ask for credentials,
- the certificate of production is valid for 14 more days,
- the newest production backup is not older than `backup.max_age_hours`,
- the account uses less than 90 % of its disk space, when `host.disk_limit_mb` is set.

It also removes preview environments whose pull request is closed, and previews that saw no deploy for `previews.ttl_days` days.

When a check fails, the run fails, and GitHub notifies the people who are set to be notified about failed workflow runs. It also goes to the priority channel in Slack or Discord, see below. GitHub turns scheduled workflows off in repositories without activity for 60 days; a push or a click on "Enable workflow" turns them on again.

## Notifications

The **Notifications** workflow reports finished runs to Slack, Discord or both. The priority channel gets failed runs and new pull requests of the updates that wait for a person, and also deploys to production and rollbacks of it. The normal channel gets the same for development and previews, and merged updates that were not deployed. A run with nothing to tell sends nothing.

Each channel has a webhook, stored as a repository secret: see [[Secrets and settings]]. Without a priority webhook its messages go to the normal channel. Start the workflow by hand to send a test message to every channel.

When a service refuses a message, the **Notifications** run fails. Deploys are not affected: the messages are sent after them, by a run of their own.

## Logs

| What | Where |
|---|---|
| Deploys and operations | The workflow runs on GitHub. |
| Scheduled jobs on the host | `active-drupal/<project>/shared/logs/cron.log` |
| Drupal's log | `bin/active-drupal dr prod -- watchdog:show` |
| Web server and PHP errors | Active24: the `logs` directory of the domain, and the hosting panel. |

## Disk space

`status` shows the size of each environment and the total. The sizes of the environments add up to more than the total: files that did not change between releases, and between environments, are stored once.

What takes the space, and how to reduce it:

| What | Setting |
|---|---|
| Releases | `deploy.keep_releases` |
| Preview environments | `previews.max`, `previews.ttl_days` |
| Backups | `backup.retention` |
| Tests of Drupal core in releases | `build.slim` (on by default) |

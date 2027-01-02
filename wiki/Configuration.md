`active-drupal.yml` in the root of the project describes the project to the toolkit. It is read on the runner when a release is built and on the host when the release is used.

The file is public when the repository is. It holds no secrets: see [[Secrets and settings]].

`vendor/bin/active-drupal release:plan` reads the file and prints what it understood, or says what is wrong with it. The checks workflow runs it for every pull request.

## Project

| Setting | Default | Meaning |
|---|---|---|
| `project` | required | Short name: lower-case letters, digits and dashes. It names the directory on the host. |
| `domain` | required | Domain of the production site. |

## `host`

| Setting | Default | Meaning |
|---|---|---|
| `host.adapter` | `active24` | `active24` or `generic`. See [[Other hosts]]. |
| `host.php` | `php` | Command that runs PHP on the host's command line. Use the version the web server runs, for example `php8.5`. |
| `host.root` | `active-drupal` | Where projects live, relative to the home directory. |
| `host.domain_dir` | the domain | Active24: the directory of the domain, relative to the home directory or absolute. |
| `host.disk_limit_mb` | none | Size of the hosting plan. With it, `status` shows how full the account is, and the watchdog reports a problem at 90 %. |

## `environments`

One entry per long-lived environment. Preview environments are not listed: see `previews`.

```yaml
environments:
  prod:
    type: production
    branch: main
  dev:
    type: development
    branch: dev
  stage:
    type: development
    host: staging.example.com
```

| Setting | Default | Meaning |
|---|---|---|
| `environments.<name>.type` | `production` for `prod`, otherwise `development` | Only one environment may be `production`. |
| `environments.<name>.host` | the domain for production, `<name>.<domain>` otherwise | Host name the environment is served from. |
| `environments.<name>.branch` | none | The Git branch that is deployed to the environment. Each environment needs its own. See [[Deployments]]. |

Names are lower-case letters, digits and dashes. `scratch` and `pr-<number>` are reserved.

## `previews`

| Setting | Default | Meaning |
|---|---|---|
| `previews.enabled` | `true` | A preview environment `pr-<number>.<domain>` per pull request. |
| `previews.max` | `3` | How many previews may exist at once (0 to 50). Each one uses a database. |
| `previews.ttl_days` | `14` | The watchdog removes a preview that saw no deploy for this many days. |

## `protect`

| Setting | Default | Meaning |
|---|---|---|
| `protect.enabled` | `true` | Environments that are not production ask for a user name and password. |

The credentials come from the `PREVIEW_AUTH` secret. Without the secret, each environment gets random ones, stored in its `env.php` on the host.

## `database`

| Setting | Default | Meaning |
|---|---|---|
| `database.host` | `localhost` | Database server, as the hosting panel shows it. |
| `database.port` | `3306` | |
| `database.provision` | `active24` with the Active24 adapter, otherwise `manual` | `active24`: the deploy workflow creates databases through the provider's API. `manual`: you create them and register them on the host. |
| `database.type` | `mariadb114` | Active24 only: the product name of the database. |
| `database.prefix` | the project name, dashes as underscores | Database names start with it: `<prefix>_prod`, `<prefix>_dev`, `<prefix>_preview_1`, `<prefix>_scratch`. |

## `build`

| Setting | Default | Meaning |
|---|---|---|
| `build.slim` | `true` | Leave the tests and test profiles of Drupal core out of releases. They are large and unused on a running site. |
| `build.exclude` | `[]` | More paths or patterns to leave out, relative to the project. |

Always left out: `.git`, `.github`, `.ddev`, editor directories, `node_modules`, `private`, `.env`, uploaded files, and SQL dumps in the project root.

## `deploy`

| Setting | Default | Meaning |
|---|---|---|
| `deploy.keep_releases` | `3` | Releases kept per environment (1 to 20). |
| `deploy.seed` | `true` | New environments other than production start from the sanitized copy of production when there is one. `false` installs them fresh. |
| `deploy.install.arguments` | `['--existing-config']` | Arguments of `site:install` for an empty database. Use a profile name such as `['standard']` for a profile with an install hook. |
| `deploy.install.post` | `[]` | Commands of `dr` to run after a fresh install, for example `['dr php:script scripts/content.php']`. |
| `deploy.install.account` | `admin` | Name of the first account. It gets a random password. |
| `deploy.smoke.enabled` | `true` | Request the site after each deploy. |
| `deploy.smoke.path` | `/` | Path to request. |
| `deploy.smoke.status` | `200` | Expected HTTP status. |
| `deploy.smoke.contains` | none | Text the answer must contain. |
| `deploy.smoke.attempts` | `5` | How often to try before the deploy counts as failed. |
| `deploy.smoke.verify_tls` | `true` | Check the certificate of the site. |

Entries of `deploy.install.post` must start with `dr`. They run in the new release, with the project root as the working directory.

## `releases`

| Setting | Default | Meaning |
|---|---|---|
| `releases.enabled` | `true` | Each deploy of production gets a version tag and a release on GitHub. |
| `releases.major` | `1` | The first number of the version. Raise it, and the next release becomes for example `v2.0.0`. A number lower than that of the newest version has no effect. |

See "Versions" in [[Deployments]].

## `backup`

| Setting | Default | Meaning |
|---|---|---|
| `backup.enabled` | `true` | Scheduled backups of production. |
| `backup.schedule` | `'17 2 * * *'` | When, in cron syntax and the host's local time. |
| `backup.retention.last` | `3` | Always keep this many of the newest backups. |
| `backup.retention.daily` | `7` | Keep one per day for this many days. |
| `backup.retention.weekly` | `4` | Keep one per week for this many weeks. |
| `backup.retention.monthly` | `6` | Keep one per month for this many months. |
| `backup.keep_predeploy` | `3` | Database snapshots taken before deploys, kept per environment. |
| `backup.max_age_hours` | `36` | The watchdog reports a problem when the newest production backup is older. |
| `backup.offsite.enabled` | `false` | Also copy each backup to storage outside the hosting. |
| `backup.offsite.repository` | none | Where to, for example `s3:https://s3.eu-central-003.backblazeb2.com/my-bucket/my-site`. |

See [[Backups]].

## `sanitize`

| Setting | Default | Meaning |
|---|---|---|
| `sanitize.enabled` | `true` | Keep a sanitized copy of production on the host. |
| `sanitize.schedule` | `'47 2 * * *'` | When it is refreshed. |
| `sanitize.arguments` | `[]` | Extra arguments for `dr sql:sanitize`. |
| `sanitize.sql` | `[]` | SQL statements to run on the copy, for data `dr sql:sanitize` does not know about. |

See [[Sanitized data]].

## `cron`

| Setting | Default | Meaning |
|---|---|---|
| `cron.drupal` | `'*/15 * * * *'` | When Drupal cron runs in production and development. `false` turns it off. |

## Checks on your own machine

The job that tests the site takes the most minutes of all. `.github/workflows/ci.yml` of the project can run it on a [self-hosted runner](https://docs.github.com/en/actions/concepts/runners/self-hosted-runners), here one with the label `my-runner`:

```yaml
    with:
      runner: my-runner
```

The other jobs stay on GitHub's runners, also the one that holds the deploy key, and so do the checks of automatic updates.

- **Only for private repositories.** In a public one, a pull request from anybody runs its code on your machine.
- The job runs the code of the project, as a user that may do everything on that machine. Give it a virtual machine of its own.
- It needs Linux on x64, Docker, `sudo` without a password, PHP 8.3 or newer with the extensions `xml`, `mbstring`, `curl` and `zip`, Composer, `git`, `curl`, `jq`, `unzip` and `openssl`. The browser is installed with Playwright, which has to support the distribution.
- A GitHub runner is thrown away after each job, yours is not. Delete the DDEV projects between jobs, for example with a [script that runs before or after each job](https://docs.github.com/en/actions/how-tos/manage-runners/self-hosted-runners/run-scripts).
- While the machine is off, the checks wait for it.

## A complete example

The file of the demo site: [active-drupal.yml](https://github.com/radimklaska/active-drupal-demo/blob/main/active-drupal.yml).

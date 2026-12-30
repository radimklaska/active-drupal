# active-drupal

Git-driven Drupal environments on low-cost SSH hosting: atomic releases, a preview per pull request, backups and sanitized data. Built for [Active24](https://www.active24.cz/?ref=NT4vHVwwRw) shared hosting, adaptable to other hosts with SSH.

> **Status:** early development. There is no tagged release yet, and settings may change until there is one.

## What it does

- **Production, dev and preview environments** from one hosting account, driven by Git: `main` is what is live, `dev` is the development site, and every pull request gets its own preview.
- **Atomic releases**: the site is built on a GitHub Actions runner with Composer, uploaded as a new release, and switched live with one link change. A failed deploy rolls back by itself.
- **Backups** before every deploy and on a schedule, with optional encrypted off-site copies.
- **Automatic updates**: a daily check for new versions of Drupal core, modules and all other Composer packages, and an extra one for security fixes right after Drupal releases them. They get a pull request, and when the [Playwright](https://playwright.dev/) tests pass it is merged and deployed. New major versions wait for a person. New projects start with this on, and it becomes active when they have tests of their own; `updates` in `active-drupal.yml` turns it down or off.
- **Visual comparison**: Playwright photographs the pages you name and shows what a pull request or a deploy changed.
- **Notifications** in Slack, Discord or both: a priority channel for what needs you and what goes live, a normal one for the rest.
- **Sanitized data** for every environment below production.
- **Per-environment settings and secrets** kept on the host, outside the repository.
- **Protected non-production sites**: a password in front of them, and no indexing by search engines.
- **Local development** with [DDEV](https://ddev.com/).

See it at work: [active-drupal-demo](https://github.com/radimklaska/active-drupal-demo) is a small Drupal 11 site deployed this way, at <https://active24drupal.demo.klaska.net>.

## How it fits together

| Part | Where it runs | What it does |
|---|---|---|
| Reusable GitHub Actions workflows (`.github/workflows/`) | GitHub | Build a release, upload it, call the tool on the host. |
| The `active-drupal` command (`bin/`, `src/`) | The hosting account | Creates environments, switches releases, backs up, restores, sanitizes. |
| A settings file for Drupal (`drupal/settings.php`) | The site | Gives each environment its database, its protection and its behaviour. |

A project gets one configuration file, `active-drupal.yml`, and six short workflow files that call the reusable ones.

## Requirements

- A Composer-based project with Drupal 11.5 or newer and Drush 15, in a GitHub repository. Everything runs through `dr`, the command line tool of Drupal core. Core has few commands so far; Drush 15 adds the others, such as `dr deploy`.
- Hosting with SSH access, `rsync`, PHP 8.3 or newer on the command line, MariaDB or MySQL, and a crontab
- A domain whose subdomains can point at the hosting, with a certificate that covers them

## Quick start

```bash
composer require drush/drush:^15.0 radimklaska/active-drupal:dev-main
composer config --json extra.drupal-scaffold.allowed-packages '["radimklaska/active-drupal"]'
vendor/bin/active-drupal init --project=my-site --domain=example.com
composer install
```

Then review `active-drupal.yml`, prepare the hosting, run `vendor/bin/active-drupal setup` to connect it with the GitHub repository, and push. [Getting started](https://github.com/radimklaska/active-drupal/wiki/Getting-started) walks through each step.

### Branches

Two branches stay for good, and each is one environment:

| Branch | Environment | What goes in |
|---|---|---|
| `main` | Production | `dev`, when it is ready to go live, and hotfixes |
| `dev` | Development | Pull requests, and what went live without passing through `dev` |

- **A change** starts from `dev` and goes back to `dev` with a pull request, which has a preview.
- **A release** is a pull request from `dev` to `main`. Merging it deploys production. It has to be a merge commit, not squash or rebase: otherwise the two branches lose their common history and the next release has conflicts.
- **A hotfix** starts from `main` and goes back to `main` with a pull request. Automatic updates, security fixes included, work the same way. The daily `Updates` run merges what is new on `main` into `dev`, or opens a pull request when there are conflicts.
- **What went live, and when:** `git log --first-parent main`. A deploy refuses a commit that is not on the branch of the environment.
- **A rollback** with the `Operations` workflow is for emergencies, because Git does not know about it. Revert the change on `main` as well. When a deploy fails, the site stays on the release before, although `main` has moved on. The daily `Watchdog` run fails as long as a site does not serve what is on its branch.

`init` sets this up on GitHub when the [gh](https://cli.github.com/) tool is signed in as an administrator of the repository and both branches exist there:

- Neither branch can be deleted or force-pushed.
- `main` changes only through pull requests, with a merge commit. No approval is needed, so one person can work alone. Nobody can push to it directly.
- `dev` becomes the default branch, so that new pull requests go there. GitHub then runs the scheduled workflows from `dev`.

It adds what is missing and leaves existing rules alone. The daily `Watchdog` run checks the protection and fails when some of it is missing. Do not make status checks required on `main`: the pull requests of the automatic updates have none of their own and could not be merged.

A project that was set up earlier keeps deploying the way it did. To change it: put `branch: main` and `branch: dev` under the environments in `active-drupal.yml`, take over the new `deploy.yml`, `ci.yml`, `operations.yml` and `watchdog.yml` from `templates/project/.github/workflows`, merge that into `main`, which deploys production, create `dev` from `main`, and run `init` again for the settings on GitHub.

### Automatic updates

`init` adds the `Updates` workflow, a starter set of Playwright tests in `tests/playwright` and this setting:

```yaml
updates:
  enabled: true
  auto_merge: true
  major: true
  deploy: ['dev', 'prod']
```

What happens depends on the kind of update:

| Updates | What happens |
|---|---|
| Security and minor, together | One pull request to `main`, merged and deployed to production when the tests pass, then merged into `dev`. New minor versions of Drupal core are part of it. |
| Security only | When the updates together fail, the packages with a known vulnerability are tried on their own, so that nothing else holds back a fix. |
| Major | A pull request of its own to `dev`, with the test results and a preview. Only a person merges it. When an installed package does not allow the new version, an issue names it. `major: false` turns this off. |

There are two schedules, both in `.github/workflows/updates.yml`:

- **Daily at 10:00, Europe/Prague: all updates**, security fixes included. It counts as an update when a package gets a new version or commit; when only dates or descriptions in `composer.lock` change, nothing is released. This run keeps the site up to date. It is in office hours on purpose, so that people are there to pick up on any problems.
- **Wednesdays at 22:30 UTC: security fixes only.** Drupal publishes security releases [on Wednesdays between 16:00 and 22:00 UTC](https://www.drupal.org/drupal-security-team/security-release-numbers-and-release-timing), for core usually on the third Wednesday of the month. This run follows half an hour later (23:30 in Prague in winter, 0:30 on Thursday in summer), so that a fix does not wait for the morning. It tests, merges and deploys like the daily one. Highly critical fixes can come outside that window; start the workflow by hand with *Only security fixes* for those.

- `init` turns on the repository setting *Allow GitHub Actions to create and approve pull requests* when the [gh](https://cli.github.com/) tool is signed in as an administrator of the repository. Otherwise turn it on yourself under *Settings > Actions > General*. The daily run checks it first and says when it is missing. `init --no-github` leaves the settings alone.
- The tests run inside the `Updates` workflow. With `auto_merge` its pull requests show no checks of their own. They link to the run.
- Add Playwright tests for what your site must be able to do, next to `tests/playwright/specs/starter.spec.ts`. Until there are some, automatic updates stay inactive and the daily run says so. At least one of them has to run and pass before an update is merged; the starter test and skipped tests do not count.
- Major means a new major version of a package that `composer.json` asks for. Libraries that only come along with one move as far as it allows.
- GitHub holds the other workflows of a major pull request until you approve them. The `Updates` workflow has tested it already, so there is no need to.
- To try a major pull request again, delete its branch. Once you push a commit to it, the daily run leaves it alone.
- Nothing unfinished goes live with an update, because it starts from `main`. It does not pass through the development site first: the tests decide, and a deploy that fails its check is rolled back. With `deploy: ['dev']` updates go to `dev` instead and wait for the next release, security fixes too.
- A known vulnerability without a fixed release does not hold back other updates. An update that would bring in a new one is refused.

A project that was set up earlier gets nothing until it runs `init` again, which adds the missing files, and adds the setting itself. The job in `.github/workflows/updates.yml` has to grant `issues: write`; without it the workflow does not start. To run the browser tests on every pull request, it also sets `browser-tests: true` in `.github/workflows/ci.yml`.

### Checks in DDEV and visual comparison

The checks of a pull request run in DDEV on GitHub. When the workflow gets the deploy secrets, the browser tests run on the database of the development site, brought up to date with `dr deploy`; without them, for example for a fork, they run on a freshly installed site. Pull requests to the branch of production (releases, hotfixes and automatic updates) use the sanitized copy of production instead.

```yaml
deploy:
  refresh: true        # sanitized copy of production into dev before each deploy
visual:
  enabled: true
  paths: ['/', '/contact']
  ignore: ['.release-info']
```

| What | Is compared with |
|---|---|
| A pull request to `dev`, in DDEV | the development site, on the same data |
| A pull request to `main`, in DDEV | `main` without the change, also in DDEV and on the same data |
| Development after a deploy | development right before it, after the refresh from production |
| Production after a deploy | production right before it |

A difference is a warning, with a report that shows both pictures. For automatic updates it stops the merge, or the deploy to the next environment; what is already live stays live.

- `refresh` replaces the database of the development site on every deploy. Content made there by hand is lost.
- Reports are artifacts of the workflow run. In a public repository everybody who is signed in to GitHub can see the pictures in them. The database is handed from job to job encrypted with `PREVIEW_AUTH`.
- The comparison of pull requests needs one deploy to development with this version of the toolkit first.

A project that was set up earlier adds the two settings and the `secrets` of [ci.yml](templates/project/.github/workflows/ci.yml) by hand.

## Notifications in Slack and Discord

The `Notifications` workflow sends messages to two channels:

| Channel | What goes there |
|---|---|
| Priority | A run of `Deploy`, `Updates`, `Operations` or `Watchdog` that failed, with the reason, and a new pull request of the updates that waits for you, such as a major version. Also every deploy to production and every rollback of it. |
| Normal | Deploys to development and previews, their rollbacks, and merged updates that were not deployed. |

Runs with nothing to tell send nothing. Create a webhook for each channel ([Slack](https://docs.slack.dev/messaging/sending-messages-using-incoming-webhooks/) needs an app for it; in Discord it is under *Edit Channel > Integrations > Webhooks*) and store it as a repository secret. All are optional, and both services can be used at once:

| Secret | Channel |
|---|---|
| `SLACK_WEBHOOK`, `DISCORD_WEBHOOK` | Normal |
| `SLACK_WEBHOOK_PRIORITY`, `DISCORD_WEBHOOK_PRIORITY` | Priority. Without it these messages go to the normal channel. |

Whoever has the address of a webhook can post to its channel, so treat it like a password. To send a test message to every channel, run the *Notifications* workflow by hand.

- GitHub reads this workflow from the default branch only, so it starts to work once it is there.
- To hear about failed checks too, add `Checks` to the list in `.github/workflows/notifications.yml`.
- A project that was set up earlier gets the file by running `init` again.

## Versions of production

Each deploy that goes live in production gets a tag such as `v1.4.2` and a release on GitHub with generated notes. The second number goes up when taking the release back involves the database (update hooks or changed configuration), the third when it is code only. The first is yours to raise, with `releases.major` in `active-drupal.yml`. The [wiki](https://github.com/radimklaska/active-drupal/wiki/Deployments) has the details, also for a project that was set up earlier.

## What is deployed where

The *Deployments* page of your project's repository (`https://github.com/<owner>/<repository>/deployments`) lists the active environments: production, dev and every open preview, each with the commit, the time and a link to the site. The deploy workflows record a deployment when a release goes live, also after a rollback, and mark it inactive when a newer one replaces it or the preview is removed. The daily watchdog compares the page with the host and corrects it.

- The names of removed previews can stay in the list of environments on that page. Deleting them takes an administrator.
- The jobs that call the toolkit's workflows have to grant `deployments: write`. `init` writes them that way. In a project that was set up earlier, add it in `deploy.yml`, `operations.yml`, `updates.yml` and `watchdog.yml`. Without it everything works as before, and the page stays empty.
- Release, last backup and disk use per environment: run the *Operations* workflow with `status`.

## Documentation

The [wiki](https://github.com/radimklaska/active-drupal/wiki). Its pages are in the directory [`wiki`](wiki): change them there, in a pull request. The `Wiki` workflow publishes them after the merge and replaces what was edited on the wiki itself. The `Links` workflow checks the links of the pages and of this README, in pull requests that change them and every Monday.

- [Getting started](https://github.com/radimklaska/active-drupal/wiki/Getting-started) and [How it works](https://github.com/radimklaska/active-drupal/wiki/How-it-works)
- [Configuration](https://github.com/radimklaska/active-drupal/wiki/Configuration), [Environments](https://github.com/radimklaska/active-drupal/wiki/Environments), [Deployments](https://github.com/radimklaska/active-drupal/wiki/Deployments)
- [Backups](https://github.com/radimklaska/active-drupal/wiki/Backups), [Sanitized data](https://github.com/radimklaska/active-drupal/wiki/Sanitized-data), [Operations](https://github.com/radimklaska/active-drupal/wiki/Operations)
- [Active24 setup](https://github.com/radimklaska/active-drupal/wiki/Active24-setup), [Other hosts](https://github.com/radimklaska/active-drupal/wiki/Other-hosts)
- [Security](https://github.com/radimklaska/active-drupal/wiki/Security), [Troubleshooting](https://github.com/radimklaska/active-drupal/wiki/Troubleshooting)

## Development

```bash
composer install
composer test
```

The tests need no hosting account. Some of them use real tools when these are available and are skipped otherwise: [restic](https://restic.net/) for the backup tests, a MariaDB server for the database tests, an S3-compatible server for the off-site tests. The `Tests` workflow runs all of them, on PHP 8.3, 8.4 and 8.5, together with `shellcheck` and `actionlint`.

## Security

Please report vulnerabilities privately: see [SECURITY.md](SECURITY.md).

## License

GPL-2.0-or-later. See [LICENSE](LICENSE).

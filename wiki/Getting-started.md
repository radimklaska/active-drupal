This page takes a Composer-based Drupal project to its first deploy. Most of the work is a one-time setup in the hosting panel.

## What you need

- A project with Drupal 11.5 or newer and Drush 15, managed with Composer, in a GitHub repository. `web/` is the web root.
- Its configuration exported to the repository (`dr config:export`).
- A hosting account with SSH access, `rsync`, PHP 8.3 or newer on the command line, and MariaDB or MySQL. These pages assume Active24; see [[Other hosts]] for anything else.
- A domain whose subdomains you control: other environments are served from `dev.example.com`, `pr-12.example.com` and so on.

## 1. Add the toolkit to the project

```bash
composer require drush/drush:^15.0 radimklaska/active-drupal:dev-main
composer config --json extra.drupal-scaffold.allowed-packages '["radimklaska/active-drupal"]'
vendor/bin/active-drupal init --project=my-site --domain=example.com
composer install
```

With DDEV, put `ddev` in front of `composer` and run the `init` command with `ddev exec`.

`init` writes these files and leaves existing ones alone:

| File | Purpose |
|---|---|
| `active-drupal.yml` | The project as the toolkit sees it. |
| `.github/workflows/ci.yml` | Checks on every pull request. |
| `.github/workflows/deploy.yml` | Deploys: production from `main`, development from `dev`, previews for pull requests. |
| `.github/workflows/operations.yml` | Backups, restores, rollbacks and other tasks, started by hand. |
| `.github/workflows/watchdog.yml` | A daily health check. |
| `.github/workflows/notifications.yml` | Messages to Slack and Discord. |
| `.ddev/commands/host/dr` | Runs `dr` here or, with `@dev`, `@prod` or `@pr-12` in front, on that environment. See [[Local development]]. |
| `.ddev/commands/host/preview` | Opens the development site and the previews in your browser, signed in. See [[Local development]]. |
| `.ddev/commands/host/pull-sanitized` | Loads the sanitized copy of production into DDEV. |
| `.gitignore` | Created, or completed with the lines a Drupal project needs. |

It also adds an include to the end of `web/sites/default/settings.php`:

```php
$active_drupal_settings = $app_root . '/../vendor/radimklaska/active-drupal/drupal/settings.php';
if (file_exists($active_drupal_settings)) {
  include $active_drupal_settings;
}
```

The `allowed-packages` line lets the package put a short block at the top of `web/index.php`. That block keeps requests working during the moment a new release goes live. See [[How it works]].

These modules are optional. The settings file configures each of them when it is installed:

```bash
composer require drupal/config_split drupal/environment_indicator drupal/stage_file_proxy drupal/config_readonly
```

## 2. Review the settings

Open `active-drupal.yml`. The values to check first:

| Setting | What to put there |
|---|---|
| `host.php` | The PHP command for the version the web server runs, for example `php8.5`. |
| `host.disk_limit_mb` | The size of the hosting plan, so that the tools can warn before the disk is full. |
| `database.host` | The database server, as the hosting panel shows it. |
| `database.prefix` | A short prefix for database names. Pick it once: see [[Environments]]. |
| `previews.max` | How many preview sites may exist at once. |
| `deploy.install.arguments` | How an empty database becomes a site. See below. |
| `deploy.smoke.contains` | A text that is always on the front page. A deploy that does not show it is rolled back. |

In `settings.php`, name the configuration directory above the include, so that every machine uses the same one:

```php
$settings['config_sync_directory'] = '../config/sync';
```

**How a new site is installed.** The default, `['--existing-config']`, installs the site from the exported configuration. Drupal refuses that for an install profile that has an install hook, and core's Standard profile is one. For such a profile, name it instead: `arguments: ['standard']`. The site is then installed from the profile and the exported configuration is imported straight after. The result is the same.

All settings are described in [[Configuration]].

## 3. Prepare the hosting

Follow [[Active24 setup]]. At the end you have:

- SSH access with a key made for deploys,
- the domain and its subdomains pointing at the hosting, with a certificate that covers them,
- the web server set to the PHP version you named in `host.php`,
- an API key, so that the deploy can create databases.

You do not create directories, databases or scheduled jobs by hand. The first deploy does that.

## 4. Add the repository secrets

`vendor/bin/active-drupal setup` stores all of them except the webhooks: see "The short way" in [[Active24 setup]]. To do it by hand:

In the repository: Settings, Secrets and variables, Actions. Or with the GitHub CLI: `gh secret set NAME`.

| Secret | Value |
|---|---|
| `DEPLOY_SSH_HOST` | Host name for SSH. |
| `DEPLOY_SSH_PORT` | SSH port. Optional when it is 22. |
| `DEPLOY_SSH_USER` | SSH user name. |
| `DEPLOY_SSH_KEY` | The private half of the deploy key. |
| `DEPLOY_SSH_KNOWN_HOSTS` | The host keys of the server: the output of `ssh-keyscan -p PORT HOST`, after you compared the fingerprints with the ones your own SSH client trusts. |
| `ACTIVE24_API_KEY`, `ACTIVE24_API_SECRET` | The API access from the Active24 account settings. |
| `PREVIEW_AUTH` | `user:password` that the development and preview sites ask for. |
| `SLACK_WEBHOOK`, `SLACK_WEBHOOK_PRIORITY`, `DISCORD_WEBHOOK`, `DISCORD_WEBHOOK_PRIORITY` | Optional: the webhooks of the channels that get notifications. |

See [[Secrets and settings]] for what each one is used for.

## 5. Deploy

Commit everything to a branch named `dev` and push it. The **Deploy** workflow builds a release and deploys it to the development environment. On the first run it also:

1. prepares the hosting account (directories, the backup tool, scheduled jobs),
2. creates the databases it needs,
3. installs the site and imports the configuration.

When that worked, push the same commit to `main`. That deploys production:

```bash
git push origin dev:main
```

Then run `vendor/bin/active-drupal init` again, with the [gh](https://cli.github.com/) tool signed in as an administrator of the repository. It protects both branches and makes `dev` the default branch, so that new pull requests go there.

The site administrator gets a random password that nobody knows. Log in with a one-time link, made over SSH:

```bash
ssh -p PORT USER@HOST 'active-drupal/my-site/bin/active-drupal dr prod -- user:login'
```

## 6. From now on

1. Open a pull request against `dev`. The checks run and a preview site is built. A comment on the pull request links to it.
2. Merge it. The development site is updated and the preview is removed.
3. When the development site is ready to go live, open a pull request from `dev` to `main` and merge it with a merge commit. That deploys production.

Everything else is in [[Operations]].

## Pin the version

The generated workflows call the reusable workflows at `@main`, and the Composer requirement is `dev-main`. That follows every change of the toolkit. For a site you care about, pin both to a commit, or to a tag once releases are tagged:

- in `composer.lock` the package is always pinned to a commit; update it deliberately with `composer update radimklaska/active-drupal`,
- in the workflow files, replace `@main` with a commit hash and set the `toolkit-ref` input to the same hash.

# active-drupal

Git-driven Drupal environments on low-cost SSH hosting: atomic releases, a preview per pull request, backups and sanitized data. Built for [Active24](https://www.active24.cz/) shared hosting, adaptable to other hosts with SSH.

> **Status:** early development. There is no tagged release yet, and settings may change until there is one.

## What it does

- **Production, dev and preview environments** from one hosting account, driven by Git: `main` deploys to dev, production is promoted by hand, every pull request gets its own preview.
- **Atomic releases**: the site is built on a GitHub Actions runner with Composer, uploaded as a new release, and switched live with one link change. A failed deploy rolls back by itself.
- **Backups** before every deploy and on a schedule, with optional encrypted off-site copies.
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

A project gets one configuration file, `active-drupal.yml`, and four short workflow files that call the reusable ones.

## Requirements

- A Composer-based Drupal 11 project with Drush, in a GitHub repository
- Hosting with SSH access, `rsync`, PHP 8.3 or newer on the command line, MariaDB or MySQL, and a crontab
- A domain whose subdomains can point at the hosting, with a certificate that covers them

## Quick start

```bash
composer require drush/drush radimklaska/active-drupal:dev-main
composer config --json extra.drupal-scaffold.allowed-packages '["radimklaska/active-drupal"]'
vendor/bin/active-drupal init --project=my-site --domain=example.com
composer install
```

Then review `active-drupal.yml`, prepare the hosting, add the repository secrets and push. [Getting started](https://github.com/radimklaska/active-drupal/wiki/Getting-started) walks through each step.

## Documentation

The [wiki](https://github.com/radimklaska/active-drupal/wiki):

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

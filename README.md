# active-drupal

Git-driven Drupal environments on low-cost SSH hosting: atomic releases, a preview per pull request, backups and sanitized data. Built for [Active24](https://www.active24.cz/) shared hosting, adaptable to other hosts with SSH.

> **Status:** early development. Interfaces may change until the first tagged release.

## What it does

- **Production, dev and preview environments** from one hosting account, driven by Git: `main` deploys to dev, production is promoted by hand, every pull request gets its own preview.
- **Atomic releases**: the site is built on a GitHub Actions runner with Composer, uploaded as a new release, and switched live with one symlink change. A failed deploy rolls back by itself.
- **Backups** before every deploy and on a schedule, with optional encrypted off-site copies.
- **Sanitized data** for every environment below production.
- **Per-environment settings and secrets** kept on the host, outside the repository.
- **Local development** with [DDEV](https://ddev.com/).

## Requirements

- PHP 8.3 or newer and Composer 2
- A Composer-based Drupal 11 project
- Hosting with SSH access, `rsync`, PHP CLI and MariaDB or MySQL
- A GitHub repository with GitHub Actions

## Installation

```bash
composer require radimklaska/active-drupal
```

## Documentation

See the [wiki](https://github.com/radimklaska/active-drupal/wiki). A complete working example is in [active-drupal-demo](https://github.com/radimklaska/active-drupal-demo).

## Development

```bash
composer install
composer test
```

## License

GPL-2.0-or-later. See [LICENSE](LICENSE).

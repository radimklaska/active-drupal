active-drupal runs Drupal on low-cost shared hosting the way a managed platform does. Every change travels through Git, each environment is rebuilt from a release, and backups and safe copies of the data are part of the routine.

It was built for [Active24](https://www.active24.cz/?ref=NT4vHVwwRw) shared hosting with SSH access. Everything that is specific to that provider sits in one adapter, so other hosts with SSH can be used too.

## What you get

- **Three kinds of environment from one hosting account.** Production follows the `main` branch, a development site follows the `dev` branch, and every pull request gets a preview site.
- **Releases instead of uploads.** A release is built on a GitHub Actions runner with Composer, uploaded next to the previous ones, and put live by switching one link. A deploy that fails puts the previous release back by itself.
- **Backups.** A database snapshot before every deploy, a scheduled backup of the database and the uploaded files, and an optional encrypted copy outside the hosting.
- **Sanitized data.** Environments below production work with a copy of production from which personal data and passwords were removed.
- **Settings and secrets per environment**, kept on the host and out of the repository.
- **Protection of everything that is not production**: a user name and password in front of the site, and a header that keeps search engines out.

## The three parts

| Part | Where it runs | What it does |
|---|---|---|
| Reusable GitHub Actions workflows | GitHub | Build a release, upload it, and call the tool on the host. |
| The `active-drupal` command | The hosting account | Creates environments, switches releases, backs up, restores, sanitizes. |
| A settings file for Drupal | The site | Gives each environment its database, its protection and its behaviour. |

A project adds the package with Composer, gets four short workflow files and one configuration file, `active-drupal.yml`.

## Pages

**Start here**

- [[Getting started]]: from a Drupal project to the first deploy
- [[How it works]]: the pieces, the layout on the host, what a deploy does

**Reference**

- [[Configuration]]: every setting of `active-drupal.yml`
- [[Environments]]: production, development, previews, their databases and protection
- [[Deployments]]: what triggers a deploy, how to roll back
- [[Backups]]: what is backed up, how to restore, the off-site copy
- [[Sanitized data]]: how copies of production are made safe
- [[Operations]]: the day-to-day tasks and the commands behind them
- [[Secrets and settings]]: where each secret lives, what the settings file does
- [[Local development]]: DDEV

**Hosting**

- [[Active24 setup]]: preparing an Active24 account
- [[Other hosts]]: using a host that is not Active24

**More**

- [[Security]]: what is protected and how
- [[Troubleshooting]]

## A working example

[active-drupal-demo](https://github.com/radimklaska/active-drupal-demo) is a small Drupal 11 site deployed with this toolkit: <https://active24drupal.demo.klaska.net>. Its repository shows every file a project needs, and its Actions tab shows the workflows at work.

## Status

Early development. There is no tagged release yet, and settings may still change. The combination in use on the demo site is Drupal 11, PHP 8.5 and MariaDB 11.4.

The toolkit does not change how you develop. Use [DDEV](https://ddev.com/), or any local environment you like: the settings file of the toolkit does nothing outside a deployed release, so DDEV's own settings apply.

## A new project

```bash
mkdir my-site && cd my-site
ddev config --project-type=drupal11 --docroot=web --php-version=8.5 --database=mariadb:11.4
ddev start
ddev composer create-project drupal/recommended-project
ddev composer require drush/drush:^15.0
```

Use the PHP and database versions of the hosting, so that what works locally works there. Then continue with [[Getting started]].

## An existing project

```bash
git clone git@github.com:me/my-site.git && cd my-site
ddev start
ddev composer install
```

Then get a database in one of two ways.

### From the sanitized copy of production

For people whose SSH key is allowed on the hosting. The file `.ddev/active-drupal.local.env` says where that is. `active-drupal setup` writes it on the computer it runs on; elsewhere create it. It is not committed:

```
ACTIVE_DRUPAL_SSH_HOST=shell.example.com
ACTIVE_DRUPAL_SSH_USER=account
ACTIVE_DRUPAL_SSH_PORT=22
ACTIVE_DRUPAL_SSH_KEY=/home/me/.ssh/my-site_deploy_rsa
```

The key is optional. Name it when you have several: SSH then offers the host only this one, and hosts hang up after a few wrong ones.

Then:

```bash
ddev pull-sanitized
ddev dr user:login
```

The command fetches the newest sanitized copy from the host, imports it and runs `dr deploy`. The copy holds no working passwords and no real e-mail addresses. See [[Sanitized data]].

### From a fresh install

The same steps a new environment on the hosting goes through. With the default `deploy.install.arguments`:

```bash
ddev dr site:install --existing-config
```

With a profile that has an install hook, such as Standard:

```bash
ddev dr site:install standard
ddev dr php:script vendor/radimklaska/active-drupal/drupal/align-site-uuid.php
ddev dr deploy
ddev dr config:import
```

The second command gives the new site the identifier that the exported configuration carries. Without it Drupal refuses to import configuration "from another site".

## Changing configuration

Change it in the user interface of the local site, export it and commit the result:

```bash
ddev dr config:export
git add config && git commit
```

Production blocks configuration changes in the user interface when the Configuration Read-only module is installed, so that the repository stays the only source.

## dr on every environment

`ddev dr` runs `dr` on your computer. With the name of an environment in front it runs there, over your own SSH:

```bash
ddev dr status                      # the local site, also called @local
ddev dr @dev status
ddev dr @pr-12 user:login
ddev dr @prod watchdog:show --count=20
```

There is no list to keep: `@pr-<number>` works as soon as the preview is deployed. It needs `.ddev/active-drupal.local.env` (see above) and a release with this version of the toolkit in that environment. Projects that had active-drupal before get the command with `vendor/bin/active-drupal init`.

Commands that can empty the database (`sql:drop`, `install`, `site:install`) are refused on `@prod`. This protects from slips and is no access control: every other command runs there as you type it, also ones that change data, such as `sql:query`, `php:eval` or `config:set`.

`dr` has no command that copies between sites, as `drush sql:sync` did. `ddev pull-sanitized` brings the data of production here without the personal data.

## Opening the development site and the previews

They ask for a user name and password. This opens them in your browser, already signed in:

```bash
ddev preview          # the development site and the preview of every open pull request
ddev preview dev
ddev preview 12       # only pr-12
```

The browser starts on Drupal's login page and remembers the password of each address until you quit it, so links in pull requests open without asking. Run the command again for a new preview.

The password comes from `~/.config/active-drupal/<project>/preview-auth.txt`, which `active-drupal setup` writes. On another computer create the file yourself, readable only by you, with the `user:password` of the `PREVIEW_AUTH` secret. Listing the pull requests needs the `gh` tool, signed in.

It uses the default browser. Name another one, or a profile, in `.ddev/active-drupal.local.env`:

```
ACTIVE_DRUPAL_BROWSER="google-chrome --profile-directory=Default"
```

It was tested with Chrome on Linux. Projects that had active-drupal before get the command with `vendor/bin/active-drupal init`.

## Drupal 12

Drush 15 needs `chi-teck/drupal-code-generator`, which has no stable release for Drupal 12 yet (December 2026). Until it has one, a project with Drupal 12 has to allow the development version itself: `composer require -W drush/drush:^15.0 "chi-teck/drupal-code-generator:^4@dev"`.

## The checks

The **Checks** workflow runs for every pull request and every push to `main` or `dev`:

- `composer validate` and `composer audit`,
- a syntax check of the project's own PHP code,
- `active-drupal release:plan`, which catches mistakes in `active-drupal.yml`,
- a fresh install of the site in a throwaway database, with the same steps as on the hosting, followed by a check that the installed site and the exported configuration agree.

The install test is what tells you, before a merge, that a new environment could be created from the branch.

To run the plan check locally:

```bash
ddev exec vendor/bin/active-drupal release:plan dev
```

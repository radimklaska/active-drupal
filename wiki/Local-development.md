The toolkit does not change how you develop. Use [DDEV](https://ddev.com/), or any local environment you like: the settings file of the toolkit does nothing outside a deployed release, so DDEV's own settings apply.

## A new project

```bash
mkdir my-site && cd my-site
ddev config --project-type=drupal11 --docroot=web --php-version=8.5 --database=mariadb:11.4
ddev start
ddev composer create-project drupal/recommended-project
ddev composer require drush/drush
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

For people whose SSH key is allowed on the hosting. Create `.ddev/active-drupal.local.env`, a file that is not committed:

```
ACTIVE_DRUPAL_SSH_HOST=shell.example.com
ACTIVE_DRUPAL_SSH_USER=account
ACTIVE_DRUPAL_SSH_PORT=22
```

Then:

```bash
ddev pull-sanitized
ddev drush user:login
```

The command fetches the newest sanitized copy from the host, imports it and runs `drush deploy`. The copy holds no working passwords and no real e-mail addresses. See [[Sanitized data]].

### From a fresh install

The same steps a new environment on the hosting goes through. With the default `deploy.install.arguments`:

```bash
ddev drush site:install --existing-config --yes
```

With a profile that has an install hook, such as Standard:

```bash
ddev drush site:install standard --yes
ddev drush php:script vendor/radimklaska/active-drupal/drupal/align-site-uuid.php
ddev drush deploy --yes
ddev drush config:import --yes
```

The second command gives the new site the identifier that the exported configuration carries. Without it Drupal refuses to import configuration "from another site".

## Changing configuration

Change it in the user interface of the local site, export it and commit the result:

```bash
ddev drush config:export --yes
git add config && git commit
```

Production blocks configuration changes in the user interface when the Configuration Read-only module is installed, so that the repository stays the only source.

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

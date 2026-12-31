An environment is one running copy of the site: its own releases, database, uploaded files, settings and address.

| Environment | Address | Deployed | Data |
|---|---|---|---|
| Production (`prod`) | the domain | when a pull request is merged into `main` | the real data |
| Development (`dev`) | `dev.<domain>` | on every push to `dev` | a sanitized copy of production |
| Preview (`pr-<number>`) | `pr-<number>.<domain>` | on every push to a pull request | a sanitized copy of production |

More long-lived environments, for example a staging site, are added under `environments` in `active-drupal.yml`. See [[Configuration]].

There is also an internal environment named `scratch`. It has a database and nothing else. Copies of production are sanitized there, so that unsanitized data never reaches a database a site is served from.

## What differs between them

The settings file of the toolkit looks at the type of the environment:

| | Production | Everything else |
|---|---|---|
| Visitors | public | must give a user name and password |
| Search engines | allowed | `X-Robots-Tag: noindex, nofollow, noarchive` on every answer |
| Mail | sent | collected instead of sent |
| Configuration Split | split `prod` on | split `nonprod` on |
| Configuration changes in the user interface | blocked (Configuration Read-only) | allowed |
| Missing uploaded files | | fetched from production (Stage File Proxy) |
| Environment Indicator | red bar | blue bar for development, purple for previews |

The rows that name a module apply when the project has that module. Nothing breaks without it.

The web installer (`core/install.php`) is blocked in every environment. Sites are installed by the deploy.

## Protection of non-production sites

Development and preview sites ask for a user name and password with HTTP Basic authentication, before Drupal starts. The credentials come from the `PREVIEW_AUTH` repository secret, in the form `user:password`, and are the same for all of them. They are not a Drupal account. `ddev preview` opens these sites without typing them, see [[Local development]].

To turn the protection off, set `protect.enabled: false`.

## Previews

A pull request from a branch of the repository gets a preview:

1. Opening the pull request, or pushing to it, deploys `pr-<number>`.
2. A comment on the pull request gives the address. Later deploys update the same comment.
3. Closing or merging the pull request removes the preview: its route, releases, files and settings. Its database is emptied and becomes free for the next preview.

Pull requests from forks and from Dependabot get no preview. Their code would run on your hosting account, next to production.

`previews.max` limits how many exist at once. When all are in use, the deploy of one more fails with a message that names the previews in use. The watchdog removes previews that were left behind: those whose pull request is closed, and those that saw no deploy for `previews.ttl_days` days.

## Databases

Each environment needs a database:

| Database | Used by |
|---|---|
| `<prefix>_prod`, `<prefix>_dev`, … | the long-lived environment of that name |
| `<prefix>_preview_1` … `<prefix>_preview_<max>` | previews, one each, reused |
| `<prefix>_scratch` | sanitizing |

The host keeps a list of the databases the project may use, with their credentials, in `shared/databases.php`. When an environment is created, it is given a database from that list. When a preview is removed, its database is emptied and returns to the list. Databases are never deleted in normal operation.

### On Active24

The deploy workflow creates a missing database through the provider's API. Three facts about that API shape how it is done:

- **A password can only be set when the database is created.** A later change is accepted and reported as successful, but the old password stays.
- **The name of a deleted database cannot be used again.**
- The name of a database user may be 15 characters long.

So the workflow first makes up the credentials and stores them on the host, marked as not confirmed. Then it asks the provider to create the database with them. Then the host logs in to the new database, and only after that are the credentials given to an environment. A run that stops halfway loses nothing: the next run finds the database at the provider and its password on the host, and finishes the job.

Because names cannot be reused, pick `database.prefix` once and keep it. Do not delete the databases of a project in the hosting panel unless you are also ready to change the prefix.

### On other hosts

Create the database in the hosting panel, then tell the host about it over SSH. The credentials are read from standard input, so they do not end up in the shell history or the process list:

```bash
printf '%s' '{"name":"mysite_dev","user":"mysite_dev","password":"..."}' \
  | active-drupal/my-site/bin/active-drupal database:register
```

The name decides what the database is for: `<prefix>_<environment>`, `<prefix>_preview_<number>` or `<prefix>_scratch`. A deploy that needs a database that is not registered stops and says which one.

`active-drupal database:list` shows the list and who uses what.

## Removing an environment

Previews are removed automatically. Any environment other than production can be removed by hand over SSH:

```bash
active-drupal/my-site/bin/active-drupal env:destroy stage --yes
```

Production is refused unless `--force` is given.

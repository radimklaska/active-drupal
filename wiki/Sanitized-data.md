Development and preview sites should look and behave like production, without holding the personal data of real people. So they do not get the production database. They get a sanitized copy.

## How the copy is made

1. The production database is copied into the `scratch` database. No site is served from it.
2. `drush sql:sanitize` runs on the copy. It replaces the e-mail addresses of user accounts and removes sessions, and modules can add their own steps.
3. All user passwords are removed. Drush would give every account the same password; on a copy of production it is safer that none works. People log in with one-time links.
4. The statements from `sanitize.sql` run, if the project has any.
5. The result is written to `shared/sanitized/latest.sql.gz` on the host, and the scratch database is emptied.

This runs every night (`sanitize.schedule`), and on demand with the `sanitize` operation.

## Where the copy is used

- **New environments.** A new development or preview site starts from the copy when one exists (`deploy.seed`). After loading it, the deploy runs `drush deploy`, so the data meets the code and configuration of the release that is being deployed.
- **Refreshing an environment.** The `sync` operation replaces the database of a non-production environment with the newest copy. It needs the name of the environment in the confirmation field. With the argument `files` it also copies the public uploaded files from production.
- **Local development.** `ddev pull-sanitized` loads the copy into DDEV. See [[Local development]].

Production is never a target of `sync`.

## Uploaded files

Files are not copied by default. With the Stage File Proxy module installed, a non-production site fetches a missing file from production the first time it is asked for. The settings file points the module at production.

Private files are never copied.

## Data that Drush does not know

`drush sql:sanitize` knows the user table and what modules tell it. Personal data elsewhere, for example in webform submissions or custom tables, is yours to name:

```yaml
sanitize:
  sql:
    - "TRUNCATE webform_submission_data"
    - "UPDATE newsletter_subscriber SET mail = CONCAT('user', id, '@example.com')"
```

`sanitize.arguments` passes extra arguments to `drush sql:sanitize`.

After changing the rules, run the `sanitize` operation and look at the result in a development environment before you rely on it.

## What sanitizing does not do

It does not shrink the data, and it does not remove content. If the content itself is confidential, a copy of it on a development site is still confidential: keep the protection of non-production sites on.

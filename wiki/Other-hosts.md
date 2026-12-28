Everything that is specific to Active24 is in two places: an adapter that links environments into the directory of the domain, and a script that creates databases through the provider's API. Any other host with SSH can be used with the `generic` adapter. You then do those two things by hand, once per environment.

The generic adapter is covered by the automated tests of the toolkit. Unlike the Active24 adapter, it is not yet in use on a real site: expect to find rough edges, and please report them.

## What the host must offer

- SSH access with key authentication,
- `rsync`,
- PHP 8.3 or newer on the command line, in the version the web server runs,
- MariaDB or MySQL, with the `mysql` and `mysqldump` (or `mariadb` and `mariadb-dump`) commands,
- a crontab for the account,
- a web server whose document root you can point at a directory of your choice, through a link. It must follow symbolic links.

Some hundred megabytes of disk space per environment are needed, and about 40 MB for the backup tool.

## Configuration

```yaml
host:
  adapter: generic
  php: php8.4

database:
  host: localhost
  provision: manual
```

With `generic`, `database.provision` is `manual` by default.

## Document roots

Point the web server at the `current/web` directory of each environment:

```
~/active-drupal/<project>/envs/prod/current/web     example.com
~/active-drupal/<project>/envs/dev/current/web      dev.example.com
```

Do this before the first deploy to an environment, because the deploy ends with a request to the site. If the hosting panel accepts only a directory that exists, turn the check off for the first deploy (`deploy.smoke.enabled: false`), point the web server at the directory, and turn the check on again.

Preview environments need a document root each, so they fit hosts that map subdomains to directories by a naming rule. Where that is not possible, turn previews off:

```yaml
previews:
  enabled: false
```

## Databases

Create one database per environment, plus one for sanitizing, and register each on the host. See "On other hosts" in [[Environments]].

## Certificates

The site must be reachable over HTTPS under every host name an environment uses. A wildcard certificate for the domain covers development and preview sites.

## A provider with an API

To create databases automatically on another provider, the place to start is `scripts/active24-db.sh` and its use in `scripts/runner-deploy.sh`. The script has four commands (`exists`, `credentials`, `create`, `delete`); a script for another provider needs the same four. Contributions are welcome.

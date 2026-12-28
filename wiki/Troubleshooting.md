Start with the failed workflow run: the last lines of the deploy job name the step that failed and usually the reason. Then look at the environment with the `status` operation.

## Deploys

**"Database … exists at the provider, but the host has no credentials for it."**
The database was made outside the toolkit, or an old project used the name. If you know its password, register it with `database:register` (see [[Environments]]). If not, the database cannot be used: change `database.prefix` to get new names.

**"Database … could not be created" with "already exists" or a similar message from the provider.**
The name is taken, or it belonged to a database that was deleted. Deleted names cannot be reused on Active24. Change `database.prefix`.

**"The host cannot log in to database …"**
A new database on Active24 accepts logins some twenty seconds after it was created, and the toolkit waits for that. If it still fails, run the deploy again: the credentials are kept on the host and the next run tries them again.

**"Another run is setting up a database this deploy needs."**
Two deploys started at once and need the same new database. The second waits for the first and then continues. If the first one died before the database existed, the second gives up after a few minutes: run the deploy again a quarter of an hour later, when the credentials the first one stored are no longer reserved for it.

**The check of the site fails right after the very first deploy.**
The certificate does not cover the host name, or the DNS record is missing. Open the address in a browser. See [[Active24 setup]].

**"Smoke test failed … does not contain …"**
The site answers, but without the text named in `deploy.smoke.contains`. Either the deploy broke the page, or the text is no longer on it. The deploy was rolled back; the previous release is live.

**`drush deploy` fails with "Configuration … from another site" or a UUID mismatch.**
The site in the database was not installed from this configuration. For a new environment, check `deploy.install.arguments`. For local work, see "From a fresh install" in [[Local development]].

**The site can not be installed from configuration because the profile has an install hook.**
Name the profile in `deploy.install.arguments`, for example `['standard']`. See [[Getting started]].

**"web/sites/default/files in the release is not empty."**
Uploaded files were committed to the repository. Remove them from Git: files live outside releases.

**A deploy to a preview fails with a message about the number of previews.**
All preview databases are in use. Close a pull request, or raise `previews.max`.

**Composer fails in the build job with a platform requirement.**
The `php-version` of the workflow is not the PHP version the dependencies were resolved for. Use the version of the host in DDEV, in the workflow files and in `host.php`.

## The site

**"The provided host name is not valid for this server."**
The request used a host name the environment does not know. The settings file accepts the host name of the environment, and redirects its `www.` spelling. For another host name, give the environment that name with `environments.<name>.host`.

**A non-production site keeps asking for the user name and password.**
The credentials are the ones in the `PREVIEW_AUTH` secret at the time the environment was created. After changing the secret, deploy to the environment again.

**"503 Service Unavailable. The site is being updated."**
The environment is closed for maintenance. A restore, `sync` or rollback with the database closes it while it works and opens it again. If an operation failed halfway, it stays closed on purpose: check the run, then use `maintenance-off`.

**Changes to configuration made in the user interface are refused on production.**
That is the Configuration Read-only module. Change the configuration locally, export it, and deploy.

**Pages show a release that is not the newest.**
Look at `status`. If the live release is the expected one, a cache in front of the site is serving old pages; the hosting panel has a switch for its HTTP cache.

## Backups

**"A new backup encryption key was written to …"**
Information, not an error. Copy the file to a safe place. See [[Backups]].

**The watchdog reports that the newest backup is too old.**
Look at `shared/logs/cron.log` on the host for the output of the nightly backup, and check that the crontab still holds the lines between the `active-drupal` markers. `host:setup` writes them again.

**Off-site: "no storage credentials are stored on the host".**
Run `backup:offsite-credentials`. See [[Backups]].

## The host

**"active-drupal: no deployed release found".**
The command on the host runs from a deployed release, and there is none yet. Deploy first.

**The disk is full.**
`status` shows what uses the space. Lower `deploy.keep_releases` and the backup retention, remove previews that are no longer needed, and deploy: old releases are removed at the end of each deploy.

**Scheduled jobs do not run.**
`crontab -l` on the host must show the block between the `active-drupal` markers. `shared/logs/cron.log` has the output of each run.

## Getting help

Open an issue at <https://github.com/radimklaska/active-drupal/issues>. Include the failing lines of the run, with host names and paths removed if you prefer. Never include passwords, keys or one-time login links.

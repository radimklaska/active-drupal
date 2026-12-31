This page prepares an [Active24](https://www.active24.cz/?ref=NT4vHVwwRw) hosting account for a project. You do it once per account. The panel is at `admin.active24.cz`; names of menu items may differ slightly with the language of the panel.

## What to order

- A web hosting plan with PHP and MariaDB.
- SSH access. At the time of writing it is an add-on called "Premium Shell".

Nothing else is needed. The smallest plan runs a small site with a development environment and a few previews; see "Disk space" at the end.

## The short way

With the hosting and its premium console ordered, and `init` done, this command does steps 4 and 5 and stores the repository secrets:

```bash
vendor/bin/active-drupal setup
```

Run it on your computer, in the root of the project. It needs OpenSSH and the [gh](https://cli.github.com/) tool, signed in as an administrator of the repository. It asks for the API key (step 5) and for the SSH access, which you can paste the way the panel shows it (`ssh user@host -p12345`), and then:

- finds the hosting that serves the domain, or assigns the domain to the only hosting without one,
- makes a deploy key in `~/.ssh` and lets it in; SSH asks you for the password from the panel,
- shows the keys of the host and stores them once you agree; it stops when they are not the ones your computer knows,
- stores the repository secrets,
- checks that the address of the development site answers.

Run it again whenever something was missing: what is done already is left alone. The API of Active24 has no calls for the rest, so the console, the certificate and the PHP version (steps 2 and 3) stay in the panel. The steps below are also there for doing it all by hand.

## 1. Point the domain at the hosting

Other environments are served from subdomains of the domain, and they need a certificate. The simplest setup is to let Active24 serve the DNS zone of the domain:

- **The domain is registered elsewhere, and the whole domain is for this site:** set the name servers of the domain at your registrar to the ones the Active24 panel shows for the domain.
- **The site lives on a subdomain of a domain you manage elsewhere** (for example `shop.example.com`): add NS records for that subdomain in the parent zone, pointing to the Active24 name servers. This delegates the subdomain and everything below it.

The zone at Active24 comes with records for the domain itself, `www` and `*`, so `dev.<domain>` and `pr-12.<domain>` resolve without further work.

Check from your own machine:

```bash
dig +short example.com
dig +short pr-99.example.com
```

Both must give the address of the hosting.

## 2. Get a certificate that covers the subdomains

In the panel: the domain, SSL certificates, new certificate, Let's Encrypt. Once the DNS zone of the domain is served by Active24, the form offers the wildcard name `*.<domain>` next to the domain. Select both and generate the certificate. The watchdog reports when the certificate of production is about to expire.

Without a wildcard certificate, development and preview sites have no valid certificate, and deploys to them fail at the final check.

Check:

```bash
curl -sI https://dev.example.com | head -n 1
```

Any HTTP answer without a certificate error is fine at this point.

## 3. Choose the PHP version

In the panel: the domain, web services, the main service (Apache with PHP). Choose the PHP version there, and leave "redirect to HTTPS" on.

Put the same version into `active-drupal.yml` as `host.php` (for example `php8.5`), and into the workflow files as `php-version`. To see which commands the host has:

```bash
ssh -p PORT USER@HOST 'ls /usr/bin/php*'
```

## 4. Allow a deploy key

Make a key pair that is used for deploys of this project only:

```bash
ssh-keygen -t rsa -b 4096 -N '' -C 'my-site deploy key' -f ~/.ssh/my-site_deploy
```

In the panel, open the SSH service of the account. It shows the SSH host, port and user name. Add the **public** half (`my-site_deploy.pub`) to the list of SSH keys.

Check that it works, and compare the host key fingerprint SSH shows on the first connection with what you expect:

```bash
ssh -i ~/.ssh/my-site_deploy -p PORT USER@HOST 'echo it works'
```

Then collect the host keys for the `DEPLOY_SSH_KNOWN_HOSTS` secret:

```bash
ssh-keyscan -p PORT HOST 2>/dev/null
```

Compare its lines with the entry your SSH client just stored in `~/.ssh/known_hosts` before you trust them.

## 5. Create an API key

The deploy creates databases through the provider's API. In the panel: account security settings, "API authentication", generate a new API access. It gives a key and a secret.

The key belongs to the whole account, not to one hosting. Store it in the repository secrets only: `ACTIVE24_API_KEY` and `ACTIVE24_API_SECRET`. The toolkit uses it on the GitHub runner and never sends it to the hosting.

If the account has more than one hosting, the deploy uses the one the domain is assigned to. To name it yourself, set `ACTIVE24_HOSTING_ID`: the number in the address of the hosting's page in the panel.

## 6. Fill in `active-drupal.yml`

```yaml
host:
  adapter: active24
  php: php8.5
  disk_limit_mb: 1000          # the size of your plan

database:
  host: mariadb114.example.net  # as the panel shows it under Databases
  prefix: mysite                # see below
```

To find the database server name without creating a database, look at the form for a new database in the panel, or ask the support.

**Choose the database prefix with care.** Database names are unique on the provider's database server, across all customers, and the name of a deleted database cannot be used again. A short prefix that is unlikely to be taken, for example an abbreviation of the project with a few characters added, saves trouble. Database user names are made by the toolkit and need no attention.

## 7. Add the secrets and deploy

Continue with step 4 of [[Getting started]].

## What the first deploy changes on the account

- It creates `active-drupal/<project>` in the home directory.
- It creates the databases `<prefix>_dev`, `<prefix>_scratch` and later `<prefix>_prod` and `<prefix>_preview_<n>`. Their note in the panel says "active-drupal" and the name of the project.
- It adds links in the directory of the domain: `web` for production, `sub/<name>` for the others. If `web` was a real directory, it is renamed to `web.before-active-drupal-<date>` and kept.
- It adds a marked block of lines to the account's crontab.

## Things to know about this hosting

- **Subdomains map to directories.** `<name>.<domain>` is served from `<domain>/sub/<name>` as soon as that exists. That is how previews appear without a visit to the panel.
- **Links may only point at your own files.** The toolkit never needs another kind.
- **Databases accept connections from the internet.** The toolkit gives each a random password of 40 characters. The panel can limit a database to certain addresses; if you use that, make sure the hosting itself can still connect.
- **A database password cannot be changed after creation.** See [[Environments]]. For the same reason, the toolkit cannot use a database that was created in the panel unless you know its password; register such a database yourself with `database:register`.
- **Mail.** Non-production sites do not send mail. Production sends through PHP's mail function unless the site is configured otherwise.
- **The panel's own backups** exist independently of the toolkit, which does not use them. Treat them as a second line of defence.

## Disk space

The demo site, a plain Drupal 11 with a handful of modules, uses about 380 MB with production and development and two or three releases kept of each. One complete release is about 230 MB; further releases and environments share the files that did not change, so a preview of a small change costs a few megabytes. A 1 GB plan therefore fits a small site. Sites with many uploaded files need a larger plan, mostly because of the files and their backups; see "Disk space" in [[Operations]].

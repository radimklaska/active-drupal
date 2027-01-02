Nothing secret is stored in the repository. This page says where each secret lives and how settings reach Drupal.

## Where secrets live

| Secret | Where | Who creates it |
|---|---|---|
| SSH deploy key, private half | GitHub repository secret `DEPLOY_SSH_KEY` | you |
| Host keys of the server | GitHub repository secret `DEPLOY_SSH_KNOWN_HOSTS` | you |
| Hosting API key | GitHub repository secrets `ACTIVE24_API_KEY`, `ACTIVE24_API_SECRET` | you |
| Credentials of non-production sites | GitHub repository secret `PREVIEW_AUTH`; a copy in each environment's `env.php` on the host | you |
| Database passwords | `shared/databases.php` and `env.php` on the host | the deploy |
| Drupal hash salt | `env.php` on the host, one per environment | the deploy |
| Backup encryption key | `shared/backup.php` on the host | the first backup |
| Off-site storage credentials | `shared/backup.php` on the host | you |
| Secrets of the site (API tokens, SMTP password) | `env.php` on the host | you |

The hosting API key is used on the GitHub runner only. It is never sent to the host: a site that was broken into cannot reach it.

Files on the host that hold secrets are readable by the account only, and lie outside every web root.

### The repository secrets

| Secret | Required | Used for |
|---|---|---|
| `DEPLOY_SSH_HOST` | yes | Host name for SSH. |
| `DEPLOY_SSH_USER` | yes | SSH user name. |
| `DEPLOY_SSH_KEY` | yes | Private key the workflows log in with. Use a key made for this purpose only, without a passphrase. |
| `DEPLOY_SSH_KNOWN_HOSTS` | yes | Host keys of the server. The workflows refuse to connect to a server that presents another key. |
| `DEPLOY_SSH_PORT` | no | SSH port, when it is not 22. |
| `ACTIVE24_API_KEY`, `ACTIVE24_API_SECRET` | with `database.provision: active24` | Creating databases. |
| `ACTIVE24_HOSTING_ID` | no | Which hosting to use. Without it, the one the domain is assigned to. |
| `PREVIEW_AUTH` | no | `user:password` for non-production sites. |
| `SLACK_WEBHOOK`, `DISCORD_WEBHOOK` | no | Address of the webhook for the normal channel. See "Notifications" in [[Operations]]. |
| `SLACK_WEBHOOK_PRIORITY`, `DISCORD_WEBHOOK_PRIORITY` | no | The same for the priority channel. |

Workflows started by pull requests from forks do not receive secrets, and get no preview.

## Secrets of the site

A site often needs secrets of its own: an API token, an SMTP password. Store them per environment on the host. The value is read from standard input, so it does not appear in the shell history or the process list:

```bash
cd active-drupal/my-site
bin/active-drupal secret prod SMTP_PASSWORD        # type the value, then Ctrl-D
printf '%s' "$VALUE" | bin/active-drupal secret prod SMTP_PASSWORD
bin/active-drupal secret prod                      # lists the names, never the values
bin/active-drupal secret prod SMTP_PASSWORD --unset
```

Names are upper-case letters, digits and underscores. In Drupal the value is an environment variable:

```php
$config['smtp.settings']['smtp_password'] = getenv('SMTP_PASSWORD');
```

A new preview environment starts without site secrets. Write the code so that a missing value turns the feature off.

## The settings file

`settings.php` of the project includes the settings file of the toolkit. On a deployed environment that file reads the environment's `env.php` and sets:

| Area | What is set |
|---|---|
| Database | `$databases` from the environment's credentials. |
| Security | The hash salt; trusted host patterns for the environment's host name; `update.php` and `rebuild.php` access off; errors hidden from visitors. |
| Files | Public files in `sites/default/files`, private and temporary files outside the release. |
| Releases | `deployment_identifier`, so that each release gets its own compiled container. |
| Reverse proxy | On Active24, the client address and the scheme are taken from the provider's proxy. |
| Per environment | Protection, the search engine header, mail, Configuration Split, Environment Indicator, Configuration Read-only, Stage File Proxy. See [[Environments]]. |
| Host name | Requests for `www.<host>` are redirected to `<host>`, or the other way round when the environment's address starts with `www.`. |
| Site secrets | Made available through `getenv()`. |

Anywhere else, on a developer's machine or in CI, the file does nothing.

After the include, `$settings['active_drupal']` tells the project where it runs:

```php
[
  'environment' => 'dev',              // prod, dev, pr-12, ...
  'type' => 'development',             // production, development or preview
  'release' => '20261222-093144-4debe78',
  'version' => NULL,                   // in production the version tag, such as 'v1.4.2'
  'url' => 'https://dev.example.com',
]
```

### Showing the version on the site

`version` is the version tag of the live release, see [[Deployments]]. The tag depends on what the deploy changed, so it is made right after the release went live. The deploy workflow then writes it into the release and rebuilds the caches. Until then, and in every environment that is not production, it is `NULL`. After a rollback it is the version of the older release. For example in a theme:

```php
function mytheme_preprocess_page(array &$variables): void {
  $variables['version'] = \Drupal\Core\Site\Settings::get('active_drupal')['version'] ?? NULL;
}
```

Add the element that shows it to `visual.ignore` in `active-drupal.yml`, because it changes with every release. A cache in front of the site keeps pages without the version until they expire.

### Changing a setting for one environment

Everything the file sets can be changed below the include:

```php
include $active_drupal_settings;

if (($settings['active_drupal']['type'] ?? '') === 'production') {
  $config['system.performance']['css']['preprocess'] = TRUE;
  $config['system.performance']['js']['preprocess'] = TRUE;
}
```

### Configuration that differs between environments

Use the Configuration Split module with two splits named `prod` and `nonprod`. The settings file turns on the one that fits the environment. Typical contents: development modules in `nonprod`, Configuration Read-only in `prod`.

A deploy to a new environment imports the configuration twice, so that the split takes part from the start.

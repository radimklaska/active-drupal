This page describes what the toolkit protects, how, and what stays your job. Report a vulnerability in the toolkit privately, through "Report a vulnerability" on the Security tab of the repository.

## The setting

All environments of a project share one hosting account. That is what makes the setup cheap, and it sets the limits: code that runs in any environment runs as the same user as production. The design follows from that.

## Who may run code on the account

- **Only branches of the repository are deployed.** Pull requests from forks, and from Dependabot, get no preview. The workflows use the `pull_request` trigger, never `pull_request_target`, so workflows started from forks receive no secrets.
- **Whoever can push a branch to the repository can run code next to production**, through a preview. Give write access to the repository to people you would give SSH access to.
- Production is deployed from `main` only, when a pull request is merged into it. So whoever may merge into `main` can change the live site. A GitHub environment with required reviewers adds an approval; see [[Deployments]].

## Secrets

- The build job, which runs Composer and so the code of dependencies, has no secrets. The deploy job has them and runs only the scripts of the toolkit.
- The SSH connection checks the server against host keys you stored. The workflows do not connect to a server that presents another key.
- The hosting API key stays on the GitHub runner. It is not sent to the hosting.
- Passwords are passed to programs through standard input, environment variables or private files, not as command-line arguments, where other users of a shared server could see them. There is one exception: the installer takes the password of the first account as an argument while it installs a site. That password is random and is replaced a moment later by one that never was an argument.
- Files with secrets on the host are readable by the account only and lie outside the web roots.
- Workflow logs of a public repository are public. The workflows print no secret values, and the Operations workflow has a fixed list of operations: it cannot be used to run an arbitrary command or to print a login link.
- Operation inputs are checked against strict patterns before they are used.

See [[Secrets and settings]] for where each secret is.

## The sites

- Non-production sites ask for credentials before Drupal starts, and tell search engines to stay away.
- Non-production sites do not send mail.
- Copies of production are sanitized in a database no site is served from. Accounts on them have no password.
- The web installer is blocked everywhere. `update.php` needs a login.
- Drupal only answers to the host names of its environment.
- The first administrator of a new site gets a random password that is not stored anywhere; people log in with one-time links.
- On production, configuration changes in the user interface are blocked when the Configuration Read-only module is installed.

## The supply chain

- Every third-party GitHub Action in the reusable workflows is pinned to a full commit hash.
- The backup tool is downloaded in a pinned version and its checksum is verified before it is used.
- The jobs have read-only permissions. The one job that writes the preview comment may also write to pull requests, and nothing else.
- You decide when the toolkit itself changes: pin the reusable workflows and the Composer package to a commit. See "Pin the version" in [[Getting started]].

## Data safety

- Every deploy takes a database snapshot first and undoes itself when it fails.
- Operations that replace data ask for the name of the environment as confirmation, and take a snapshot first.
- Production cannot be the target of `sync`, and removing it needs an extra option.
- Backups are encrypted. Off-site copies protect against the loss of the hosting account, provided you kept a copy of the encryption key. See [[Backups]].

## What stays your job

- Keeping Drupal and its modules up to date. The checks workflow runs `composer audit` and fails when a dependency has a known vulnerability.
- Two-factor authentication on GitHub and in the hosting panel. Whoever controls either controls the site.
- Protection of the branches `main` and `dev`: forbid force pushes and deletion of both, and let changes into `main` only through a pull request. `init` sets this up when the `gh` tool is signed in as an administrator of the repository, and the watchdog checks it. Do not make status checks required on `main`: the pull requests of the automatic updates have none of their own and could not be merged.
- A copy of the backup encryption key outside the hosting.
- Replacing the deploy key and the API key when someone who had access to them leaves. For the deploy key see "Replacing the deploy key" below.

## The type of the deploy key

`active-drupal setup` makes an RSA key of 4096 bits. NIST deprecated Ed25519 and P-256 on December 30, 2026 and disallows them after 2027; RSA of 2048 bits or more is acceptable through 2028, deprecated after that, and planned to be disallowed after 2032 ([the dates](https://csrc.nist.gov/projects/crypto-transitions)). Post-quantum keys are the goal, but the SSH server of the host has to support them first.

Earlier versions made an Ed25519 key, and `setup` keeps using it as long as it is there.

## Replacing the deploy key

Do this when the type of the key is outdated, or when someone who had access to the key leaves. On the computer that ran `setup`, in the root of the project:

```bash
vendor/bin/active-drupal rotate-key
```

It makes a new key, lets it in on the host with the current one, checks that it may log in, and stores it as the repository secret `DEPLOY_SSH_KEY`. If a step fails, the current key stays in use; run the command again. The old key still works, so a deploy that is running is not interrupted. Check the new one with a workflow:

```bash
gh workflow run watchdog.yml
```

When it succeeded, and no older run is still going, remove the old key from the host and from your computer:

```bash
vendor/bin/active-drupal rotate-key --remove-old
```

The command says so when the host still accepts the old key, for example because it was added in the hosting panel. Remove it there, then run the command again. If the key may be in the wrong hands, do not wait between the two steps.

## Known limits

- Environments are not isolated from each other. A vulnerable module on a preview site can reach the files of production. The protection in front of non-production sites lowers the odds of an outsider finding one; it does not change what a logged-in visitor of a preview can do.
- The databases on Active24 accept connections from the internet. Their only protection is a long random password, unless you limit the allowed addresses in the panel.
- The credentials of non-production sites are shared by everyone who uses them, and sent with HTTP Basic authentication. They keep the public and crawlers out; they are not personal accounts.
- The hosting API key of Active24 covers the whole account, not one hosting. A project that shares an account with others shares that risk.

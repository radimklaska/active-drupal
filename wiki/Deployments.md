## What starts a deploy

| Event | Environment | Workflow job |
|---|---|---|
| Pull request merged into `main` | `prod` | Production |
| Push to `dev`, or pull request merged into it | `dev` | Development |
| Pull request opened or updated | `pr-<number>` | Preview |
| Pull request closed | `pr-<number>` is removed | Remove the preview |
| Actions, Deploy, Run workflow on `main` or `dev` | the environment of that branch, deployed again | Production or Development |

A deploy refuses a commit that is not on the branch of the environment.

## Branches and releases

`main` is the live site and `dev` is the development site. Both branches stay for good.

- **Everyday work:** open pull requests against `dev`.
- **A release** is a pull request from `dev` to `main`. Merging it deploys production. Use a merge commit, not squash or rebase: otherwise the two branches lose their common history and the next release has conflicts.
- **A hotfix** starts from `main` and is merged into `main`. Bring it into `dev` afterwards. The automatic updates do both by themselves.
- **What went live, and when:** the *Releases* page of the repository, or `git log --first-parent main`.

`init` can protect both branches on GitHub; see "Branches" in the [README](https://github.com/radimklaska/active-drupal#branches). It also explains how to change a project that was set up before this existed.

The steps of a deploy are listed in [[How it works]].

## Versions

Each deploy that goes live in production gets a version: a tag such as `v1.4.2` and a release on GitHub, with notes made from the merged pull requests. Automatic updates get one too. The version tells how hard the release is to take back:

| Number | Goes up when | To take the release back |
|---|---|---|
| Major, **1**.4.2 | you raise `releases.major` in `active-drupal.yml` | |
| Minor, 1.**4**.2 | the deploy ran update, post-update or deploy hooks, or changed configuration | the database is involved: usually `rollback-with-database` |
| Patch, 1.4.**2** | everything else, code only | `rollback` is enough |

- The host compares the database right before and right after `dr deploy`, so the number follows what really happened and not what the files suggest. Configuration counts because Drupal keeps the active configuration in the database, where a rollback of the code leaves it as it is.
- The first version is `v1.0.0`. Versions continue from the highest tag of the form `v1.2.3`.
- The site can show its version, see "Showing the version on the site" in [[Secrets and settings]].
- Deploying the same commit again makes no new version, and neither does a rollback. The *Deployments* page shows what is live at the moment.
- When it is not known what a deploy changed, it counts as a change of the database. That is so for the first deploy of an environment and when the project still has an older active-drupal in its `composer.lock`.

The job that calls the deploy workflow for production has to grant `contents: write`. In a project that was set up earlier, change that in `.github/workflows/deploy.yml`. Without it deploys work as before and get no version; automatic updates have the permission already. `releases.enabled: false` turns versions off.

## Reading a run

The deploy job prints one line per step:

```
==> Uploading release 20261222-093144-4debe78 for "prod"
==> Checking the environment on the host
==> Deploying on the host
==> Deploying release 20261222-093144-4debe78 to "prod" (https://example.com)
==> Saving a database snapshot before the deploy
==> Switching the live release
==> Running database updates and importing configuration (dr deploy)
==> Checking that the site answers
==> Release 20261222-093144-4debe78 is live on https://example.com
```

Lines that start with `|` are the output of `dr`.

The logs of a public repository are public. The workflows are written so that no secret is printed, and the Operations workflow offers no way to run an arbitrary command. Keep it that way in your own additions: never print a one-time login link or a database dump in a workflow.

## When a deploy fails

Before the switch, nothing has changed for visitors. The new release is removed and the run fails.

After the switch, for example when `dr deploy` or the check of the site fails, the deploy undoes itself:

```
The deploy failed: Smoke test failed. https://example.com/?active-drupal-check=f84e4cf answered
with HTTP 200 but the page does not contain "Welcome".
==> Rolling back to release 20261222-091934-dc17e2e
==> Restoring the database snapshot taken before the deploy
Rolled back: "prod" is serving release 20261222-091934-dc17e2e again.
```

The run fails, so GitHub notifies whoever started it. The branch has moved on although the site has not, so fix the cause or revert the change on the branch. The daily Watchdog run fails as long as a site does not serve what is on its branch.

## Rolling back by hand

Use the **Operations** workflow.

| Operation | What it does |
|---|---|
| `rollback` | Switches to the release that was live before the current one. The database is left as it is. |
| `rollback` with a release id as the argument | Switches to that release. |
| `rollback-with-database` | Also restores the database snapshot taken before the current release was deployed. Everything written to the database since then is lost. Needs the name of the environment in the confirmation field. |

Choose `rollback` when the new code is wrong but its database updates are compatible with the old code. Choose `rollback-with-database` when the deploy changed the database in a way the old code cannot work with.

How far back you can go is set by `deploy.keep_releases` and `backup.keep_predeploy`.

A rollback is for emergencies, because it is not recorded in Git. The next deploy puts the newest commit live again, so revert the change on the branch of the environment as well: `main` for production, `dev` for development.

## Approvals for production

The reusable deploy workflow takes an optional `github-environment` input. Name a GitHub environment there, and give that environment required reviewers in the repository settings: production deploys then wait for an approval.

```yaml
  production:
    uses: radimklaska/active-drupal/.github/workflows/deploy.yml@main
    with:
      environment: prod
      github-environment: production
```

## Building

The build job runs `composer install --no-dev --optimize-autoloader` with the PHP version given as `php-version`. Use the version of the host, so that Composer checks the platform requirements against it.

Front-end assets that need a build step are not built by the reusable workflow. Commit the built files, or build them in a Composer script.

## One deploy at a time

Deploys to one environment queue up on GitHub, and the host holds a lock per environment while one runs. Deploys to different environments can run at the same time.

# Security policy

## Reporting a vulnerability

Please do not open a public issue for a security problem.

Report it privately through GitHub: open the **Security** tab of this repository and choose **Report a vulnerability**. Describe what you found, how to reproduce it, and what an attacker could gain.

A fix is published together with a description of the problem once it is available.

## Scope

In scope: the `active-drupal` command, the settings file for Drupal, the scripts and the reusable workflows of this repository.

Out of scope: vulnerabilities of Drupal, of its modules, of the hosting provider or of GitHub. Report those to their maintainers.

## Supported versions

There is no tagged release yet. Fixes go to the `main` branch.

## How the toolkit handles security

See the [Security](https://github.com/radimklaska/active-drupal/wiki/Security) page of the wiki: who may run code on the hosting account, where secrets live, and the known limits of running several environments on one shared account.

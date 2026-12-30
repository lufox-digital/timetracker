# Dependency Policy

How third-party code enters this project, how it is kept current, and what the automation is allowed to do without a human.

## Adding a dependency

A new runtime dependency is a decision, not a convenience. Before it is added, the pull request that adds it states:

- **What it replaces.** Standard library, framework component, or twenty lines of our own code — if the last one, the dependency usually loses.
- **Its licence**, and that it is compatible with AGPL-3.0. `composer.json` and `package.json` carry a `license` field; a dependency without a clear licence is not added.
- **Its maintenance state.** Last release, open issue count, whether it has more than one maintainer. An unmaintained package is a future migration we have agreed to pay for.
- **Its transitive weight.** A package that pulls in thirty others is thirty packages, not one.

Development-only dependencies are held to a lower bar, because they do not reach a deployment — but they do reach the CI runner, and a compromised build tool is a compromised build.

Adding a heavy dependency is one of the things [AGENTS.md](../AGENTS.md) says to ask about first.

## Pinning

| Ecosystem | How it is pinned |
|-----------|------------------|
| PHP (Composer) | `composer.lock`, committed. CI installs from the lockfile. |
| Frontend (bun) | `frontend/bun.lock`, committed. |
| E2E tooling (npm) | `package-lock.json`, committed. |
| GitHub Actions | Third-party actions pinned to a full commit SHA with the version in a trailing comment. One deliberate exception: reusable workflows from `lufox-digital/.github` use `@main` by convention, being inside our own trust boundary. `slsa-framework/slsa-github-generator` used to be a second one; it is no longer referenced at all, because its own workflow calls four nested actions by tag and `sha_pinning_required` rejects the run at the first of them. Provenance comes from `actions/attest-build-provenance`, which is SHA-pinned like everything else. |
| Container base images | Pinned by digest in `compose.yml`, and in `docker-bake.hcl` for everything the image build consumes. The `Dockerfile` itself carries no digest: it takes each base as an `ARG` (`PHP_BASE_IMAGE`, `NODE_BASE_IMAGE`, `SYMFONY_CLI_IMAGE`, `BUN_IMAGE`, `COMPOSER_IMAGE`), and the bake file supplies the pinned value. |

An `overrides` or `resolutions` entry that exists to force a vulnerable transitive package upwards names the advisory in a comment or in the commit message, and its floor is the **first patched version**, not the version that happened to be current when it was written. A floor below the first patched version is not a fix: it merely happens to resolve to something safe today.

## Keeping dependencies current

Two bots open dependency pull requests against this repository:

- **Renovate** ([`renovate.json`](../renovate.json)), extending the shared `lufox-digital/renovate-config`, is the only bot that proposes version updates: Composer, the frontend bun tree, the root npm tooling, GitHub Actions, and the images in `compose.yml` and the `Dockerfile`. Its `customManagers` add the pins no built-in manager reads: the variables of `docker-bake.hcl` and their copies in the build arguments of `compose.yml`, and the semgrep version in `semgrep.yml`. A further one tracks the bun version in `ci.yml` as the `oven/bun` image instead of the npm package that the built-in manager sees, so that one pull request raises it together with `docker-bake.hcl` and `compose.yml`. It keeps the dependency dashboard issue. `composerIgnorePlatformReqs` lists `php+` because `config.platform.php` is 8.6 while `laminas/laminas-ldap` 2.20.0 does not allow PHP 8.6; `php+` ignores only the upper bound, so a package that needs a newer PHP is still refused. Without it no `composer.lock` update resolves. Remove it together with `--ignore-platform-req=php+` in the install commands of the `Dockerfile`, the `Makefile`, `ci.yml`, the README, `docs/development.md` and the `AGENTS.md` files. `ext-*` and `lib-*` repeat Renovate's default, which the list replaces.
- **Dependabot security updates** are enabled on the repository, so an advisory against a locked dependency produces a pull request without waiting for Renovate.

Dependency pull requests pass exactly the same required checks as a human's. There is no fast lane.

## What the automation may merge on its own

The shared `auto-merge-deps` workflow ([`.github/workflows/auto-merge-deps.yml`](../.github/workflows/auto-merge-deps.yml)) merges a dependency pull request once every required check is green:

- **Patch, minor and digest updates** — approved and merged automatically.
- **Major updates, minor updates of the images that `compose.yml` runs and of the PHP base image, and new versions of images from a registry other than Docker Hub** — Renovate labels them `deps-no-automerge`, so the workflow neither approves nor merges them. A maintainer looks at the changelog and merges by hand.
- **Dependabot security updates** carry no such label and are merged once their checks are green, whatever the update type.
- **Renovate updates of files below `.github/workflows/`** — follow the same rules as the others. The central merge queue of the organisation enqueues them with an App token that has the `workflows` permission.

## Vulnerable dependencies

Thresholds, scanners and remediation timelines are in [`vulnerability-management.md`](vulnerability-management.md).

## Removing a dependency

A dependency that is no longer used is removed in the same pull request that stops using it. An unused dependency still appears in the lockfile, still appears in the SBOM, and still generates advisories somebody has to triage.

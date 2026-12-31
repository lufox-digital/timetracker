# Security Policy

## Supported Versions

Only the current minor line receives fixes. A new minor release ends support for the previous one; upgrade to the latest patch of the current minor.

| Version         | Supported          | End of life                                   |
|-----------------|--------------------|-----------------------------------------------|
| 8.0.x           | :white_check_mark: | when 8.1.0 is released                        |
| 7.3.x           | :x:                | 2026-12-31, with the release of v8.0.0        |
| 7.2.x           | :x:                | 2026-12-30, with the release of v7.3.0        |
| 7.1.x           | :x:                | 2026-12-24, with the release of v7.2.0        |
| 7.0.x           | :x:                | 2026-12-18, with the release of v7.1.0        |
| 6.x             | :x:                | 2026-12-13, with the release of v7.0.0        |
| 5.x             | :x:                | 2026-07-04, with the release of v6.0.0        |
| 4.x             | :x:                | 2026-07-05, final release [`v4.5.0`](https://github.com/lufox-digital/timetracker/releases/tag/v4.5.0) |
| < 4.0           | :x:                | unsupported                                   |

There are no long-term-support branches. Security fixes are released as a patch on the current minor line and are not backported.

## Reporting a Vulnerability

We take security vulnerabilities seriously. If you discover a security issue, please report it responsibly.

### How to Report

**Do NOT report security vulnerabilities through public GitHub issues.**

Instead, please use [GitHub's private vulnerability reporting](https://github.com/lufox-digital/timetracker/security/advisories/new).

Include the following information:
- Description of the vulnerability
- Steps to reproduce
- Potential impact
- Suggested fix (if any)

### What to Expect

- **Acknowledgment**: We will acknowledge receipt within 48 hours
- **Initial Assessment**: We will provide an initial assessment within 5 business days
- **Resolution Timeline**: a fix for a Critical finding is released within 7 days of the report, for a High finding within 30 days. The full table, including dependency findings, is in [docs/vulnerability-management.md](docs/vulnerability-management.md).
- **Credit**: We will credit reporters in our release notes (unless you prefer to remain anonymous)

### Security Measures

This project implements several security measures:

- LDAP-based authentication with LDAP injection prevention
- Role-based access control (DEV, PL, CTL, ADMIN)
- Stateless CSRF tokens on the login and logout flows, and `SameSite=Lax` on the session cookie
- `X-Frame-Options`, `X-Content-Type-Options` and `Referrer-Policy` on every response ([`SecurityHeadersSubscriber`](src/EventSubscriber/SecurityHeadersSubscriber.php))
- An enforced, nonce-based Content Security Policy on main-request HTML responses that do not already carry one ([`ContentSecurityPolicySubscriber`](src/EventSubscriber/ContentSecurityPolicySubscriber.php), [#739](https://github.com/lufox-digital/timetracker/issues/739))
- AES-256-GCM encryption for sensitive tokens
- Automated dependency version updates via Renovate ([renovate.json](renovate.json)), and Dependabot security updates for advisories
- CodeQL code scanning ([codeql.yml](.github/workflows/codeql.yml)) and npm dependency audits ([security.yml](.github/workflows/security.yml)) in CI; `composer audit` via `make audit`
- OpenSSF Scorecard and Best Practices compliance

### Related policies

| Document | What it answers |
|----------|-----------------|
| [docs/security.md](docs/security.md) | How authentication, authorisation, CSRF and token encryption are implemented |
| [docs/threat-model.md](docs/threat-model.md) | What is worth attacking, which control answers each threat, and what risk is accepted |
| [docs/assurance-case.md](docs/assurance-case.md) | Why each security requirement is believed to hold: the control, the test that would fail without it, and what the argument leaves uncovered |
| [docs/vulnerability-management.md](docs/vulnerability-management.md) | Which scanners run, what blocks a build, and how long a finding may stay open |
| [docs/dependency-policy.md](docs/dependency-policy.md) | How third-party code enters the project and what the bots may merge |
| [docs/secrets-management.md](docs/secrets-management.md) | Where secrets live, who can read them, when they are rotated |
| [GOVERNANCE.md](GOVERNANCE.md) | Who decides, and why no approving review is required |

## Verifying a release

Every release carries a source archive, SPDX and CycloneDX SBOMs, `checksums.txt`, a Cosign signature bundle per file and a build-provenance attestation; every published image carries a Cosign signature and an SBOM attestation. Check them before you deploy.

The release files are built, signed and published by `lufox-digital/.github`'s `release-source-archive.yml`, a reusable workflow this repository cannot edit. That is what SLSA Build Level 3 asks of the build, and it is why the commands below name that workflow as the signer.

Run each block in a new, empty directory. Files of another release in the same place can end in a check of the wrong file.

```bash
TAG=v7.2.1   # any release from v7.0.0 on; v6.4.0 to v6.8.1 are covered below
ARCHIVE="timetracker-$TAG-source.tar.gz"
SIGNER=lufox-digital/.github/.github/workflows/release-source-archive.yml

gh release download "$TAG" --repo lufox-digital/timetracker

# 1. the checksum list was signed by that reusable workflow, and every file it names matches.
#    Only files named in checksums.txt belong to the release; ignore anything else.
cosign verify-blob checksums.txt --bundle checksums.txt.sigstore.json \
  --certificate-identity-regexp '^https://github\.com/lufox-digital/\.github/\.github/workflows/release-source-archive\.yml@refs/heads/main$' \
  --certificate-oidc-issuer https://token.actions.githubusercontent.com
sha256sum -c checksums.txt

# 2. the archive was built by that reusable workflow from this tag of this repository
gh attestation verify "$ARCHIVE" --repo lufox-digital/timetracker --signer-workflow "$SIGNER" \
  --source-ref "refs/tags/$TAG"

# 3. the SBOM was attested to that same archive
gh attestation verify "$ARCHIVE" --repo lufox-digital/timetracker --signer-workflow "$SIGNER" \
  --source-ref "refs/tags/$TAG" --predicate-type https://spdx.dev/Document/v2.3

# 4. the image is ours, signed without a long-lived key
cosign verify "ghcr.io/lufox-digital/timetracker:${TAG#v}" \
  --certificate-identity-regexp '^https://github\.com/lufox-digital/\.github/\.github/workflows/build-container-bake\.yml@refs/heads/main$' \
  --certificate-oidc-issuer https://token.actions.githubusercontent.com

# 5. the image's SBOM is the one that was attested to it
cosign verify-attestation --type cyclonedx \
  "ghcr.io/lufox-digital/timetracker:${TAG#v}" \
  --certificate-identity-regexp '^https://github\.com/lufox-digital/\.github/\.github/workflows/(build-container-bake|attest-sbom)\.yml@refs/heads/main$' \
  --certificate-oidc-issuer https://token.actions.githubusercontent.com
```

The identity patterns name the workflows that actually sign — all of them reusables in `lufox-digital/.github`, not workflows in this repository. Do not loosen them to `^https://github.com/lufox-digital/`: that accepts a certificate from **any** workflow in the organisation, so a signature produced somewhere else entirely would satisfy the check.

These commands check what `checksums.txt` names; they do not reject an extra file on the release. That check runs on every release instead: the `verify` job in `release.yml` calls `lufox-digital/.github`'s `verify-release.yml`, which fails when the release carries any file that `checksums.txt` does not list, or any file without a valid Cosign bundle from `release-source-archive.yml`.

Each command exits non-zero when the check fails. Read the exit status rather than the output: `gh attestation verify` at the version used here (gh 2.100.0) prints nothing at all on success, and other versions print a summary instead.

Without `--signer-workflow`, `gh attestation verify` checks the signer against this repository and rejects the attestation, because the signer is the reusable workflow. Without `--source-ref`, it accepts the archive of an older release under a newer file name.

**The releases from v6.4.0 to v6.8.1 need other commands.** They were signed before the organisation was renamed on 2026-12-04, so their certificates carry the old name `netresearch` and the commands above reject them. Do not add the old name to the patterns above. The commands below check the build provenance of the archive. They ask for the exact repository and workflow, for the file name that was attested, for a signing time before the rename, and for two IDs that a rename does not change: `58645540` for this repository and `151247` for our organisation. Earlier releases have no source archive that these commands can check.

```bash
set -o pipefail
TAG=v6.8.1   # any release from v6.4.0 to v6.8.1
ARCHIVE="timetracker-$TAG-source.tar.gz"
OLD_SIGNER=netresearch/.github/.github/workflows/release-source-archive.yml   # v6.4.0 has other signers, see below

gh release download "$TAG" --repo lufox-digital/timetracker --pattern "$ARCHIVE"
gh attestation download "$ARCHIVE" --owner lufox-digital
BUNDLE=$(ls -t sha256?*.jsonl | head -n 1)   # the newest one, written by the download
TZ=UTC gh attestation verify "$ARCHIVE" --bundle "$BUNDLE" --format json \
  --repo netresearch/timetracker --signer-workflow "$OLD_SIGNER" \
  | jq -e --arg archive "$ARCHIVE" 'length > 0 and all(.[].verificationResult;
      any(.statement.subject[]; .name == $archive)
      and .signature.certificate.sourceRepositoryIdentifier == "58645540"
      and .signature.certificate.sourceRepositoryOwnerIdentifier == "151247"
      and (.verifiedTimestamps | length > 0 and all(.[]; (.timestamp | sub("\\.[0-9]+"; "") | fromdateiso8601) < ("2026-12-04T07:05:24Z" | fromdateiso8601))))'
```

The archive is ours when the last command prints `true` and exits 0. The commands do not check the image, the SBOM files or `checksums.txt` of such a release.

**v6.4.0 has a different layout.** Its archive was built in this repository, so its provenance is SLSA Build Level 2. It carries `timetracker-v6.4.0-source.tar.gz.sha256` instead of `checksums.txt`, no SBOM and no Cosign bundle, and it holds provenance attestations of two signers: this repository's former `slsa-provenance.yml` and `netresearch/.github`'s `attest-release-files.yml`. For this release, set `OLD_SIGNER` to `netresearch/timetracker/.github/workflows/slsa-provenance.yml` or to `netresearch/.github/.github/workflows/attest-release-files.yml`. Either check passes.

## Security Updates

Security updates are released as patch versions. We recommend:

1. Subscribe to GitHub releases for notifications
2. Keep your installation up to date
3. Review the [GitHub release notes](https://github.com/lufox-digital/timetracker/releases) for security-related changes

## Scope

This security policy covers the TimeTracker application code. Third-party dependencies are managed through Composer (PHP), bun (frontend), and npm (e2e tooling), with automated security scanning enabled.

# Security Policy

## Supported Versions

We do not have the resources to support every old version. ZoneMinder uses an
odd/even release scheme (not Semantic Versioning): even minor versions are
stable releases, and odd minor versions are development series. Fixes for the
current development series land on `master`. The previous stable series
receives security fixes on a best-effort basis with no fixed end date.

| Version | Supported | Notes |
| --- | --- | --- |
| 1.39.x (dev) | :white_check_mark: | Fixes land on `master` only |
| 1.38.x (stable) | :white_check_mark: | Current stable release series |
| 1.36.x (legacy) | :warning: | Best-effort security fixes (no guaranteed end date) |
| < 1.36.x | :x: | End of support |

## Scope

In scope: ZoneMinder core (`web/`, `src/`, `api/`), plus official companion
components only when explicitly flagged in the advisory. Third-party or
downstream packaging issues are routed to their respective maintainers.

Out of scope:
- Deployments with authentication disabled.
- Actions that already require `System` edit permission (privileged admins).
- Missing security headers or theoretical issues with no demonstrated exploit path.

## Reporting a Vulnerability

Please report security vulnerabilities **privately** so we can fix them before
they are disclosed publicly. Two options:

1. **GitHub Private Vulnerability Reporting (preferred)** — open a private
   advisory directly via
   [Report a vulnerability](https://github.com/ZoneMinder/zoneminder/security/advisories/new).
2. **Email** — isaac@zoneminder.com.

Please include:
- Affected ZoneMinder version (or commit) and deployment method.
- **Whether the attacker needs a login** (and which permission level, if so).
- Step-by-step reproduction instructions or a minimal proof of concept.
- Impact assessment.

Please do **not** open a public GitHub issue for a suspected vulnerability.
Non-sensitive hardening suggestions (defense-in-depth with no exploit path) are
fine as normal issues or pull requests.

## Disclosure and Credit

We aim to acknowledge reports within a few days, coordinate a fix before public
disclosure (targeting up to 90 days), and credit reporters in the published
GitHub Security Advisory unless they prefer to remain anonymous.

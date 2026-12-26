# Security policy

## Supported versions

ZoneMinder numbers its release series by minor version. Even minor versions
(1.36, 1.38) are stable. Odd minor versions (1.39) are development builds that
become the next stable series.

| Series | Status      | Security fixes                                   |
| ------ | ----------- | ------------------------------------------------ |
| 1.39.x | Development | On master only. Update to the latest build.      |
| 1.38.x | Stable      | Yes, as point releases.                          |
| 1.36.x | Previous    | Yes, until 1.40.0 is released.                   |
| < 1.36 | End of life | No.                                              |

We do not have the resources to patch every old version. When a new stable
series is released, the series before the previous one stops receiving fixes.

This table covers releases published by the ZoneMinder project. Distribution
packages (Debian, Ubuntu, RPM Fusion and others) often lag behind and may carry
their own backports. Ask the packager about those.

## Reporting a vulnerability

Report vulnerabilities privately so we can fix them before they are public.

1. **GitHub private vulnerability reporting (preferred).**
   [Open a report](https://github.com/ZoneMinder/zoneminder/security/advisories/new).
   This creates a private advisory that all maintainers can see, where we can
   work on the fix with you and request a CVE.
2. **Email.** isaac@zoneminder.com. This reaches one maintainer, so it can be
   slower than a GitHub report.

Do not open a public issue, pull request or forum post for a suspected
vulnerability.

### What to include

- The ZoneMinder version and how you installed it (package, source, Docker).
- Whether authentication is enabled (`ZM_OPT_USE_AUTH`) and which auth type is
  in use.
- Whether the attacker needs an account, and if so which permissions it needs.
- Steps to reproduce, with a request, script or proof of concept if you have
  one.
- What an attacker gains.

A report we can reproduce gets fixed faster than a scanner result with no
reproduction.

## Scope

In scope:

- The code in this repository: the daemons, the web interface, the API and the
  scripts.
- [RtspServer](https://github.com/ZoneMinder/RtspServer) and
  [zmeventnotificationNg](https://github.com/ZoneMinder/zmeventnotificationNg).
  Report these here.
- The official Docker images.

Out of scope:

- Installs running with authentication disabled. Anyone who can reach the web
  interface of such an install has full control by design. Do not expose one
  to an untrusted network.
- Actions by a user with System edit permission. That user is an administrator
  and can already change paths, commands and configuration.
- Bugs in third-party libraries we bundle or link against, unless the problem
  is in how ZoneMinder uses them. Report those to the library's own project.
- Findings that need a modified install, a compromised database, or local root.

Hardening suggestions with no exploit path are welcome as normal issues or
pull requests.

## What to expect

- We aim to acknowledge a report within 5 working days.
- We will tell you whether we accept it, and ask for anything we need to
  reproduce it.
- We develop the fix in private, port it to every supported series, and publish
  the releases and the advisory together.
- We aim to publish within 90 days of the report. If a fix needs longer we
  will tell you why and agree a date with you.
- We request a CVE through GitHub for accepted reports.
- We credit you in the advisory unless you ask us not to.

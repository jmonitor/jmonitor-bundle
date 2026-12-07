# Security Policy

## Reporting a vulnerability

Please **do not** report security vulnerabilities through public GitHub issues.

Instead, use GitHub's private vulnerability reporting: go to the
[Security tab](https://github.com/jmonitor/jmonitor-bundle/security) of this repository and click
**"Report a vulnerability"**. This opens a private advisory that only the maintainers can see.

Please include as much of the following as you can:

- The type of issue (e.g. access control bypass, cross-site scripting, information disclosure)
- The affected page or route, your PHP, Symfony and bundle versions, the version of EasyAdmin when
  the screens are shown inside it, and steps to reproduce
- Potential impact, and any suggested remediation

You should receive an initial response within a few days. Once the issue is confirmed and fixed,
we will coordinate disclosure with you and credit you in the advisory unless you prefer otherwise.

## Scope

This policy covers this bundle: what it records, the `/jmonitor` page and its screens, on their own
or inside another page. Vulnerabilities in [jmonitor/collector](https://github.com/jmonitor/collector)
are reported by email to [contact@jmonitor.io](mailto:contact@jmonitor.io).

## Supported versions

Only the latest release of the `3.x` branch receives security fixes.

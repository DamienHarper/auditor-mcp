Security Policy
===============

## Supported Versions

Security fixes are released for the latest minor version of the latest major version (currently `1.x`).

## Reporting a Vulnerability

Please do not open a public issue, discussion or pull request for a security vulnerability.

Report it privately with the [GitHub form](https://github.com/DamienHarper/auditor-mcp/security/advisories/new)
("Report a vulnerability" in the "Security" tab of the repository). Tell us, as far as you can:

- the versions of `auditor-mcp`, `auditor` and `mcp/sdk`, and the transport used (stdio or HTTP),
- what an attacker can do, and with which access to the application,
- the steps or the code to reproduce it.

The report stays private while we look into it with you. Once a fixed version is released, the vulnerability is
published as a GitHub security advisory, with credit to you unless you prefer otherwise.

A vulnerability of the HTTP endpoint or of its authentication belongs to the integration that serves it
([`auditor-bundle`](https://github.com/DamienHarper/auditor-bundle/security/advisories/new) or
[`auditor-laravel`](https://github.com/DamienHarper/auditor-laravel/security/advisories/new)); when in doubt, report
it here.

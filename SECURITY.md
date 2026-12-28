# Security Policy

## Supported Versions

Security fixes are applied to the active development line only.

| Version | Supported |
| --- | --- |
| `main` | Yes |
| older tags/branches | No |

## Reporting a Vulnerability

Please do not open public GitHub issues for sensitive vulnerabilities.

Report security issues privately through GitHub's private vulnerability reporting (the repository's
**Security** tab, **Report a vulnerability**), with:

- clear description of the issue
- impact and attack scenario
- steps to reproduce
- affected versions/commits

## Scope Notes

When reporting security issues, include whether the issue affects:

- JWT acceptance (issuer, token type, audience, signature, identifier claim)
- how a local user's values reach Keycloak (attributes, the identifier, roles)
- Keycloak event handling (signature check, deduplication)
- secrets or tokens in logs or exceptions
- dependency or supply-chain concerns

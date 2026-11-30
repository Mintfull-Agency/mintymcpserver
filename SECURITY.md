# Security policy

This module exposes a PrestaShop shop to AI clients through MCP, with OAuth 2.1 and personal access keys. Security reports are taken seriously.

## Supported versions

Only the latest release receives security fixes.

## Reporting a vulnerability

Please do **not** open a public issue. Use GitHub's private vulnerability reporting instead: open the **Security** tab of this repository, then **Report a vulnerability**.

Include the module version, the PrestaShop and PHP versions, the steps to reproduce and the impact you observed. You will get an acknowledgement as soon as possible, and a fix or a mitigation will be published before any disclosure.

## Scope

In scope: the module code (MCP endpoint, OAuth server, rights checks, tools, back-office pages).

Out of scope: vulnerabilities of PrestaShop itself or of third-party modules (report them to their maintainers), and extension modules that register their own tools: an installed module runs PHP on the shop, so only install modules you trust.

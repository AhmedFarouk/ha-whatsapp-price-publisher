# HA WhatsApp Price Publisher

[![Windows x64 build](https://github.com/AhmedFarouk/ha-whatsapp-price-publisher/actions/workflows/windows-build.yml/badge.svg)](https://github.com/AhmedFarouk/ha-whatsapp-price-publisher/actions/workflows/windows-build.yml)

**PHP Native MVC · MySQL/MariaDB · .NET 8/WinForms · Edge WebView2 · Manifest V3**

A self-hosted price monitoring and controlled publishing system. It reads a configurable JSON feed, selects and monitors price fields, builds approved message templates and queues price updates to approved WhatsApp destinations through a linked WhatsApp Web session.

**Source baseline:** 3.3.7 HF5 server functionality; client protocol 334; schema version 4. HF5 server changes retain the HF4 Windows and extension builds.

[العربية](README.ar.md) · [Deployment (EN)](docs/DEPLOYMENT.en.md) · [Operations (EN)](docs/OPERATIONS.en.md) · [Security](SECURITY.md)

## Features

- Configure an HTTPS JSON source without hard-coding price field names into the message templates.
- Source-driven dashboard cards (up to 24), with selectable numeric path, label and unit, and optional manual label.
- Choose monitored fields; generate and review a message template from the configured cards.
- Price freshness and availability checks, interval and change policies, per-account settings and approved destination management.
- A server-owned queue, task reservation, pre-send approval, retry rules and reviewable delivery evidence.
- Windows x64 client with WebView2 and Microsoft Edge/Chrome browser extension as alternative workers.
- Audit/operation history, source and worker diagnostics, and code-signed Windows update support when explicitly configured.

The service is not an official WhatsApp Business API. It depends on a permitted WhatsApp Web account/session and interface availability. Use only authorized destinations and consented audiences, respect the provider's terms and applicable laws, and avoid unsolicited or abusive messaging. Observing an outgoing message in a worker session is not proof that each recipient received it.

## Architecture

| Component | Role |
| --- | --- |
| [server-wb](server-wb/) | Native PHP MVC dashboard, REST-like worker endpoints, settings, source polling and queue persistence |
| [desktop-source](desktop-source/) | Windows x64 .NET 8 WinForms/WebView2 worker |
| [server-wb/extension](server-wb/extension/) | Manifest V3 extension for Edge/Chrome |
| [server-wb/shared](server-wb/shared/) | Shared worker/browser logic |
| [server-wb/tests](server-wb/tests/) and [qa](qa/) | Source, offline regression and client-release verification |

Flow: price JSON → source field selection and validation → changed-price policy → destination queue → linked worker → target verification and server approval → send attempt → evidence and status.

When a send attempt has an uncertain outcome, the system does not automatically resend that same uncertain task. Later valid updates can proceed. If source data is missing or stale, automatic publication pauses according to the configured policy.

## Quick start

1. Deploy the contents of `server-wb/` on an HTTPS Apache/PHP 8.1+ server with `pdo_mysql`, `curl`, `mbstring` and MySQL/MariaDB. Keep protected application paths and database files inaccessible over HTTP.
2. Configure `.env` from `.env.example` in a private environment; create unique credentials and setup key. Preserve existing database/configuration when upgrading and run the documented migration checks.
3. Complete administrative setup, enter the real JSON source URL, read and select source fields, configure cards and monitoring, then generate and review the template.
4. Add and approve a test destination. Link the Windows client or browser extension; use one active worker per account.
5. Verify test sends and freshness/uncertainty handling before enabling automatic publishing.

Build the Windows client with .NET 8 SDK:

```powershell
dotnet publish desktop-source/HA.Desktop.csproj -c Release -p:PublishProfile=WindowsX64 -o publish
```

Installation/worker deployment and release signing: [English guide](docs/DEPLOYMENT.en.md) · [العربية](docs/DEPLOYMENT.md). The public repository contains source; executable distribution is separate. A trusted signature and verified update feed must be configured before enabling auto-update; never turn off OS security.

## Price source and message templates

Source fields are addressed by JSON Pointer; an illustrative example is `/metals/gold/prices/average_sell`. A template can use `{{/metals/gold/prices/average_sell|round:2}}`. Field names/paths and display order must match the actual source. In the dashboard, use source-data preview, select cards/labels/units, then generate and explicitly save a template. A preview does not send messages. Missing fields cannot be published; freshness depends on the supplier's metadata.

For configuration, workflow and troubleshooting: [English operations](docs/OPERATIONS.en.md) · [Arabic source cards (HF5)](docs/SOURCE-CARDS.md) · [Arabic operations](docs/OPERATIONS.md).

## Testing

```sh
bash server-wb/tests/run-offline.sh
dotnet run --project qa/DesktopRelease.QA.csproj
```

The Windows build workflow is available under Actions. Offline tests and a successful build do not validate actual WhatsApp behavior, delivery, database isolation or current live API freshness. Verify a permitted staging destination and isolated test database first.

## Security and rights

Never publish `.env`, pairing keys, session profiles, contacts, actual destinations, message history, credentials or logs. See [SECURITY.md](SECURITY.md). The repository is publicly readable; no open-source license has been granted.

## Related HA projects

- [HA Metals](https://github.com/AhmedFarouk/ha-metals) — precious metals/FX market-data platform and export API.
- [HA Metals Accounts](https://github.com/AhmedFarouk/ha-metals-accounts) — customer balance ledger.
- [HA HR](https://github.com/AhmedFarouk/hr) — early HR management development prototype.

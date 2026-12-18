# Deployment and release operations

[العربية](DEPLOYMENT.md) · [Project overview](../README.md)

## Server

Back up existing source, database and private configuration. Deploy the contents of `server-wb/` with `index.php` at the application root and preserve the protective .htaccess files. Use HTTPS, PHP 8.1+ with PDO MySQL, cURL and mbstring, and a dedicated MySQL/MariaDB account.

Copy .env.example to .env privately for a new setup, configure a unique setup key, and keep production data and keys outside Git. Check migrations from the repository root with `php server-wb/bin/migrate.php`. The database/schema.sql file is a schema, not a data backup. Complete setup through the protected administrative interface.

For optional download distribution, build the Windows executable and package `server-wb/extension/` with manifest.json at the archive root. See the Arabic guide for the expected release filenames. Do not publish binaries, secrets or live data in the source tree.

## Windows worker

```powershell
dotnet publish desktop-source/HA.Desktop.csproj -c Release -p:PublishProfile=WindowsX64 -o publish
```

Use the .NET 8 SDK and WebView2 Runtime on Windows x64. Configure the linked server URL and pairing key in the client privately. Run one worker per operating account. The public source does not provide a trusted signed binary. For production update distribution, configure `UpdateSignerSHA256` and `ReleaseFeedUrl`, use a trusted code-signing certificate, and publish the signed binary and stable.json on a single HTTPS host. Manifest fields are appId, version, url, size and sha256. Match the app identity and filename to the actual version. Do not weaken OS security to install an unsigned binary.

## Browser extension

Open the extensions manager in Edge or Chrome; in a controlled development environment load the reviewed unpacked manifest directory `server-wb/extension/`. Configure the linked server privately, open the official WhatsApp Web session and approve the intended tab and destination. Do not run multiple workers for the same account.

## QA

- `bash server-wb/tests/run-offline.sh` — offline PHP/Node checks.
- `dotnet run --project qa/DesktopRelease.QA.csproj` — client release QA.
- `php server-wb/tests/deployment.php --artifacts` — artifact validation after building them.
- Use a separate test database for account isolation and a permitted test destination for live end-to-end checks.

A successful source/build check is not a guarantee of live WhatsApp delivery.

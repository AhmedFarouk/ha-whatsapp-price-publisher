using System.Security.Cryptography;
using System.Text.Json;
using HA.Desktop;

var digest = Convert.ToHexString(SHA256.HashData("release"u8));
byte[] Manifest(string version = "3.3.6", string host = "https://publisher.example.com",
    string app = DesktopRelease.AppId, long size = 1234, string? sha = null) =>
    JsonSerializer.SerializeToUtf8Bytes(new
    {
        appId = app, version, size, sha256 = sha ?? digest,
        url = $"{host}/wb/desktop-updates/HA_WhatsApp_{version}_Win_x64.exe"
    });
void Check(bool condition, string name)
{
    if (!condition) throw new Exception(name);
    Console.WriteLine("PASS " + name);
}
void Reject(byte[] raw, string name)
{
    try { DesktopRelease.ParseRelease(raw); }
    catch (InvalidDataException) { Check(true, name); return; }
    Check(false, name);
}
var release = DesktopRelease.ParseRelease(Manifest());
Check(release is { Size: 1234 } && release.Version == new Version(3, 3, 6)
    && Convert.ToHexString(release.Hash) == digest, "new eligible release");
Check(DesktopRelease.ParseRelease(Manifest("3.3.5")) is null, "same release ignored");
Check(DesktopRelease.ParseRelease(Manifest("3.3.4")) is null, "downgrade ignored");
Reject(Manifest(host: "https://publisher.example.com.example.org"), "foreign host rejected");
Reject(Manifest(host: "http://publisher.example.com"), "plain HTTP rejected");
Reject(Manifest(app: "com.other.app"), "different product rejected");
Reject(Manifest(size: 200 * 1024 * 1024), "oversized release rejected");
Reject(Manifest(sha: new string('Z', 64)), "invalid digest rejected");
Check(!DesktopRelease.UpdatesConfigured, "unsigned profile cannot activate updates");

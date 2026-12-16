using System.Diagnostics;
using System.Reflection;
using System.Runtime.InteropServices;
using System.Security.Cryptography;
using System.Security.Cryptography.X509Certificates;
using System.Text.Json;
using Microsoft.Win32;

namespace HA.Desktop;

static class DesktopRelease
{
    public const string AppId = "com.haegypt.whatsapp-price-publisher";
    public const string Product = "HA WhatsApp Price Publisher";
    const string RunKey = @"Software\Microsoft\Windows\CurrentVersion\Run";
    const long MaxDownload = 150L * 1024 * 1024;
    static readonly Uri? Feed = GetFeed();
    static readonly string Signer = BuildMetadata("UpdateSignerSHA256");
    static readonly string InstallRoot = Path.Combine(
        Environment.GetFolderPath(Environment.SpecialFolder.LocalApplicationData), "HA", "PricePublisher", "releases");
    public static Version Version { get; } = typeof(DesktopRelease).Assembly.GetName().Version!;
    public static string DisplayVersion => Version.ToString(3);
    public static bool UpdatesConfigured => Feed is not null && Signer.Length == 64 && Signer.All(Uri.IsHexDigit);

    static string BuildMetadata(string key) => typeof(DesktopRelease).Assembly
        .GetCustomAttributes<AssemblyMetadataAttribute>().SingleOrDefault(a => a.Key == key)?.Value ?? "";

    static Uri? GetFeed()
    {
        return Uri.TryCreate(BuildMetadata("ReleaseFeedUrl"), UriKind.Absolute, out var uri) &&
            uri.Scheme == Uri.UriSchemeHttps && uri.IsDefaultPort &&
            uri.UserInfo.Length == 0 && uri.Query.Length == 0 && uri.Fragment.Length == 0 &&
            uri.AbsolutePath.EndsWith("/desktop-updates/stable.json", StringComparison.Ordinal) ? uri : null;
    }

    static string InstallPath(Version version) =>
        Path.Combine(InstallRoot, version.ToString(3), "HA.Desktop.exe");

    public static bool InstallAndRelaunch(bool showWindow, int profile)
    {
        var source = Environment.ProcessPath ?? throw new IOException("Executable path unavailable.");
        var target = InstallPath(Version);
        if (string.Equals(source, target, StringComparison.OrdinalIgnoreCase)) return false;
        if (File.Exists(target))
        {
            using var existing = File.OpenRead(target);
            using var incoming = File.OpenRead(source);
            if (CryptographicOperations.FixedTimeEquals(SHA256.HashData(existing), SHA256.HashData(incoming)))
            {
                Start(target, showWindow, profile);
                return true;
            }
        }

        Directory.CreateDirectory(Path.GetDirectoryName(target)!);
        var staged = target + "." + Guid.NewGuid().ToString("N") + ".stage.exe";
        try
        {
            File.Copy(source, staged);
            if (UpdatesConfigured && !IsTrustedRelease(staged, Version))
                throw new CryptographicException("Untrusted application signature.");
            File.Move(staged, target, overwrite: true);
            SetStartup(true, profile);
            Start(target, showWindow, profile);
            return true;
        }
        finally { File.Delete(staged); }
    }

    public static bool StartupEnabled
    {
        get
        {
            using var key = Registry.CurrentUser.OpenSubKey(RunKey);
            return key?.GetValue(AppId) is string;
        }
    }

    public static void SetStartup(bool enable, int profile)
    {
        using var key = Registry.CurrentUser.CreateSubKey(RunKey);
        if (enable)
        {
            var command = $"\"{InstallPath(Version)}\" --background";
            if (profile > 0) command += $" --profile {profile}";
            key.SetValue(AppId, command, RegistryValueKind.String);
        }
        else key.DeleteValue(AppId, throwOnMissingValue: false);
    }

    public static void Start(string path, bool showWindow, int profile, int waitFor = 0)
    {
        var start = new ProcessStartInfo(path) { UseShellExecute = false };
        start.ArgumentList.Add(showWindow ? "--window" : "--background");
        if (profile > 0)
        {
            start.ArgumentList.Add("--profile");
            start.ArgumentList.Add(profile.ToString(System.Globalization.CultureInfo.InvariantCulture));
        }
        if (waitFor > 0)
        {
            start.ArgumentList.Add("--wait-for");
            start.ArgumentList.Add(waitFor.ToString(System.Globalization.CultureInfo.InvariantCulture));
        }
        using var process = Process.Start(start) ?? throw new IOException("Failed to start the application.");
    }

    public static async Task<string?> DownloadUpdate(HttpClient http, CancellationToken cancellation)
    {
        if (!UpdatesConfigured) return null;
        using var response = await http.GetAsync(Feed, HttpCompletionOption.ResponseHeadersRead, cancellation);
        if (response.StatusCode == System.Net.HttpStatusCode.NotFound) return null;
        response.EnsureSuccessStatusCode();
        await using var responseStream = await response.Content.ReadAsStreamAsync(cancellation);
        byte[] header = new byte[8193];
        int count = await responseStream.ReadAtLeastAsync(header, header.Length, false, cancellation);
        if (count > 8192) throw new InvalidDataException("Release manifest too large.");
        var release = ParseRelease(header.AsSpan(0, count));
        if (release is null) return null;

        var target = InstallPath(release.Version);
        Directory.CreateDirectory(Path.GetDirectoryName(target)!);
        var pending = target + "." + Guid.NewGuid().ToString("N") + ".stage.exe";
        try
        {
            using var payload = await http.GetAsync(release.Download, HttpCompletionOption.ResponseHeadersRead, cancellation);
            payload.EnsureSuccessStatusCode();
            if (payload.Content.Headers.ContentLength is long length && length != release.Size)
                throw new InvalidDataException("Unexpected update size.");
            await using var input = await payload.Content.ReadAsStreamAsync(cancellation);
            using var hash = IncrementalHash.CreateHash(HashAlgorithmName.SHA256);
            await using (var output = new FileStream(pending, FileMode.CreateNew, FileAccess.Write, FileShare.None, 65536, useAsync: true))
            {
                byte[] buffer = new byte[65536];
                long total = 0;
                for (int read; (read = await input.ReadAsync(buffer, cancellation)) > 0;)
                {
                    total += read;
                    if (total > release.Size) throw new InvalidDataException("Update exceeds declared size.");
                    hash.AppendData(buffer, 0, read);
                    await output.WriteAsync(buffer.AsMemory(0, read), cancellation);
                }
                if (total != release.Size || !CryptographicOperations.FixedTimeEquals(hash.GetHashAndReset(), release.Hash))
                    throw new CryptographicException("Update checksum did not match.");
            }
            if (!IsTrustedRelease(pending, release.Version))
                throw new CryptographicException("Untrusted update signature or mismatched product version.");
            File.Move(pending, target, overwrite: true);
            return target;
        }
        finally { File.Delete(pending); }
    }

    internal record Release(Version Version, Uri Download, long Size, byte[] Hash);

    internal static Release? ParseRelease(ReadOnlySpan<byte> json)
    {
        var manifest = JsonSerializer.Deserialize<Manifest>(json, new JsonSerializerOptions { PropertyNameCaseInsensitive = true });
        if (Feed is null || manifest is null || manifest.AppId != AppId ||
            !Version.TryParse(manifest.Version, out var version) || version.Build < 0 ||
            version.Revision != -1 || !Uri.TryCreate(manifest.Url, UriKind.Absolute, out var download) ||
            download.Scheme != Uri.UriSchemeHttps || download.Host != Feed.Host || !download.IsDefaultPort ||
            download.UserInfo.Length != 0 || download.Query.Length != 0 || download.Fragment.Length != 0 ||
            download.AbsolutePath != new Uri(Feed, $"HA_WhatsApp_{version}_Win_x64.exe").AbsolutePath ||
            manifest.Size is <= 0 or > MaxDownload || manifest.Sha256 is not { Length: 64 } ||
            !manifest.Sha256.All(Uri.IsHexDigit))
            throw new InvalidDataException("Invalid release manifest.");
        if (version <= System.Version.Parse(DisplayVersion)) return null;
        return new Release(version, download, manifest.Size, Convert.FromHexString(manifest.Sha256));
    }

    sealed record Manifest(string AppId, string Version, string Url, long Size, string Sha256);

    static bool IsTrustedRelease(string path, Version version)
    {
        if (!UpdatesConfigured || !VerifyAuthenticode(path)) return false;
        using var signer = new X509Certificate2(X509Certificate.CreateFromSignedFile(path));
        if (!CryptographicOperations.FixedTimeEquals(signer.GetCertHash(HashAlgorithmName.SHA256), Convert.FromHexString(Signer)))
            return false;
        var info = FileVersionInfo.GetVersionInfo(path);
        return info.ProductName == Product && info.InternalName == "HA.Desktop.dll" &&
            info.FileMajorPart == version.Major && info.FileMinorPart == version.Minor &&
            info.FileBuildPart == version.Build && info.FilePrivatePart == 0;
    }

    static bool VerifyAuthenticode(string path)
    {
        var file = new TrustFile { Size = Marshal.SizeOf<TrustFile>(), Path = path };
        var pointer = Marshal.AllocHGlobal(file.Size);
        try
        {
            Marshal.StructureToPtr(file, pointer, false);
            var data = new TrustData
            {
                Size = Marshal.SizeOf<TrustData>(),
                UIChoice = 2, // WTD_UI_NONE
                RevocationChecks = 1, // WTD_REVOKE_WHOLECHAIN
                UnionChoice = 1, // WTD_CHOICE_FILE
                File = pointer,
                StateAction = 1, // WTD_STATEACTION_VERIFY
                ProviderFlags = 0x80 // WTD_REVOCATION_CHECK_CHAIN_EXCLUDE_ROOT
            };
            var action = new Guid("00AAC56B-CD44-11d0-8CC2-00C04FC295EE");
            var result = WinVerifyTrust(IntPtr.Zero, ref action, ref data);
            data.StateAction = 2; // WTD_STATEACTION_CLOSE
            _ = WinVerifyTrust(IntPtr.Zero, ref action, ref data);
            return result == 0;
        }
        finally
        {
            Marshal.DestroyStructure<TrustFile>(pointer);
            Marshal.FreeHGlobal(pointer);
        }
    }

    [StructLayout(LayoutKind.Sequential, CharSet = CharSet.Unicode)]
    struct TrustFile
    {
        public int Size;
        [MarshalAs(UnmanagedType.LPWStr)] public string Path;
        public IntPtr FileHandle, KnownSubject;
    }

    [StructLayout(LayoutKind.Sequential)]
    struct TrustData
    {
        public int Size;
        public IntPtr PolicyCallback, SipClient;
        public int UIChoice, RevocationChecks, UnionChoice;
        public IntPtr File;
        public int StateAction;
        public IntPtr StateData, UrlReference;
        public int ProviderFlags, UIContext;
        public IntPtr SignatureSettings;
    }

    [DllImport("wintrust.dll", ExactSpelling = true)]
    static extern int WinVerifyTrust(IntPtr window, ref Guid action, ref TrustData data);
}

#if SIPLAH_WEBVIEW
using System;
using System.Collections.Generic;
using System.Diagnostics;
using System.Drawing;
using System.IO;
using System.Linq;
using System.Net.Http;
using System.Text;
using System.Text.Json;
using System.Threading.Tasks;
using System.Windows.Forms;
using Microsoft.Web.WebView2.Core;
using Microsoft.Web.WebView2.WinForms;

namespace ARKASBridge;

/// <summary>
/// Helper login resmi SiPLah. Hanya membuka halaman login resmi di WebView2,
/// membaca dua cookie sesi yang diizinkan untuk domain tokoladang.co.id, lalu
/// mengirimkannya ke server aplikasi. Dengan --code, sesi langsung terikat ke
/// pemilik kode pairing aplikasi. Tanpa --code (pairing terbalik), server
/// menitipkan sesi dan helper menampilkan kode pendek yang dimasukkan pengguna
/// di halaman Integrasi SiPLah untuk mengklaim sesi itu.
/// Helper tidak pernah membaca/menyimpan kata sandi, OTP, atau kode autentikator.
/// </summary>
internal sealed class SiplahLoginForm : Form
{
    private const string LoginUrl = "https://siplah.tokoladang.co.id/login";
    private static readonly string[] CookieProbeUrls =
    {
        "https://siplah.tokoladang.co.id/",
        "https://api-siplah.tokoladang.co.id/",
    };
    private static readonly string[] AllowedCookieNames = { "api_siplah_session", "XSRF-TOKEN" };
    private static readonly HttpClient Http = CreateHttpClient();

    private readonly string _server;
    private readonly string? _code;
    private readonly string _endpoint;
    private string? _pendingCode;
    private string? _claimToken;
    private bool _awaitingClaim;
    private readonly WebView2 _webView = new() { Dock = DockStyle.Fill };
    private readonly Label _statusLabel = new()
    {
        Dock = DockStyle.Fill,
        AutoSize = false,
        TextAlign = ContentAlignment.MiddleLeft,
        ForeColor = Color.FromArgb(29, 78, 216),
        Font = new Font("Segoe UI", 9.5f, FontStyle.Bold),
        Text = "Menyiapkan jendela login resmi SiPLah...",
    };
    private readonly System.Windows.Forms.Timer _pollTimer = new() { Interval = 1500 };
    private readonly System.Windows.Forms.Timer _closeTimer = new() { Interval = 1200 };
    private bool _polling;
    private bool _finished;
    private bool _webViewReady;
    private int _resultCode = 1;
    private string _lastAttemptSignature = string.Empty;
    private DateTimeOffset _nextAttemptAt = DateTimeOffset.MinValue;

    private const int RetryDelaySeconds = 8;
    private const int RateLimitDelaySeconds = 20;

    private SiplahLoginForm(string server, string? code)
    {
        _server = server;
        _code = code;
        _endpoint = server.TrimEnd('/') + (code is null ? "/siplah/helper/pending" : "/siplah/helper/session");

        Text = "Hubungkan Akun SiPLah - ARKASBridge";
        Width = 1120;
        Height = 860;
        MinimumSize = new Size(900, 640);
        StartPosition = FormStartPosition.CenterScreen;
        BackColor = Color.White;

        string hintText = "Masuk ke akun SiPLah Anda di halaman resmi di bawah. Kata sandi, OTP, dan kode autentikator hanya diisi di halaman resmi SiPLah dan tidak pernah dibaca oleh aplikasi."
            + (server.StartsWith("http://", StringComparison.OrdinalIgnoreCase)
                ? " Perhatian: alamat server aplikasi tidak memakai HTTPS."
                : "");

        var layout = new TableLayoutPanel
        {
            Dock = DockStyle.Fill,
            ColumnCount = 1,
            RowCount = 2,
            Padding = new Padding(0),
        };
        layout.ColumnStyles.Add(new ColumnStyle(SizeType.Percent, 100f));
        layout.RowStyles.Add(new RowStyle(SizeType.Absolute, 92f));
        layout.RowStyles.Add(new RowStyle(SizeType.Percent, 100f));

        var header = new TableLayoutPanel
        {
            Dock = DockStyle.Fill,
            ColumnCount = 1,
            RowCount = 2,
            Padding = new Padding(16, 10, 16, 8),
            BackColor = Color.FromArgb(245, 247, 251),
            Margin = new Padding(0),
        };
        header.ColumnStyles.Add(new ColumnStyle(SizeType.Percent, 100f));
        header.RowStyles.Add(new RowStyle(SizeType.Percent, 100f));
        header.RowStyles.Add(new RowStyle(SizeType.Absolute, 24f));

        var hint = new Label
        {
            Dock = DockStyle.Fill,
            AutoSize = false,
            Text = hintText,
            ForeColor = Color.FromArgb(55, 65, 81),
            Font = new Font("Segoe UI", 9f),
            Margin = new Padding(0),
        };
        header.Controls.Add(hint, 0, 0);
        header.Controls.Add(_statusLabel, 0, 1);

        layout.Controls.Add(header, 0, 0);
        layout.Controls.Add(_webView, 0, 1);
        Controls.Add(layout);

        _pollTimer.Tick += async (_, _) => await PollAsync();
        _closeTimer.Tick += (_, _) =>
        {
            _closeTimer.Stop();
            Close();
        };
    }

    public static int Run(string server, string? code)
    {
        if (!TryNormalizeServer(server, out var normalizedServer))
        {
            Console.Error.WriteLine("Parameter --server harus berupa URL http atau https yang valid.");
            return 1;
        }

        Application.SetHighDpiMode(HighDpiMode.SystemAware);
        Application.EnableVisualStyles();
        Application.SetCompatibleTextRenderingDefault(false);

        using var form = new SiplahLoginForm(normalizedServer, code);
        Application.Run(form);

        switch (form._resultCode)
        {
            case 0:
                Console.WriteLine("OK: Akun SiPLah berhasil terhubung.");
                break;
            case 2:
                Console.Error.WriteLine("GAGAL: Kode penghubung tidak valid atau sudah kedaluwarsa. Jalankan ulang helper untuk kode baru.");
                break;
            case 3:
                Console.Error.WriteLine("GAGAL: Jendela login WebView2 tidak dapat dijalankan pada komputer ini.");
                break;
            default:
                Console.Error.WriteLine("DIBATALKAN: Jendela ditutup sebelum akun SiPLah terhubung.");
                break;
        }

        return form._resultCode;
    }

    protected override async void OnShown(EventArgs e)
    {
        base.OnShown(e);
        await InitializeWebViewAsync();
    }

    protected override void OnFormClosing(FormClosingEventArgs e)
    {
        _pollTimer.Stop();
        _closeTimer.Stop();
        base.OnFormClosing(e);
    }

    private async Task InitializeWebViewAsync()
    {
        try
        {
            string userDataFolder = Path.Combine(
                Environment.GetFolderPath(Environment.SpecialFolder.LocalApplicationData),
                "SPJBOSP",
                "ARKASBridgeWebView2");
            Directory.CreateDirectory(userDataFolder);

            CoreWebView2Environment environment = await CoreWebView2Environment.CreateAsync(null, userDataFolder);
            await _webView.EnsureCoreWebView2Async(environment);

            CoreWebView2 core = _webView.CoreWebView2;
            core.Settings.AreDevToolsEnabled = false;
            core.NewWindowRequested += (_, args) =>
            {
                args.Handled = true;
                try
                {
                    Process.Start(new ProcessStartInfo(args.Uri) { UseShellExecute = true });
                }
                catch
                {
                    // Pop-up eksternal opsional; kegagalan membuka browser tidak menghentikan login.
                }
            };
            core.NavigationCompleted += (_, args) =>
            {
                if (args.IsSuccess && _statusLabel.Text.StartsWith("Membuka", StringComparison.Ordinal))
                {
                    SetStatus("Masuk melalui halaman resmi SiPLah. Jendela akan menghubungkan akun secara otomatis setelah login berhasil.");
                }
            };

            _webViewReady = true;
            core.Navigate(LoginUrl);
            _pollTimer.Start();
        }
        catch (WebView2RuntimeNotFoundException)
        {
            FailWith(
                "Microsoft Edge WebView2 Runtime belum terpasang. Pasang WebView2 Runtime dari situs resmi Microsoft lalu jalankan ulang perintah ini.",
                3);
        }
        catch (Exception exception)
        {
            FailWith("Jendela login SiPLah gagal dibuka: " + exception.Message, 3);
        }
    }

    private async Task PollAsync()
    {
        if (_polling || _finished || !_webViewReady || _webView.CoreWebView2 is null)
        {
            return;
        }

        _polling = true;

        try
        {
            if (_awaitingClaim)
            {
                await PollClaimStatusAsync();
                return;
            }

            CoreWebView2 core = _webView.CoreWebView2;
            var collected = new Dictionary<string, CoreWebView2Cookie>(StringComparer.Ordinal);

            foreach (string probeUrl in CookieProbeUrls)
            {
                IReadOnlyList<CoreWebView2Cookie> cookies = await core.CookieManager.GetCookiesAsync(probeUrl);

                foreach (CoreWebView2Cookie cookie in cookies)
                {
                    if (!AllowedCookieNames.Contains(cookie.Name, StringComparer.Ordinal))
                    {
                        continue;
                    }
                    if (string.IsNullOrEmpty(cookie.Value) || cookie.Value.Length > 16384)
                    {
                        continue;
                    }
                    if (!IsAllowedCookieDomain(cookie.Domain))
                    {
                        continue;
                    }

                    string key = cookie.Name + "|" + cookie.Domain + "|" + cookie.Path;
                    collected[key] = cookie;
                }
            }

            bool hasSession = collected.Values.Any(cookie =>
                cookie.Name == "api_siplah_session" && !string.IsNullOrEmpty(cookie.Value));

            if (!hasSession)
            {
                SetStatus("Menunggu Anda masuk di halaman resmi SiPLah...");
                return;
            }

            // Halaman SiPLah dapat menyetel api_siplah_session untuk tamu sebelum
            // login selesai. Kirim ulang hanya bila nilai cookie berubah atau jeda
            // retry sudah lewat agar tidak menghabiskan throttle server (10/menit).
            string signature = string.Join("\n", collected.Values
                .OrderBy(cookie => cookie.Name, StringComparer.Ordinal)
                .ThenBy(cookie => cookie.Domain, StringComparer.Ordinal)
                .ThenBy(cookie => cookie.Path, StringComparer.Ordinal)
                .Select(cookie => cookie.Name + "|" + cookie.Value + "|" + cookie.Domain + "|" + cookie.Path));

            DateTimeOffset now = DateTimeOffset.UtcNow;
            if (signature == _lastAttemptSignature && now < _nextAttemptAt)
            {
                return;
            }

            _lastAttemptSignature = signature;
            _nextAttemptAt = now.AddSeconds(RetryDelaySeconds);

            var payloadCookies = new List<Dictionary<string, object?>>();
            foreach (CoreWebView2Cookie cookie in collected.Values)
            {
                payloadCookies.Add(new Dictionary<string, object?>
                {
                    ["name"] = cookie.Name,
                    ["value"] = cookie.Value,
                    ["domain"] = cookie.Domain,
                    ["path"] = string.IsNullOrEmpty(cookie.Path) ? "/" : cookie.Path,
                    ["secure"] = cookie.IsSecure,
                    ["http_only"] = cookie.IsHttpOnly,
                    ["expires"] = cookie.IsSession
                        ? null
                        : new DateTimeOffset(DateTime.SpecifyKind(cookie.Expires.ToUniversalTime(), DateTimeKind.Utc)).ToUnixTimeSeconds(),
                });
            }

            SetStatus("Login terdeteksi. Menghubungkan akun ke aplikasi...");

            var payloadData = new Dictionary<string, object?>
            {
                ["cookies"] = payloadCookies,
            };
            if (_code is not null)
            {
                payloadData["code"] = _code;
            }
            string payload = JsonSerializer.Serialize(payloadData);

            using var request = new HttpRequestMessage(HttpMethod.Post, _endpoint)
            {
                Content = new StringContent(payload, Encoding.UTF8, "application/json"),
            };
            request.Headers.Accept.ParseAdd("application/json");
            request.Headers.TryAddWithoutValidation("User-Agent", "SPJ-BOSP-ARKASBridge/1.0");

            using HttpResponseMessage response = await Http.SendAsync(request);
            string body = await response.Content.ReadAsStringAsync();
            JsonElement? parsed = TryParseJsonObject(body);
            string? status = parsed is not null && parsed.Value.TryGetProperty("status", out JsonElement statusElement) && statusElement.ValueKind == JsonValueKind.String
                ? statusElement.GetString()
                : null;
            string? message = parsed is not null && parsed.Value.TryGetProperty("message", out JsonElement messageElement) && messageElement.ValueKind == JsonValueKind.String
                ? messageElement.GetString()
                : null;

            if (response.IsSuccessStatusCode && string.Equals(status, "connected", StringComparison.OrdinalIgnoreCase))
            {
                _finished = true;
                _resultCode = 0;
                _pollTimer.Stop();
                SetStatus("Berhasil. Akun SiPLah terhubung. Jendela akan ditutup...");
                _closeTimer.Start();
                return;
            }

            if (response.IsSuccessStatusCode && string.Equals(status, "pending", StringComparison.OrdinalIgnoreCase))
            {
                _pendingCode = GetString(parsed, "code");
                _claimToken = GetString(parsed, "claim_token");
                if (!string.IsNullOrWhiteSpace(_pendingCode) && !string.IsNullOrWhiteSpace(_claimToken))
                {
                    _awaitingClaim = true;
                    _pollTimer.Interval = 3000;
                    Console.WriteLine("KODE PENGHUBUNG: " + _pendingCode);
                    Console.WriteLine("Masukkan kode itu di halaman Integrasi SiPLah pada aplikasi SPJ BOSP.");
                    SetStatus("Kode penghubung Anda: " + _pendingCode + " — masukkan kode ini di halaman Integrasi SiPLah. Jendela ini menunggu sampai kode diklaim.");
                    return;
                }
            }

            if ((int)response.StatusCode == 422 || string.Equals(status, "invalid_code", StringComparison.OrdinalIgnoreCase))
            {
                _resultCode = 2;
                _pollTimer.Stop();
                SetStatus(message ?? "Kode penghubung tidak valid atau sudah kedaluwarsa. Jalankan ulang helper untuk kode baru.");
                return;
            }

            if ((int)response.StatusCode == 429)
            {
                int delay = RetryAfterSeconds(response) ?? RateLimitDelaySeconds;
                _nextAttemptAt = DateTimeOffset.UtcNow.AddSeconds(delay);
                SetStatus("Terlalu banyak percobaan ke server aplikasi. Mencoba lagi dalam " + delay + " detik...");
                return;
            }

            if ((int)response.StatusCode == 409)
            {
                _nextAttemptAt = DateTimeOffset.UtcNow.AddSeconds(RetryDelaySeconds);
                SetStatus((message ?? "Server belum dapat memverifikasi sesi SiPLah.") + " Mencoba lagi...");
                return;
            }

            _nextAttemptAt = DateTimeOffset.UtcNow.AddSeconds(RetryDelaySeconds);
            SetStatus("Menunggu sesi SiPLah siap... (" + (message ?? "HTTP " + (int)response.StatusCode) + ")");
        }
        catch (HttpRequestException)
        {
            _nextAttemptAt = DateTimeOffset.UtcNow.AddSeconds(RetryDelaySeconds);
            SetStatus("Server aplikasi belum dapat dihubungi. Mencoba lagi...");
        }
        catch (TaskCanceledException)
        {
            _nextAttemptAt = DateTimeOffset.UtcNow.AddSeconds(RetryDelaySeconds);
            SetStatus("Server aplikasi tidak menjawab. Mencoba lagi...");
        }
        catch (Exception)
        {
            _nextAttemptAt = DateTimeOffset.UtcNow.AddSeconds(RetryDelaySeconds);
            SetStatus("Gagal membaca sesi SiPLah. Mencoba lagi...");
        }
        finally
        {
            _polling = false;
        }
    }

    private async Task PollClaimStatusAsync()
    {
        if (string.IsNullOrWhiteSpace(_claimToken))
        {
            return;
        }

        string payload = JsonSerializer.Serialize(new Dictionary<string, object?>
        {
            ["claim_token"] = _claimToken,
        });

        using var request = new HttpRequestMessage(HttpMethod.Post, _server.TrimEnd('/') + "/siplah/helper/pending/status")
        {
            Content = new StringContent(payload, Encoding.UTF8, "application/json"),
        };
        request.Headers.Accept.ParseAdd("application/json");
        request.Headers.TryAddWithoutValidation("User-Agent", "SPJ-BOSP-ARKASBridge/1.0");

        using HttpResponseMessage response = await Http.SendAsync(request);
        string body = await response.Content.ReadAsStringAsync();
        JsonElement? parsed = TryParseJsonObject(body);
        string? status = GetString(parsed, "status");

        if (string.Equals(status, "claimed", StringComparison.OrdinalIgnoreCase))
        {
            _finished = true;
            _resultCode = 0;
            _pollTimer.Stop();
            SetStatus("Berhasil. Akun SiPLah terhubung. Jendela akan ditutup...");
            _closeTimer.Start();
            return;
        }

        if (string.Equals(status, "expired", StringComparison.OrdinalIgnoreCase))
        {
            _resultCode = 2;
            _pollTimer.Stop();
            SetStatus("Kode penghubung kedaluwarsa sebelum dimasukkan di aplikasi. Tutup jendela ini lalu jalankan ulang helper untuk kode baru.");
            return;
        }

        SetStatus("Kode penghubung Anda: " + _pendingCode + " — masukkan kode ini di halaman Integrasi SiPLah. Jendela ini menunggu sampai kode diklaim.");
    }

    private static int? RetryAfterSeconds(HttpResponseMessage response)
    {
        var retryAfter = response.Headers.RetryAfter;
        if (retryAfter?.Delta is TimeSpan delta)
        {
            return Math.Max(5, (int)Math.Ceiling(delta.TotalSeconds));
        }
        if (retryAfter?.Date is DateTimeOffset date)
        {
            return Math.Max(5, (int)Math.Ceiling((date - DateTimeOffset.UtcNow).TotalSeconds));
        }

        return null;
    }

    private static string? GetString(JsonElement? parsed, string property)
    {
        return parsed is not null
            && parsed.Value.TryGetProperty(property, out JsonElement element)
            && element.ValueKind == JsonValueKind.String
                ? element.GetString()
                : null;
    }

    private void FailWith(string message, int resultCode)
    {
        _pollTimer.Stop();
        _resultCode = resultCode;
        SetStatus(message);
        Console.Error.WriteLine("GAGAL: " + message);
        MessageBox.Show(this, message, "ARKASBridge - SiPLah", MessageBoxButtons.OK, MessageBoxIcon.Error);
        Close();
    }

    private void SetStatus(string text)
    {
        if (IsDisposed)
        {
            return;
        }

        _statusLabel.Text = text;
    }

    private static bool TryNormalizeServer(string server, out string normalized)
    {
        normalized = string.Empty;

        if (!Uri.TryCreate(server.Trim(), UriKind.Absolute, out Uri? uri)
            || (uri.Scheme != Uri.UriSchemeHttp && uri.Scheme != Uri.UriSchemeHttps)
            || string.IsNullOrEmpty(uri.Host))
        {
            return false;
        }

        string basePath = uri.AbsolutePath == "/" ? string.Empty : uri.AbsolutePath.TrimEnd('/');
        normalized = uri.GetLeftPart(UriPartial.Authority) + basePath;
        return true;
    }

    private static bool IsAllowedCookieDomain(string domain)
    {
        string normalized = (domain ?? string.Empty).Trim().TrimStart('.').ToLowerInvariant();
        return normalized == "tokoladang.co.id" || normalized.EndsWith(".tokoladang.co.id", StringComparison.Ordinal);
    }

    private static JsonElement? TryParseJsonObject(string body)
    {
        try
        {
            using JsonDocument document = JsonDocument.Parse(body);
            if (document.RootElement.ValueKind == JsonValueKind.Object)
            {
                return document.RootElement.Clone();
            }
        }
        catch (JsonException)
        {
            // Respons non-JSON diperlakukan sebagai kegagalan sementara.
        }

        return null;
    }

    private static HttpClient CreateHttpClient()
    {
        var client = new HttpClient { Timeout = TimeSpan.FromSeconds(60) };
        return client;
    }
}
#endif

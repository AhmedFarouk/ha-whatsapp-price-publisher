using System.Diagnostics;
using System.Net.Http.Json;
using System.Security.Cryptography;
using System.Text.Json;
using System.Text.Json.Nodes;
using Microsoft.Web.WebView2.Core;
using Microsoft.Web.WebView2.WinForms;

namespace HA.Desktop;

record Settings(string Url, string Token, string Device, int Account, string[] Approved);
record Receipt(string Binding, JsonObject Body);
sealed class ApiException(string message, string code) : Exception(message) { public string Code { get; } = code; }

static class Program
{
    internal static readonly string DataRoot = Path.Combine(
        Environment.GetFolderPath(Environment.SpecialFolder.LocalApplicationData), "HA", "Publisher332");

    [STAThread] static void Main(string[] args)
    {
        var profile = ReadNumber(args, "--profile");
        var firstRun = profile == 0 && !File.Exists(Path.Combine(DataRoot, "last-profile.txt"));
        var interactive = args.Contains("--window") || (firstRun && !args.Contains("--background"));
        var sessionOnly = args.Contains("--session-only");
        if (args.Contains("--version"))
        {
            Console.WriteLine($"{DesktopRelease.AppId} {DesktopRelease.DisplayVersion}");
            return;
        }
        ApplicationConfiguration.Initialize();
        try
        {
            var previous = ReadNumber(args, "--wait-for");
            if (previous > 0)
            {
                Process? old = null;
                try { old = Process.GetProcessById(previous); }
                catch (ArgumentException) { }
                using (old)
                    if (old is not null && !old.WaitForExit(15000)) return;
            }
            _ = CoreWebView2Environment.GetAvailableBrowserVersionString();
            if (!sessionOnly && DesktopRelease.InstallAndRelaunch(interactive, profile)) return;
            using var form = new MainForm(profile, interactive, sessionOnly);
            _ = form.Handle;
            form.BeginInvoke(form.StartSession);
            Application.Run(form);
        }
        catch (WebView2RuntimeNotFoundException)
        {
            ReportProblem(interactive, "يلزم تثبيت Microsoft Edge WebView2 Runtime الرسمي ثم إعادة فتح البرنامج.");
        }
        catch (Exception ex)
        {
            ReportProblem(interactive, "تعذر تشغيل التطبيق (" + ex.GetType().Name + ").");
        }
    }

    static int ReadNumber(string[] args, string option)
    {
        var index = Array.IndexOf(args, option);
        return index >= 0 && index < args.Length - 1 && int.TryParse(args[index + 1], out var value) && value > 0 ? value : 0;
    }

    internal static void ReportProblem(bool interactive, string message)
    {
        if (interactive) MessageBox.Show(message, DesktopRelease.Product, MessageBoxButtons.OK, MessageBoxIcon.Error);
        try
        {
            Directory.CreateDirectory(DataRoot);
            File.WriteAllText(Path.Combine(DataRoot, "desktop-status.txt"), $"{DateTimeOffset.Now:O} {message}");
        }
        catch (IOException) { }
        catch (UnauthorizedAccessException) { }
    }
}

sealed class MainForm : Form
{
    const string WhatsApp = "https://web.whatsapp.com/";
    readonly string root = Program.DataRoot;
    readonly int expectedProfile;
    readonly bool sessionOnly;
    readonly HttpClient http = new(new HttpClientHandler { AllowAutoRedirect = false }) { Timeout = TimeSpan.FromSeconds(25) };
    readonly WebView2 browser = new() { Dock = DockStyle.Fill };
    readonly TextBox url = new() { Width = 285, Text = "https://elbiady.com/wb/", PlaceholderText = "رابط السيرفر HTTPS" }, token = new() { Width = 280, UseSystemPasswordChar = true, PlaceholderText = "مفتاح الربط" }, message = new() { Width = 300, PlaceholderText = "رسالة يدوية (فارغة = أحدث الأسعار)" };
    readonly Label status = new() { AutoSize = true, MaximumSize = new Size(950, 0), Text = "احفظ الربط أولًا" };
    readonly ComboBox destinations = new() { DropDownStyle = ComboBoxStyle.DropDownList, Width = 300 };
    readonly System.Windows.Forms.Timer timer = new() { Interval = 30000 };
    readonly NotifyIcon tray = new() { Icon = SystemIcons.Application, Text = $"HA Publisher {DesktopRelease.DisplayVersion}", Visible = true };
    readonly System.Windows.Forms.Timer updater = new() { Interval = 15 * 60 * 1000 };
    readonly CancellationTokenSource lifetime = new();
    readonly string engine = LoadEngine();
    Settings? settings;
    JsonArray available = [];
    Mutex? mutex;
    bool mutexOwned, busy, exit, initialized, localStop, permitVisible, checkingUpdate;
    string? stagedUpdate;
    int browserAccount;
    string? receiptPath;
    TaskCompletionSource<JsonNode?>? javascriptResult;
    string? javascriptNonce;
    JsonNode? authorizationJob;
    bool authorizationUsed;
    string? Folder => settings is null ? null : Path.Combine(root, "account-" + settings.Account);
    string Binding(Settings s) => Convert.ToHexString(SHA256.HashData(System.Text.Encoding.UTF8.GetBytes(s.Url + "|" + s.Token + "|" + s.Device)));

    public MainForm(int profile, bool interactive, bool sessionOnly)
    {
        expectedProfile = profile;
        this.sessionOnly = sessionOnly;
        permitVisible = interactive;
        Text = $"{DesktopRelease.Product} | {DesktopRelease.DisplayVersion}";
        Width = 1320; Height = 850; MinimumSize = new Size(720, 500);
        RightToLeft = RightToLeft.Yes; Font = new Font("Segoe UI", 10);
        var controls = new FlowLayoutPanel { Dock = DockStyle.Top, AutoSize = true, WrapContents = true, Padding = new Padding(10), FlowDirection = FlowDirection.RightToLeft };
        controls.Controls.AddRange([url, token, Button("حفظ الربط", Save), Button("اعتماد الوجهات", Approve), destinations, Button("تشخيص القناة أو المجموعة", DiagnoseSelected), Button("اختبار إرسال", () => SendSelected(false)), message, Button("إرسال يدوي", () => SendSelected(true)), Button("تشغيل تلقائي", () => Control(true)), StopButton(), Button("فحص الاتصال", Tick), status]);
        Controls.Add(browser); Controls.Add(controls);
        var menu = new ContextMenuStrip();
        menu.Items.Add("فتح البرنامج", null, (_, _) => ShowWindow());
        if (!sessionOnly)
        {
            var startup = new ToolStripMenuItem("التشغيل مع Windows") { Checked = DesktopRelease.StartupEnabled };
            startup.Click += (_, _) =>
            {
                try
                {
                    DesktopRelease.SetStartup(!startup.Checked, expectedProfile);
                    startup.Checked = !startup.Checked;
                }
                catch (Exception ex) { Program.ReportProblem(Visible, "تعذر حفظ التشغيل مع Windows (" + ex.GetType().Name + ")."); }
            };
            menu.Items.Add(startup);
            menu.Items.Add("التحقق من التحديثات", null, async (_, _) => await CheckUpdate(report: true));
        }
        menu.Items.Add("خروج", null, (_, _) => { if (busy) { SetStatus("توجد مهمة قيد التنفيذ"); return; } exit = true; Close(); });
        tray.ContextMenuStrip = menu; tray.DoubleClick += (_, _) => ShowWindow();
        timer.Tick += async (_, _) => await Run(Tick);
        updater.Tick += async (_, _) => await CheckUpdate();
        FormClosing += (_, e) => { if (!exit && e.CloseReason == CloseReason.UserClosing) { e.Cancel = true; Hide(); } };
        FormClosed += (_, _) => { lifetime.Cancel(); updater.Dispose(); timer.Dispose(); tray.Dispose(); browser.Dispose(); http.Dispose(); if (mutexOwned) mutex?.ReleaseMutex(); mutex?.Dispose(); };
    }

    static string LoadEngine()
    {
        using var stream = typeof(MainForm).Assembly.GetManifestResourceStream("HA.WhatsApp.Engine")
            ?? throw new InvalidOperationException("WhatsApp engine missing.");
        using var reader = new StreamReader(stream);
        return reader.ReadToEnd();
    }

    protected override void SetVisibleCore(bool value) => base.SetVisibleCore(value && permitVisible);

    void ShowWindow() { permitVisible = true; Show(); Activate(); }

    public async void StartSession()
    {
        await Run(LoadSavedProfile);
        if (sessionOnly || IsDisposed) return;
        try
        {
            if (DesktopRelease.StartupEnabled) DesktopRelease.SetStartup(true, expectedProfile);
        }
        catch (Exception ex)
        {
            Program.ReportProblem(false, "تعذر تحديث التشغيل مع Windows (" + ex.GetType().Name + ").");
        }
        if (!DesktopRelease.UpdatesConfigured) return;
        updater.Start();
        await CheckUpdate();
    }

    async Task CheckUpdate(bool report = false)
    {
        if (sessionOnly || checkingUpdate || stagedUpdate is not null) return;
        if (!DesktopRelease.UpdatesConfigured)
        {
            if (report) SetStatus("التحديث التلقائي ينتظر إعداد شهادة الناشر المعتمدة.");
            return;
        }
        checkingUpdate = true;
        try
        {
            using var deadline = CancellationTokenSource.CreateLinkedTokenSource(lifetime.Token);
            deadline.CancelAfter(TimeSpan.FromMinutes(4));
            stagedUpdate = await DesktopRelease.DownloadUpdate(http, deadline.Token);
            if (stagedUpdate is null && report) SetStatus("لا يوجد إصدار أحدث منشور.");
            ApplyUpdateWhenIdle();
        }
        catch (Exception ex)
        {
            if (!IsDisposed)
            {
                Program.ReportProblem(false, "تعذر التحقق من التحديث (" + ex.GetType().Name + ").");
                if (report) SetStatus("تعذر التحقق من التحديث. الإصدار الحالي مستمر.");
            }
        }
        finally { checkingUpdate = false; }
    }

    void ApplyUpdateWhenIdle()
    {
        if (busy || IsDisposed || stagedUpdate is null || (receiptPath is not null && File.Exists(receiptPath))) return;
        try
        {
            DesktopRelease.Start(stagedUpdate, Visible, expectedProfile, Environment.ProcessId);
            exit = true;
            Close();
        }
        catch (Exception ex)
        {
            stagedUpdate = null;
            Program.ReportProblem(false, "تعذر بدء الإصدار المحدّث (" + ex.GetType().Name + ").");
        }
    }
    Button Button(string text, Func<Task> f) { var b = new Button { Text = text, AutoSize = true }; b.Click += async (_, _) => await Run(f); return b; }
    Button StopButton() {
        var b=new Button{Text="إيقاف تلقائي",AutoSize=true};
        b.Click+=async (_,_)=>{localStop=true;b.Enabled=false;try{await Api("worker_control",new{enabled=false});localStop=false;SetStatus("النشر التلقائي متوقف؛ لن تبدأ مهمة تلقائية جديدة");}catch{SetStatus("توقف محليًا؛ تعذر تأكيد إيقاف السيرفر");}finally{b.Enabled=true;}};
        return b;
    }
    async Task Run(Func<Task> f) { if (busy) return; busy = true; try { await f(); } catch (Exception e) { SetStatus(e is ApiException ? e.Message : "تعذر إكمال العملية؛ تحقق من الاتصال والإعدادات: " + e.GetType().Name); } finally { busy = false; ApplyUpdateWhenIdle(); } }
    void SetStatus(string s) { status.Text = s; }
    static bool Official(string? value) => Uri.TryCreate(value, UriKind.Absolute, out var u) && u.Scheme == "https" && u.Host == "web.whatsapp.com" && u.IsDefaultPort && string.IsNullOrEmpty(u.UserInfo);
    static string NormalUrl(string input) { if (!Uri.TryCreate(input.Trim(), UriKind.Absolute, out var u) || u.Scheme != "https" || !u.IsDefaultPort || !string.IsNullOrEmpty(u.UserInfo) || !string.IsNullOrEmpty(u.Query) || !string.IsNullOrEmpty(u.Fragment)) throw new ApiException("أدخل رابط HTTPS للموقع", "URL"); var path = u.AbsolutePath; if (path.EndsWith("/index.php")) path = path[..^9]; return u.GetLeftPart(UriPartial.Authority) + path.TrimEnd('/') + "/"; }
    static JsonNode Parse(string raw) => JsonNode.Parse(raw) ?? throw new ApiException("استجابة غير صالحة", "JSON");
    static string S(JsonNode? j, string key) => j?[key]?.ToString() ?? "";
    async Task<JsonNode> Api(string action, object body, Settings? candidate = null)
    {
        var s = candidate ?? settings ?? throw new ApiException("احفظ الربط أولًا", "PAIR");
        using var req = new HttpRequestMessage(HttpMethod.Post, s.Url + "index.php?action=" + action) { Content = JsonContent.Create(body) };
        req.Headers.Add("X-HA-Token", s.Token); req.Headers.Add("X-HA-Protocol", "334"); req.Headers.Add("X-HA-Device", s.Device);
        if (s.Account > 0) req.Headers.Add("X-HA-Account", s.Account.ToString());
        using var res = await http.SendAsync(req);
        var data = Parse(await res.Content.ReadAsStringAsync());
        if (!res.IsSuccessStatusCode) throw new ApiException(S(data, "error"), S(data, "code"));
        return data;
    }
    static void WritePrivate<T>(string path, T value)
    {
        Directory.CreateDirectory(Path.GetDirectoryName(path)!);
        var temp = path + ".tmp";
        var data = ProtectedData.Protect(JsonSerializer.SerializeToUtf8Bytes(value), null, DataProtectionScope.CurrentUser);
        File.WriteAllBytes(temp, data); File.Move(temp, path, true);
    }
    static T? ReadPrivate<T>(string path) => File.Exists(path) ? JsonSerializer.Deserialize<T>(ProtectedData.Unprotect(File.ReadAllBytes(path), null, DataProtectionScope.CurrentUser)) : default;
    async Task LoadSavedProfile()
    {
        int id = expectedProfile;
        if (id <= 0 && File.Exists(Path.Combine(root, "last-profile.txt"))) int.TryParse(File.ReadAllText(Path.Combine(root, "last-profile.txt")), out id);
        if (id <= 0) return;
        var saved = ReadPrivate<Settings>(Path.Combine(root, "account-" + id, "settings.dat"));
        if (saved is null) return;
        // Keep the saved device ID and approvals when rotating an expired token.
        settings = saved; url.Text = saved.Url; token.Text = saved.Token;
        try { var state = await Api("worker_status", new { }, saved); CheckIdentity(state, saved.Account); await Adopt(saved, state); }
        catch (Exception) { SetStatus("الربط السابق غير صالح أو منتهي؛ أنشئ مفتاحًا جديدًا واحفظه"); }
    }
    void CheckIdentity(JsonNode state, int account)
    {
        if (!int.TryParse(S(state, "accountId"), out int id) || id < 1 || (account > 0 && id != account) || (expectedProfile > 0 && expectedProfile != id)) throw new ApiException("الحساب لا يطابق ملف التشغيل", "ACCOUNT");
        if (S(state, "protocol") != "334") throw new ApiException("بروتوكول غير متوافق", "PROTOCOL");
    }
    async Task Save()
    {
        var key = token.Text.Trim(); if (!System.Text.RegularExpressions.Regex.IsMatch(key, "^[a-f0-9]{64}$")) throw new ApiException("مفتاح الربط غير صالح", "TOKEN");
        var endpoint = NormalUrl(url.Text);
        var old = settings;
        if (old is not null && old.Url != endpoint) throw new ApiException("أغلق التطبيق واستخدم ملف حساب مستقلًا للموقع الآخر", "ACCOUNT");
        var candidate = new Settings(endpoint, key, old?.Device ?? Guid.NewGuid().ToString(), old?.Account ?? expectedProfile, old?.Approved ?? []);
        var state = await Api("worker_status", new { }, candidate); CheckIdentity(state, candidate.Account);
        int id = int.Parse(S(state, "accountId"));
        candidate = candidate with { Account = id, Approved = old is not null && old.Url == endpoint && old.Account == id ? old.Approved : [] };
        await Adopt(candidate, state);
    }
    async Task Adopt(Settings s, JsonNode state)
    {
        if (browserAccount != 0 && browserAccount != s.Account) throw new ApiException("لا يمكن تغيير الحساب أثناء فتح جلسة واتساب", "ACCOUNT");
        if (!mutexOwned)
        {
            mutex = new Mutex(true, "Local\\HA.Publisher332." + s.Account, out bool created);
            if (!created) { mutex.Dispose(); mutex = null; throw new ApiException("هذا الحساب يعمل في نسخة أخرى من التطبيق", "LOCK"); }
            mutexOwned = true;
        }
        settings = s; Directory.CreateDirectory(Folder!); receiptPath = Path.Combine(Folder!, "receipt.dat");
        WritePrivate(Path.Combine(Folder!, "settings.dat"), s);
        File.WriteAllText(Path.Combine(root, "last-profile.txt"), s.Account.ToString());
        LoadDestinations(state["destinations"] as JsonArray ?? []);
        if (!initialized)
        {
            var env = await CoreWebView2Environment.CreateAsync(userDataFolder: Path.Combine(Folder!, "webview"), options: new CoreWebView2EnvironmentOptions("--disable-background-timer-throttling --disable-renderer-backgrounding"));
            await browser.EnsureCoreWebView2Async(env);
            browser.CoreWebView2.NavigationStarting += (_, e) => { if (!Official(e.Uri)) e.Cancel = true; };
            browser.CoreWebView2.NewWindowRequested += (_, e) => e.Handled = true;
            browser.CoreWebView2.Settings.AreDevToolsEnabled = false;
            browser.CoreWebView2.WebMessageReceived += async (_, e) => {
                if (!Official(e.Source) || javascriptResult is null) return;
                try {
                    var data = Parse(e.WebMessageAsJson); var nonce=S(data,"nonce");
                    if (nonce != javascriptNonce) return;
                    if (S(data,"type")=="authorize") {
                        var job=authorizationJob; bool allowed=false;
                        if(job is not null&&!authorizationUsed&&(!localStop||S(job,"kind")!="auto")){
                            authorizationUsed=true;
                            try{await Api("worker_start",new{id=S(job,"id"),lease=S(job,"lease")});allowed=(!localStop||S(job,"kind")!="auto")&&javascriptNonce==nonce;}catch{}
                        }
                        if(javascriptNonce==nonce&&Official(browser.Source?.AbsoluteUri))browser.CoreWebView2.PostWebMessageAsJson(JsonSerializer.Serialize(new {nonce,authorized=allowed}));
                        return;
                    }
                    javascriptResult?.TrySetResult(data["value"]?.DeepClone());
                } catch { }
            };
            browserAccount = s.Account; initialized = true; browser.Source = new Uri(WhatsApp);
        }
        localStop = false; timer.Start(); SetStatus("تم ربط الحساب " + s.Account + "؛ سجل الدخول إلى واتساب، ثم اعتمد الوجهات واختبر الإرسال");
    }
    string DestinationKey(JsonNode? d) => S(d,"id") + "|" + S(d,"type") + "|" + S(d,"target");
    void LoadDestinations(JsonArray list)
    {
        available = (JsonArray)list.DeepClone(); destinations.Items.Clear();
        foreach (var d in available) destinations.Items.Add(S(d,"name") + " · " + S(d,"type"));
        if (destinations.Items.Count > 0) destinations.SelectedIndex = 0;
    }
    async Task Approve()
    {
        var data = await Api("worker_test_destinations", new { }); LoadDestinations(data["destinations"] as JsonArray ?? []);
        if (MessageBox.Show("اعتماد الوجهات التالية بعد التأكد من هويتها وصلاحية النشر؟\n" + string.Join("\n", available.Select(d=>S(d,"name")+" — "+S(d,"target"))), "اعتماد الوجهات", MessageBoxButtons.YesNo) != DialogResult.Yes) return;
        settings = settings! with { Approved = available.Where(d=>new[]{"chat","group","channel"}.Contains(S(d,"type"))).Select(DestinationKey).ToArray() };
        WritePrivate(Path.Combine(Folder!, "settings.dat"), settings); SetStatus("تم اعتماد الوجهات الحالية");
    }
    async Task<JsonNode?> JS(string expression,JsonNode? job=null)
    {
        if (!initialized || !Official(browser.Source?.AbsoluteUri)) throw new ApiException("جلسة واتساب غير جاهزة", "WA");
        var nonce = Guid.NewGuid().ToString("N"); javascriptNonce = nonce;
        var tcs = new TaskCompletionSource<JsonNode?>(TaskCreationOptions.RunContinuationsAsynchronously); javascriptResult = tcs; authorizationJob=job; authorizationUsed=false;
        try
        {
            var auth = "const authorize=()=>new Promise(resolve=>{let timer;const listener=e=>{if(e.data?.nonce!=='"+nonce+"')return;clearTimeout(timer);window.chrome.webview.removeEventListener('message',listener);resolve(e.data.authorized===true);};window.chrome.webview.addEventListener('message',listener);timer=setTimeout(()=>{window.chrome.webview.removeEventListener('message',listener);resolve(false);},27000);window.chrome.webview.postMessage({type:'authorize',nonce:'"+nonce+"'});});";
            var script = "(async()=>{ " + engine + "\n" + auth + "\nlet value; try{value=await (" + expression + ");}catch(e){value={status:'unknown',detail:'تعذر تنفيذ محرك واتساب'};}window.chrome.webview.postMessage({nonce:'"+nonce+"',value});})()";
            await browser.CoreWebView2.ExecuteScriptAsync(script);
            return await tcs.Task.WaitAsync(TimeSpan.FromSeconds(85));
        }
        finally { javascriptResult = null; javascriptNonce = null; authorizationJob=null; }
    }
    async Task<bool> Ready() { var v = await JS("({ready:ready(),hasDraft:!!text(composer())})"); return S(v,"ready") == "true" && S(v,"hasDraft") != "true"; }
    async Task Flush()
    {
        if (receiptPath is null || !File.Exists(receiptPath)) return;
        var r = ReadPrivate<Receipt>(receiptPath) ?? throw new ApiException("نتيجة إرسال معلقة غير قابلة للقراءة", "ACK");
        if (r.Binding != Binding(settings!)) { File.Move(receiptPath, receiptPath + ".review-"+Guid.NewGuid().ToString("N")); throw new ApiException("تم حفظ نتيجة الربط القديم للمراجعة دون تكرار", "ACK"); }
        try { await Api("worker_ack", r.Body); File.Delete(receiptPath); }
        catch (ApiException e) when (e.Code == "ACK_REJECTED") { File.Move(receiptPath, receiptPath+".review-"+Guid.NewGuid().ToString("N")); SetStatus("تأكيد قديم مرفوض؛ راجع سجل الإرسال"); }
    }
    async Task Deliver(JsonNode job)
    {
        var d=job["destination"]; string result="failed", detail="الوجهة غير معتمدة";
        if (settings!.Approved.Contains(DestinationKey(d)))
        {
            try
            {
                var response=await JS("send("+job.ToJsonString()+",authorize)",job);
                result=S(response,"status"); detail=S(response,"detail");
                if (!new[]{"observed","failed","unknown"}.Contains(result)) { result="unknown"; detail="لم يتم تأكيد نتيجة واتساب"; }
            }
            catch (Exception ex) { result="unknown"; detail="[WEBVIEW_"+ex.GetType().Name+"] لم يتم تأكيد النتيجة. يستمر استقبال التحديثات التالية"; }
        }
        var body=new JsonObject { ["id"]=S(job,"id"), ["lease"]=S(job,"lease"), ["status"]=result, ["detail"]=detail };
        WritePrivate(receiptPath!,new Receipt(Binding(settings!),body)); await Flush();
        SetStatus("مهمة #"+S(job,"id")+": "+detail);
    }
    async Task Tick()
    {
        if(settings is null||!initialized||localStop)return;
        await Flush();
        if(!await Ready()){SetStatus("سجل الدخول إلى واتساب أو أغلق المسودة الحالية");return;}
        var tick=await Api("worker_tick",new{});
        if(S(tick,"scan")=="true"){var scan=await JS("({names:names(),channelMode:rows(true).length>0})");if(scan is not null)await Api("worker_chats",scan);}
        var reply=await Api("worker_claim",new{});
        if(reply["job"] is JsonNode job)await Deliver(job);else SetStatus(S(tick,"pollError") is { Length: >0 } error?error:"متصل؛ لا توجد مهمة");
    }
    async Task DiagnoseSelected()
    {
        if (destinations.SelectedIndex < 0 || settings is null)
            throw new ApiException("اختر وجهة معتمدة", "DESTINATION");
        var destination = available[destinations.SelectedIndex];
        if (destination is null || !settings.Approved.Contains(DestinationKey(destination)) || S(destination, "type") is not ("channel" or "group"))
            throw new ApiException("اختر قناة أو مجموعة معتمدة", "DESTINATION");
        if (!await Ready()) throw new ApiException("جلسة واتساب غير جاهزة أو توجد مسودة", "WA");
        var result = await JS("diagnosePublication(" + destination.ToJsonString() + ")");
        SetStatus(S(result, "verified") == "true"
            ? "تم فتح الوجهة والتحقق من رابطها ومحرر النشر. لم تُرسل أي رسالة."
            : "تعذر التحقق من الوجهة: " + (S(result, "error") is { Length: > 0 } error ? error : "محرر النشر غير جاهز"));
    }
    async Task SendSelected(bool manual)
    {
        if(destinations.SelectedIndex<0||settings is null)throw new ApiException("اختر وجهة معتمدة", "DESTINATION");
        var d=available[destinations.SelectedIndex];if(!settings.Approved.Contains(DestinationKey(d)))throw new ApiException("اعتمد الوجهات أولًا", "DESTINATION");
        if(MessageBox.Show("إرسال فعلي إلى "+S(d,"name")+"؟", "تأكيد", MessageBoxButtons.YesNo)!=DialogResult.Yes)return;
        await Flush(); if(!await Ready())throw new ApiException("جلسة واتساب غير جاهزة أو توجد مسودة", "WA");
        var reply=await Api(manual?"worker_manual_send":"worker_test_send",new { id=S(d,"id"),destination=d,message=manual?message.Text:"" });
        if(reply["job"] is JsonNode job)await Deliver(job);
    }
    async Task Control(bool enabled)
    {
        if(!enabled)localStop=true;
        if(enabled&&!await Ready())throw new ApiException("جلسة واتساب غير جاهزة", "WA");
        await Api("worker_control",new{enabled});localStop=false; SetStatus(enabled?"النشر التلقائي مفعل":"النشر التلقائي متوقف؛ الإرسال اليدوي متاح");
        if(enabled)await Tick();
    }
}

// ============================================================================
//  SETUP FORM
//  ANO ITO : Ang setup wizard ng Koppel PC Monitor.
//    Bagong install : Welcome > Tokens > Location > Installing > Done
//    May update     : Welcome (Update lang ang button) > Updating > Done
//    Naka-install na: Manage (Control Panel / Add tokens / Repair / Uninstall)
//    Uninstall      : Confirm > Uninstalling > Done
//  GAMIT   : Installer.Install / Installer.Uninstall (naka-Task.Run, may progress)
// ============================================================================
using System;
using System.Collections.Generic;
using System.Diagnostics;
using System.Drawing;
using System.IO;
using System.Linq;
using System.Threading.Tasks;
using System.Windows.Forms;

namespace Koppel.PcMonitor
{
    internal enum SetupStart { Auto, Uninstall, UninstallNow }

    internal sealed class SetupForm : Form
    {
        private readonly InstalledInfo info;
        private readonly bool isUpdate, isDowngrade, isSame;

        // ----- layout
        private readonly GradientPanel side = new GradientPanel();
        private readonly StepList steps = new StepList();
        private readonly Panel content = new Panel { Dock = DockStyle.Fill, BackColor = Color.White };
        private readonly Panel footer = new Panel { Dock = DockStyle.Bottom, Height = Theme.S(68), BackColor = Color.White };
        private readonly KButton btnNext = new KButton("Next", BtnKind.Primary);
        private readonly KButton btnBack = new KButton("Back", BtnKind.Secondary);
        private readonly KButton btnCancel = new KButton("Cancel", BtnKind.Ghost);
        private Action onNext, onBack;
        private string[] stepNames = new string[0];
        private bool busy;

        // ----- mga page
        private Panel pWelcome, pTokens, pLocation, pProgress, pDone, pManage, pUninstall;

        // tokens page
        private KInput tokenBox;
        private Label tokenCount;
        private KButton btnCheck;
        private Panel tokenResults;
        private KProgress tokenBusy;
        // location page
        private KInput dirBox;
        private Label spaceLabel;
        private KToggle tTray, tStart, tDesktop, tCert, tRdp;
        // progress page
        private Label progTitle, progStep;
        private KProgress progBar;
        private Label progPct;
        private Panel progLog;
        // done page
        private HeroIcon doneIcon;
        private Label doneTitle, doneText;
        private Panel doneResults;
        private KToggle tOpenPanel;
        // uninstall page
        private KToggle tKeepData;

        private readonly Label footNote = new Label { Dock = DockStyle.Fill, TextAlign = ContentAlignment.MiddleLeft, ForeColor = Theme.Muted, Font = Theme.Small, BackColor = Color.White, AutoEllipsis = true };
        private readonly KProgress fetchBar = new KProgress { Dock = DockStyle.Top, Visible = false };

        public SetupForm(InstalledInfo info, SetupStart start, bool keepData = false, bool fetchLatest = false, string relaunchArgs = "")
        {
            this.info = info;
            if (info.Installed && info.Version != null)
            {
                var me = new Version(AppInfo.Version.Major, AppInfo.Version.Minor, AppInfo.Version.Build);
                isUpdate = me > info.Version;
                isDowngrade = me < info.Version;
                isSame = me == info.Version;
            }
            else if (info.Installed) isSame = true;

            Text = AppInfo.Name + " Setup";
            Icon = Assets.AppIcon(32);
            Font = Theme.Body;
            AutoScaleMode = AutoScaleMode.None;
            BackColor = Color.White;
            StartPosition = FormStartPosition.CenterScreen;
            ClientSize = Theme.Sz(880, 600);
            MinimumSize = Theme.Sz(780, 560);
            MaximizeBox = true;

            BuildShell();
            BuildPages();

            if (start == SetupStart.UninstallNow)
            {
                GoUninstall();
                tKeepData.Checked = keepData;
                Shown += async (s, e) => await RunUninstall();
            }
            else if (start == SetupStart.Uninstall) GoUninstall();
            else if (info.Installed && !isUpdate) GoManage();
            else GoWelcome();

            // "Cloud" setup: kunin muna ang pinakabagong version sa server
            if (fetchLatest && start == SetupStart.Auto) Shown += async (s, e) => await FetchLatest(relaunchArgs);
        }

        // ================================================================ SHELL
        private void BuildShell()
        {
            // --- kaliwang bahagi (navy): logo + mga hakbang
            side.Dock = DockStyle.Left; side.Width = Theme.S(250); side.Padding = Theme.Pad(24, 26, 20, 20);
            var logoCard = new Card { Fill = Color.White, Stroke = Color.Transparent, Radius = 12, Height = Theme.S(76), Padding = Theme.Pad(14, 10, 14, 10) };
            logoCard.Controls.Add(new PictureBox { Dock = DockStyle.Fill, Image = Assets.Logo, SizeMode = PictureBoxSizeMode.Zoom, BackColor = Color.White });
            var appName = UI.Text(AppInfo.Name, Theme.H2, Color.White, 30);
            var appSub = UI.Text("Setup · v" + AppInfo.VersionText, Theme.Small, Color.FromArgb(190, 205, 235), 22);
            steps.Height = Theme.S(260);
            var foot = new Label
            {
                Dock = DockStyle.Bottom, Height = Theme.S(40), ForeColor = Color.FromArgb(160, 180, 215), Font = Theme.Small,
                BackColor = Color.Transparent, Text = AppInfo.Publisher + "\nDeveloper: " + AppInfo.Developer,
            };
            side.Controls.Add(foot);
            UI.Stack(side, logoCard, UI.Gap(18), appName, appSub, UI.Gap(22), steps);

            // --- footer na may mga button
            footer.Padding = Theme.Pad(28, 16, 28, 16);
            var row = UI.Row(true);
            row.Dock = DockStyle.Fill;
            btnCancel.Margin = Theme.Pad(0); btnNext.Margin = Theme.Pad(8, 0, 0, 0); btnBack.Margin = Theme.Pad(8, 0, 0, 0);
            row.Controls.Add(btnNext);
            row.Controls.Add(btnBack);
            row.Controls.Add(btnCancel);
            // RightToLeft: Next (pinakakanan), Back, Cancel
            footer.Controls.Add(footNote);
            footer.Controls.Add(row);
            row.Dock = DockStyle.Right; row.Width = Theme.S(360);
            footer.Controls.Add(fetchBar);
            fetchBar.Height = Theme.S(3);
            footer.Controls.Add(new Line { Dock = DockStyle.Top });

            btnNext.Click += (s, e) => onNext?.Invoke();
            btnBack.Click += (s, e) => onBack?.Invoke();
            btnCancel.Click += (s, e) => Close();
            AcceptButton = btnNext;

            content.Padding = Theme.Pad(40, 34, 40, 10);
            Controls.Add(content);
            Controls.Add(footer);
            Controls.Add(side);
        }

        private void SetSteps(string[] names, int current) { stepNames = names; steps.Set(names, current); }
        private void SetStep(int current) => steps.Set(stepNames, current);

        private void Buttons(string next, Action nextAct, string back = null, Action backAct = null, bool cancel = true, BtnKind kind = BtnKind.Primary)
        {
            btnNext.Visible = next != null; btnNext.Text = next ?? ""; btnNext.Kind = kind; btnNext.Enabled = true; btnNext.Invalidate();
            btnBack.Visible = back != null; btnBack.Text = back ?? "";
            btnCancel.Visible = cancel; btnCancel.Enabled = true;
            onNext = nextAct; onBack = backAct;
        }

        private void Show(Panel page)
        {
            content.SuspendLayout();
            foreach (Control c in content.Controls) c.Visible = false;
            page.Visible = true;
            content.ResumeLayout();
            btnNext.Focus();
        }

        private Panel NewPage(string title, string subtitle)
        {
            var p = new Panel { Dock = DockStyle.Fill, BackColor = Color.White, Visible = false, AutoScroll = true };
            var head = UI.Text(title, Theme.Title, Theme.Text, 40);
            var sub = UI.Para(subtitle);
            p.Tag = new Control[] { head, sub, UI.Gap(20) };
            content.Controls.Add(p);
            return p;
        }

        /// <summary>Ilagay ang header + mga laman (Dock=Top, mula itaas).</summary>
        private static void Fill(Panel page, params Control[] items)
        {
            var head = (Control[])page.Tag;
            UI.Stack(page, head.Concat(items).ToArray());
        }

        private static Card Banner(string glyph, string text, string kind)
        {
            var (fg, bg) = Theme.Kind(kind);
            var c = new Card { Fill = bg, Stroke = Color.Transparent, Radius = 10, Height = Theme.S(56), Padding = Theme.Pad(14, 8, 14, 8) };
            var ic = new Label { Text = glyph, Font = Theme.Icon(12f), ForeColor = fg, Dock = DockStyle.Left, Width = Theme.S(30), TextAlign = ContentAlignment.MiddleLeft, BackColor = Color.Transparent };
            var t = new Label { Text = text, ForeColor = fg, Font = Theme.Body, Dock = DockStyle.Fill, TextAlign = ContentAlignment.MiddleLeft, BackColor = Color.Transparent, UseMnemonic = false };
            c.Controls.Add(t); c.Controls.Add(ic);
            return c;
        }

        // ================================================================ PAGES
        private void BuildPages()
        {
            // ---------------------------------------------------------- welcome
            pWelcome = NewPage(isUpdate ? "Update available" : "Welcome",
                isUpdate
                    ? $"Version {info.Version} is installed on this PC. Update to {AppInfo.VersionText}? Your tokens and settings stay as they are."
                    : $"This will install {AppInfo.Name}, the official PC monitoring app of {AppInfo.Publisher}. It reports this PC's hardware and network details to Koppel ITSM.");
            var w = new List<Control>();
            if (isUpdate) w.Add(Banner(Theme.GSync, $"Installed: v{info.Version}     →     New: v{AppInfo.VersionText}", "info"));
            else if (info.Legacy) w.Add(Banner(Theme.GInfo, "The previous PowerShell version was found. It will be replaced, and its token is kept.", "info"));
            if (w.Count > 0) w.Add(UI.Gap(18));
            w.Add(new FeatureRow(Theme.GPower, "Starts with Windows", "Runs as a background service, even before anyone signs in."));
            w.Add(new FeatureRow(Theme.GServer, "Connects by itself", "No token needed - this PC registers with Koppel ITSM and gets its own secret key."));
            w.Add(new FeatureRow(Theme.GShield, "Information only", "Sends hardware and network details. It never reads or sends passwords."));
            w.Add(new FeatureRow(Theme.GSettings, "Tray icon and Control Panel", "See the status, report now, and manage tokens and servers."));
            Fill(pWelcome, w.ToArray());

            // ----------------------------------------------------------- tokens
            pTokens = NewPage("Enter your token", "Copy the token from Koppel ITSM  >  Settings  >  PC Inventory  >  Agent token. Paste one or more (one per line) - each server picks the token it recognizes.");
            tokenBox = new KInput("Paste token(s) here", true) { Height = Theme.S(116) };
            tokenBox.Box.Font = Theme.Mono;
            tokenBox.Box.TextChanged += (s, e) => TokensChanged();
            var trow = UI.Row(false, 40);
            btnCheck = new KButton("Check tokens", BtnKind.Secondary, Theme.GSync) { Margin = Theme.Pad(0) };
            btnCheck.Click += async (s, e) => await CheckTokens();
            tokenCount = new Label { AutoSize = true, ForeColor = Theme.Muted, Font = Theme.Small, Margin = Theme.Pad(12, 10, 0, 0), BackColor = Color.Transparent };
            trow.Controls.Add(btnCheck); trow.Controls.Add(tokenCount);
            tokenResults = new Panel { Height = Theme.S(0), BackColor = Color.White };
            tokenBusy = new KProgress { Height = Theme.S(6), Visible = false };
            Fill(pTokens, tokenBox, UI.Gap(12), trow, UI.Gap(8), tokenBusy, UI.Gap(8), tokenResults);

            // --------------------------------------------------------- location
            pLocation = NewPage("Install location", "Choose where the program is installed. The default is recommended.");
            var drow = new Panel { Height = Theme.S(38), BackColor = Color.White };
            dirBox = new KInput("Install folder") { Dock = DockStyle.Fill };
            dirBox.Text = info.Installed && !string.IsNullOrEmpty(info.Dir) ? info.Dir : AppInfo.DefaultInstallDir;
            dirBox.Box.TextChanged += (s, e) => UpdateSpace();
            var browse = new KButton("Browse…", BtnKind.Secondary, Theme.GFolder) { Dock = DockStyle.Right };
            browse.Click += (s, e) => Browse();
            drow.Controls.Add(dirBox); drow.Controls.Add(new Panel { Dock = DockStyle.Right, Width = Theme.S(10), BackColor = Color.White }); drow.Controls.Add(browse);
            browse.BringToFront(); dirBox.BringToFront();
            spaceLabel = UI.Text("", Theme.Small, Theme.Muted, 26);
            var opts = UI.Text("Options", Theme.H2, Theme.Text, 34);
            tTray = new KToggle("Show the tray icon when someone signs in", "Status at a glance near the clock. The service runs either way.", true);
            tStart = new KToggle("Start menu shortcut", "Opens the Control Panel.", true);
            tDesktop = new KToggle("Desktop shortcut", null, false);
            var cert = Shell.CodeSignCert();
            tCert = new KToggle("Trust IT Koppel Inc. on this PC", "Adds the IT Koppel Inc. certificate so Windows shows a verified publisher.", true)
            { Visible = cert != null };
            tRdp = RemoteDesktop.IsHome
                ? new KToggle("Turn on Remote Desktop", "Not available: Windows Home has no Remote Desktop.", false) { Enabled = false }
                : new KToggle("Turn on Remote Desktop", "Lets IT connect or remote-control from Koppel ITSM (the user is asked first). Admin prompts always ask for an admin username and password. Office networks only, not Public.", true);
            Fill(pLocation, drow, spaceLabel, UI.Gap(10), opts, tTray, UI.Gap(4), tStart, UI.Gap(4), tDesktop, UI.Gap(4), tCert, UI.Gap(4), tRdp);

            // --------------------------------------------------------- progress
            pProgress = NewPage("Installing", "Please wait. This takes less than a minute.");
            progTitle = (Label)((Control[])pProgress.Tag)[0];
            progStep = UI.Text("Preparing", Theme.BodyBold, Theme.Text, 26);
            var prow = new Panel { Height = Theme.S(20), BackColor = Color.White };
            progBar = new KProgress { Dock = DockStyle.Fill, Height = Theme.S(10) };
            progPct = new Label { Dock = DockStyle.Right, Width = Theme.S(48), TextAlign = ContentAlignment.MiddleRight, Font = Theme.SmallBold, ForeColor = Theme.Primary, BackColor = Color.White };
            var barWrap = new Panel { Dock = DockStyle.Fill, Padding = Theme.Pad(0, 5, 0, 5), BackColor = Color.White };
            barWrap.Controls.Add(progBar);
            prow.Controls.Add(barWrap); prow.Controls.Add(progPct);
            progLog = new Panel { Height = Theme.S(0), BackColor = Color.White };
            Fill(pProgress, progStep, UI.Gap(6), prow, UI.Gap(20), progLog);

            // ------------------------------------------------------------- done
            pDone = NewPage("", "");
            var dhead = (Control[])pDone.Tag;
            doneTitle = (Label)dhead[0];
            doneText = (Label)dhead[1];
            doneIcon = new HeroIcon(64);
            var iconRow = new Panel { Height = Theme.S(80), BackColor = Color.White };
            doneIcon.Location = new Point(0, 0);
            iconRow.Controls.Add(doneIcon);
            doneResults = new Panel { Height = Theme.S(0), BackColor = Color.White };
            tOpenPanel = new KToggle("Open the Control Panel", null, true);
            pDone.Tag = new Control[] { iconRow, doneTitle, doneText, UI.Gap(18) };
            Fill(pDone, doneResults, UI.Gap(10), tOpenPanel);

            // ----------------------------------------------------------- manage
            pManage = NewPage($"{AppInfo.Name} is installed",
                $"Version {info.Version?.ToString() ?? "?"} is installed in {info.Dir}. What would you like to do?");
            var m = new List<Control>();
            if (isDowngrade)
                m.AddRange(new Control[] { Banner(Theme.GWarning, $"A newer version (v{info.Version}) is installed. This setup is v{AppInfo.VersionText}, so Repair is turned off.", "warn"), UI.Gap(14) });
            var aPanel = new ActionCard(Theme.GHome, "Open Control Panel", "See the status and manage servers, tokens and settings.");
            var aTokens = new ActionCard(Theme.GKey, "Add or change tokens", "Paste new tokens - each server picks the one it recognizes.");
            var aRepair = new ActionCard(Theme.GRepair, "Repair", "Reinstall the program files and service. Tokens and settings are kept.") { Enabled = !isDowngrade };
            var aRemove = new ActionCard(Theme.GDelete, "Uninstall", "Remove Koppel PC Monitor from this PC.", true);
            aPanel.Click += (s, e) => { OpenControlPanel(null); Close(); };
            aTokens.Click += (s, e) => GoTokens(true);
            aRepair.Click += async (s, e) => { if (!isDowngrade) await RunInstall("Repair", ExistingOptions()); };
            aRemove.Click += (s, e) => GoUninstall();
            m.AddRange(new Control[] { aPanel, aTokens, aRepair, aRemove });
            Fill(pManage, m.ToArray());

            // -------------------------------------------------------- uninstall
            pUninstall = NewPage("Uninstall " + AppInfo.Name,
                "The background service, tray icon, shortcuts and program files will be removed. This PC stops reporting to Koppel ITSM.");
            tKeepData = new KToggle("Keep my tokens and settings", "Useful if you will install it again on this PC.", false);
            Fill(pUninstall, Banner(Theme.GWarning, "PC Inventory will show this PC as offline after about 10 minutes.", "warn"), UI.Gap(18), tKeepData);
        }

        // ================================================================ FLOWS
        private void GoWelcome()
        {
            if (isUpdate)
            {
                SetSteps(new[] { "Welcome", "Update", "Done" }, 0);
                Buttons("Update", async () => await RunInstall("Update", ExistingOptions()), cancel: true);
            }
            else
            {
                // 1.3.19: walang token - kusang kumokonekta (token: Manage > Add tokens, kung kailangan)
                SetSteps(new[] { "Welcome", "Location", "Install", "Done" }, 0);
                Buttons("Next", () => GoLocation());
            }
            btnNext.Text = isUpdate ? "Update now" : "Next";
            Show(pWelcome);
        }

        private bool tokensOnly;
        private void GoTokens(bool onlyTokens)
        {
            tokensOnly = onlyTokens;
            if (onlyTokens)
            {
                SetSteps(new[] { "Manage", "Tokens", "Save", "Done" }, 1);
                Buttons("Save tokens", async () => await SaveTokensOnly(), "Back", GoManage);
            }
            else
            {
                SetStep(1);
                Buttons("Next", () => GoLocation(), "Back", GoWelcome);
            }
            Show(pTokens);
            TokensChanged();
            tokenBox.Box.Focus();
        }

        private void GoLocation()
        {
            SetStep(1);
            Buttons("Install", async () => await RunInstall("Install", NewOptions()), "Back", GoWelcome);
            UpdateSpace();
            Show(pLocation);
        }

        private void GoManage()
        {
            SetSteps(new[] { "Manage", "Working", "Done" }, 0);
            Buttons(null, null, cancel: true);
            btnCancel.Text = "Close";
            Show(pManage);
        }

        private void GoUninstall()
        {
            SetSteps(new[] { "Confirm", "Uninstall", "Done" }, 0);
            btnCancel.Text = "Cancel";
            Buttons("Uninstall", async () => await RunUninstall(), info.Installed && !uninstallOnly ? "Back" : null, GoManage, kind: BtnKind.Danger);
            Show(pUninstall);
        }
        private bool uninstallOnly => !info.Installed || Installer.IsInside(AppInfo.ExePath, Path.GetTempPath());

        // ================================================================ LATEST FROM SERVER
        private async Task FetchLatest(string relaunchArgs)
        {
            var wasNext = btnNext.Enabled;
            footNote.Text = "Checking the Koppel ITSM server for the latest version…";
            fetchBar.Visible = true; fetchBar.Marquee = true;
            btnNext.Enabled = false;
            try
            {
                var u = await Task.Run(() => Updater.Check(null));
                if (u == null || u.Version <= Updater.Mine)
                {
                    footNote.Text = u == null ? "Server not reachable - installing the version in this file." : "This is the latest version.";
                    return;
                }
                fetchBar.Marquee = false; fetchBar.Value = 0;
                footNote.Text = $"Downloading version {u.Version} from {u.Source}…";
                var prog = new Progress<int>(p => { if (p >= 0) { fetchBar.Value = p; footNote.Text = $"Downloading version {u.Version}…  {p}%"; } });
                var dir = Path.Combine(Path.GetTempPath(), "KoppelPCMonitor-setup");
                var file = await Task.Run(() => Updater.Download(u, dir, prog));
                if (IsDisposed || !Visible) return;
                footNote.Text = $"Starting setup {u.Version}…";
                Process.Start(new ProcessStartInfo(file, (relaunchArgs + " --no-fetch").Trim()) { UseShellExecute = false });
                busy = false;
                Close();
            }
            catch (Exception ex)
            {
                Log.Write("Setup: could not get the latest version - " + ex.Message);
                footNote.Text = "Could not download the latest version - installing the version in this file.";
            }
            finally
            {
                if (!IsDisposed) { fetchBar.Marquee = false; fetchBar.Visible = false; btnNext.Enabled = wasNext; }
            }
        }

        // ================================================================ TOKENS
        private List<string> Tokens => ConfigStore.ParseTokens(tokenBox.Text);

        private bool HasSavedTokens()
        {
            try { var c = ConfigStore.Load(); return c.Tokens.Count > 0 || c.Servers.Any(s => !string.IsNullOrEmpty(s.Token)); }
            catch { return false; }
        }

        private void TokensChanged()
        {
            var n = Tokens.Count;
            var raw = (tokenBox.Text ?? "").Trim();
            bool saved = !tokensOnly && (info.Legacy || HasSavedTokensCached());
            if (n > 0) { tokenCount.Text = n == 1 ? "1 token" : n + " tokens"; tokenCount.ForeColor = Theme.Success; }
            else if (raw.Length > 0) { tokenCount.Text = "This doesn't look like a token (16-64 letters and numbers)."; tokenCount.ForeColor = Theme.Danger; }
            else { tokenCount.Text = saved ? "A saved token was found - you can leave this empty." : "No token yet"; tokenCount.ForeColor = Theme.Muted; }
            btnCheck.Enabled = n > 0;
            if (pTokens.Visible) btnNext.Enabled = n > 0 || saved;
        }

        private bool? savedCache;
        private bool HasSavedTokensCached() => (savedCache ?? (savedCache = HasSavedTokens())).Value;

        private async Task CheckTokens()
        {
            var tokens = Tokens;
            if (tokens.Count == 0) return;
            SetBusy(true, keepNext: false);
            btnCheck.Text = "Checking…";
            tokenBusy.Visible = true; tokenBusy.Marquee = true;
            var rows = AppInfo.ActiveCatalog.Select(d => new ResultRow(d.Name, d.Url, "Checking…", "neutral")).ToList();
            ShowRows(tokenResults, rows, "Result");
            try
            {
                var tasks = AppInfo.ActiveCatalog.Select((d, i) => Task.Run(() =>
                {
                    var s = new ServerEntry { Id = d.Id, Name = d.Name, Url = d.Url, Alt = d.Alt, Insecure = true };
                    var t = Engine.MatchToken(s, tokens, out var r);
                    return (i, r, t);
                })).ToList();
                while (tasks.Count > 0)
                {
                    var done = await Task.WhenAny(tasks);
                    tasks.Remove(done);
                    var (i, r, t) = done.Result;
                    rows[i].Set(r.Ok ? "Token " + ConfigStore.Hint(t) + " accepted" : r.Message, Reporter.Label(r.State), Theme.KindOf(r.State));
                }
            }
            finally
            {
                btnCheck.Text = "Check tokens";
                tokenBusy.Marquee = false; tokenBusy.Visible = false;
                SetBusy(false);
                TokensChanged();
            }
        }

        private async Task SaveTokensOnly()
        {
            var tokens = Tokens;
            if (tokens.Count == 0) return;
            await RunWork("Saving tokens", "Saving tokens", p =>
            {
                p.Report(new Step(10, "Saving tokens"));
                var cfg = ConfigStore.Load();
                foreach (var t in tokens) if (!cfg.Tokens.Contains(t)) cfg.Tokens.Add(t);
                // Ang server na mali/wala ang token ay hahanapan ulit ng service
                var results = new Dictionary<string, SendResult>();
                var on = cfg.Servers.Where(s => s.Enabled).ToList();
                for (int n = 0; n < on.Count; n++)
                {
                    var s = on[n];
                    p.Report(new Step(20 + 60 * n / Math.Max(1, on.Count), "Connecting to " + s.Name));
                    SendResult r = string.IsNullOrEmpty(s.Token) ? null : Reporter.Ping(s, s.Token);
                    if (r == null || r.State == "badtoken")
                    {
                        var t = Engine.MatchToken(s, cfg.Tokens, out var mr);
                        if (t != null) s.Token = t;
                        r = mr;
                    }
                    results[s.Id] = r;
                }
                ConfigStore.Save(cfg);
                p.Report(new Step(90, "Sending the first report"));
                PipeClient.Send("reload", 3000);
                p.Report(new Step(100, "Tokens saved"));
                return results;
            }, "Tokens saved", "The service is reporting with the new tokens.");
        }

        // ================================================================ LOCATION
        private void Browse()
        {
            using (var d = new FolderBrowserDialog { Description = "Choose the install folder", ShowNewFolderButton = true })
            {
                try { d.SelectedPath = Directory.Exists(dirBox.Text) ? dirBox.Text : Path.GetDirectoryName(dirBox.Text); } catch { }
                if (d.ShowDialog(this) != DialogResult.OK) return;
                var path = d.SelectedPath;
                // Kung hindi pa "Koppel PC Monitor" ang folder, gumawa ng subfolder
                if (!path.TrimEnd('\\').EndsWith(AppInfo.Name, StringComparison.OrdinalIgnoreCase)) path = Path.Combine(path, AppInfo.Name);
                dirBox.Text = path;
            }
        }

        private string DirError()
        {
            var d = (dirBox.Text ?? "").Trim();
            if (d == "") return "Choose a folder.";
            try
            {
                if (!Path.IsPathRooted(d) || d.StartsWith(@"\\")) return "Use a folder on a local drive (for example C:\\Program Files\\…).";
                var full = Path.GetFullPath(d);
                var root = Path.GetPathRoot(full);
                if (string.Equals(full.TrimEnd('\\'), root.TrimEnd('\\'), StringComparison.OrdinalIgnoreCase)) return "Choose a folder, not the whole drive.";
                var win = Environment.GetFolderPath(Environment.SpecialFolder.Windows);
                if (full.StartsWith(win, StringComparison.OrdinalIgnoreCase)) return "The Windows folder can't be used.";
                if (!new DriveInfo(root).IsReady) return "That drive is not ready.";
            }
            catch { return "That folder name is not valid."; }
            return null;
        }

        private void UpdateSpace()
        {
            var err = DirError();
            if (err != null) { spaceLabel.Text = err; spaceLabel.ForeColor = Theme.Danger; if (pLocation.Visible) btnNext.Enabled = false; return; }
            try
            {
                var drive = new DriveInfo(Path.GetPathRoot(Path.GetFullPath(dirBox.Text)));
                spaceLabel.Text = $"Needs about 1 MB.  Free on {drive.Name.TrimEnd('\\')}: {drive.AvailableFreeSpace / 1073741824.0:0.#} GB";
            }
            catch { spaceLabel.Text = "Needs about 1 MB."; }
            spaceLabel.ForeColor = Theme.Muted;
            if (pLocation.Visible) btnNext.Enabled = true;
        }

        private InstallOptions NewOptions() => new InstallOptions
        {
            InstallDir = Path.GetFullPath(dirBox.Text.Trim()),
            Tokens = Tokens,
            TrayAtLogon = tTray.Checked,
            StartMenu = tStart.Checked,
            Desktop = tDesktop.Checked,
            TrustCert = tCert.Visible && tCert.Checked,
            EnableRdp = tRdp.Enabled && tRdp.Checked,
            EnableSupport = tRdp.Enabled && tRdp.Checked,
        };

        /// <summary>Para sa Update/Repair: panatilihin ang kasalukuyang mga setting.</summary>
        private InstallOptions ExistingOptions() => new InstallOptions
        {
            InstallDir = string.IsNullOrEmpty(info.Dir) ? AppInfo.DefaultInstallDir : info.Dir,
            TrayAtLogon = !info.Installed || Shell.TrayAutostart,
            StartMenu = !info.Installed || File.Exists(AppInfo.StartMenuShortcut),
            Desktop = File.Exists(AppInfo.DesktopShortcut),
            TrustCert = true,
            EnableRdp = !SafeOff(true),
            EnableSupport = !SafeOff(false),
        };

        private static bool SafeOff(bool rdp)
        {
            try { if (!ConfigStore.Exists) return false; var c = ConfigStore.Load(); return rdp ? c.RdpOff : c.SupportOff; } catch { return false; }
        }

        private static bool SafeSupportDone()
        {
            try { return ConfigStore.Exists && ConfigStore.Load().SupportLevel >= RemoteSupport.Level; } catch { return false; }
        }

        private static bool SafeRdpDone()
        {
            try { return ConfigStore.Exists && ConfigStore.Load().RdpApplied; } catch { return false; }
        }

        // ================================================================ RUN
        private async Task RunInstall(string verb, InstallOptions o)
        {
            string title = verb == "Install" ? "Installing" : verb == "Update" ? "Updating" : "Repairing";
            await RunWork(title, verb, p => Installer.Install(o, p, verb),
                verb == "Install" ? "Installed" : verb == "Update" ? "Updated" : "Repaired",
                verb == "Install"
                    ? $"{AppInfo.Name} is running in the background and starts with Windows."
                    : $"{AppInfo.Name} {AppInfo.VersionText} is running. Your tokens and settings were kept.",
                afterOk: () => { if (o.TrayAtLogon) Shell.StartUnelevated(Installer.TrayLink(o.InstallDir)); });
        }

        private async Task RunUninstall()
        {
            // Hindi mabubura ang folder habang dito tumatakbo ang exe: lumipat sa kopya sa TEMP
            if (Installer.IsInside(AppInfo.ExePath, info.Dir))
            {
                try
                {
                    var tmp = Path.Combine(Path.GetTempPath(), "KoppelPCMonitor-uninstall-" + Guid.NewGuid().ToString("N").Substring(0, 8) + ".exe");
                    File.Copy(AppInfo.ExePath, tmp, true);
                    Process.Start(tmp, "--uninstall --from-temp --confirmed" + (tKeepData.Checked ? " --keep-data" : ""));
                    Close();
                    return;
                }
                catch (Exception ex) { Log.Write("Uninstall relocate: " + ex.Message); }
            }
            bool keep = tKeepData.Checked;
            await RunWork("Uninstalling", "Uninstall", p => { Installer.Uninstall(p, !keep); return null; },
                "Uninstalled", $"{AppInfo.Name} was removed from this PC." + (keep ? " Your tokens and settings were kept." : ""), uninstall: true);
        }

        private async Task RunWork(string title, string verb, Func<IProgress<Step>, Dictionary<string, SendResult>> work,
                                   string doneTitleText, string doneMessage, Action afterOk = null, bool uninstall = false)
        {
            var names = stepNames.Length > 0 ? stepNames : new[] { "Start", "Working", "Done" };
            SetStep(names.Length - 2);
            progTitle.Text = title;
            progStep.Text = "Preparing";
            progBar.Value = 0; progPct.Text = "0%";
            progLog.Controls.Clear(); progLog.Height = Theme.S(0);
            Buttons(null, null, cancel: false);
            Show(pProgress);
            SetBusy(true);

            string lastText = null;
            var progress = new Progress<Step>(s =>
            {
                progBar.Value = s.Percent; progPct.Text = s.Percent + "%"; progStep.Text = s.Text;
                if (lastText != null && lastText != s.Text) AddLog(lastText);
                lastText = s.Text;
            });

            Dictionary<string, SendResult> results = null;
            Exception error = null;
            try { results = await Task.Run(() => work(progress)); }
            catch (Exception ex) { error = ex; Log.Write($"{verb} failed: {ex}"); }
            SetBusy(false);

            SetStep(names.Length - 1);
            doneResults.Controls.Clear(); doneResults.Height = Theme.S(0);
            if (error != null)
            {
                doneIcon.Set(Theme.GError, "bad");
                doneTitle.Text = verb + " failed";
                doneText.Text = error.Message + "\n\nNothing you saved was lost. Try again, or send the activity log to IT.";
                tOpenPanel.Visible = false;
                Buttons("Close", Close, "Open log", () => Shell.Open(AppInfo.LogFile), cancel: false);
            }
            else
            {
                doneIcon.Set(Theme.GCheck, "ok");
                doneTitle.Text = doneTitleText;
                doneText.Text = doneMessage;
                if (results != null && results.Count > 0)
                {
                    var cfg = SafeConfig();
                    var rows = results.Select(kv =>
                    {
                        var s = cfg?.Servers.FirstOrDefault(x => x.Id == kv.Key);
                        var name = s?.Name ?? kv.Key;
                        var r = kv.Value ?? new SendResult { State = "notoken", Message = "No token yet" };
                        var msg = r.State == "unavailable" ? "PC Inventory is not on this server yet - it will connect by itself once it is." : r.Message;
                        return new ResultRow(name, msg, Reporter.Label(r.State), Theme.KindOf(r.State));
                    }).ToList();
                    ShowRows(doneResults, rows, "Servers");
                }
                tOpenPanel.Visible = !uninstall;
                Buttons("Finish", () =>
                {
                    if (!uninstall && tOpenPanel.Checked) OpenControlPanel(null);
                    Close();
                }, cancel: false);
                afterOk?.Invoke();
            }
            Show(pDone);
        }

        private static MonitorConfig SafeConfig() { try { return ConfigStore.Load(); } catch { return null; } }

        private void AddLog(string text)
        {
            var l = new Label
            {
                Text = "   " + text, AutoSize = false, Height = Theme.Px(this, 26), Dock = DockStyle.Top,
                ForeColor = Theme.Muted, Font = Theme.Body, BackColor = Color.White, UseMnemonic = false,
                Image = Theme.GlyphImage(Theme.GCheck, Theme.Success, Theme.Px(this, 16)), ImageAlign = ContentAlignment.MiddleLeft,
                TextAlign = ContentAlignment.MiddleLeft,
            };
            progLog.Controls.Add(l);
            l.BringToFront();      // pinakahuli sa ibaba
            progLog.Height = progLog.Controls.Count * l.Height;
        }

        private void ShowRows(Panel host, List<ResultRow> rows, string caption)
        {
            host.SuspendLayout();
            host.Controls.Clear();
            int h = 0;
            var cap = UI.Text(caption, Theme.SmallBold, Theme.Muted, 24);
            var all = new List<Control> { cap };
            foreach (var r in rows) { r.Height = Theme.S(54); all.Add(r); }
            UI.Stack(host, all.ToArray());
            foreach (var c in all) h += c.Height;
            host.Height = h;
            host.ResumeLayout();
        }

        private void SetBusy(bool on, bool keepNext = false)
        {
            busy = on;
            UseWaitCursor = false;
            btnNext.Enabled = !on || keepNext; btnBack.Enabled = !on; btnCancel.Enabled = !on;
            if (pTokens.Visible) { tokenBox.Enabled = !on; btnCheck.Enabled = !on; }
        }

        private static void OpenControlPanel(string page)
        {
            // Bukas bilang ordinaryong user (hindi elevated) gamit ang naka-install na exe
            var i = Installer.Detect();
            var exe = i.Installed ? i.Exe : AppInfo.ExePath;
            try { Process.Start(new ProcessStartInfo(exe, "--control" + (page != null ? " " + page : "")) { UseShellExecute = false }); }
            catch (Exception ex) { Log.Write("Open Control Panel: " + ex.Message); }
        }

        protected override void OnFormClosing(FormClosingEventArgs e)
        {
            if (busy && e.CloseReason == CloseReason.UserClosing)
            {
                e.Cancel = true;
                System.Media.SystemSounds.Beep.Play();
                return;
            }
            base.OnFormClosing(e);
        }
    }

    // ======================================================================= Result row
    /// <summary>Isang linya: pangalan ng server, maikling paliwanag, at status pill.</summary>
    internal sealed class ResultRow : Control
    {
        private readonly string title;
        private string sub, pill, kind;

        public ResultRow(string title, string sub, string pill, string kind)
        {
            SetStyle(ControlStyles.UserPaint | ControlStyles.AllPaintingInWmPaint | ControlStyles.OptimizedDoubleBuffer | ControlStyles.ResizeRedraw, true);
            this.title = title; this.sub = sub; this.pill = pill; this.kind = kind;
            Height = Theme.S(54);
        }

        public void Set(string s, string p, string k) { sub = s; pill = p; kind = k; Invalidate(); }

        protected override void OnPaint(PaintEventArgs e)
        {
            var g = e.Graphics;
            g.Clear(Theme.BackOf(Parent));
            Theme.Smooth(g);
            var (fg, bg) = Theme.Kind(kind);
            var r = new RectangleF(0.5f, 0.5f, Width - 1.5f, Height - 7.5f);
            using (var path = Theme.Round(r, Theme.Px(this, 10)))
            using (var b = new SolidBrush(Color.White))
            using (var pen = new Pen(Theme.Border))
            {
                g.FillPath(b, path); g.DrawPath(pen, path);
            }
            int d = Theme.Px(this, 10);
            using (var b = new SolidBrush(fg)) g.FillEllipse(b, Theme.Px(this, 14), (r.Height - d) / 2f, d, d);

            // pill sa kanan
            var pf = Theme.SmallBold;
            int pw = TextRenderer.MeasureText(pill ?? "", pf).Width + Theme.Px(this, 20);
            int ph = Theme.Px(this, 24);
            var pr = new Rectangle(Width - pw - Theme.Px(this, 12), (int)(r.Height - ph) / 2, pw, ph);
            using (var path = Theme.Round(pr, ph / 2f))
            using (var b = new SolidBrush(bg)) g.FillPath(b, path);
            TextRenderer.DrawText(g, pill, pf, pr, fg, TextFormatFlags.HorizontalCenter | TextFormatFlags.VerticalCenter | TextFormatFlags.NoPrefix);

            int x = Theme.Px(this, 36), w = pr.X - x - Theme.Px(this, 10);
            var tf = TextFormatFlags.NoPrefix | TextFormatFlags.EndEllipsis | TextFormatFlags.SingleLine;
            TextRenderer.DrawText(g, title, Theme.BodyBold, new Rectangle(x, (int)(r.Height / 2) - Theme.Px(this, 19), w, Theme.Px(this, 19)), Theme.Text, tf);
            TextRenderer.DrawText(g, sub, Theme.Small, new Rectangle(x, (int)(r.Height / 2) + 1, w, Theme.Px(this, 18)), Theme.Muted, tf);
        }
    }
}

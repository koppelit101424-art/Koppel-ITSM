// ============================================================================
//  CONTROL PANEL
//  ANO ITO : Ang pangunahing window ng Koppel PC Monitor.
//    Overview         : status ng pag-uulat, mga server, info ng PC na ito
//    Servers & tokens : i-on/off, i-edit, magdagdag ng server at token
//    Settings         : interval, tray, notification, service start/stop
//    Activity         : log
//    About            : version, publisher, signature, Repair / Uninstall
//  GAMIT   : Ordinaryong user = view only (galing sa status file). Para
//            magbago, "Unlock" (UAC) dahil naka-lock sa admin ang config.
// ============================================================================
using System;
using System.Collections.Generic;
using System.Diagnostics;
using System.Drawing;
using System.IO;
using System.Linq;
using System.Runtime.InteropServices;
using System.Threading;
using System.Threading.Tasks;
using System.Windows.Forms;

namespace Koppel.PcMonitor
{
    internal sealed class ControlPanelForm : Form
    {
        public const string WindowTitle = AppInfo.Name + " - Control Panel";

        [DllImport("user32.dll")] private static extern bool SetForegroundWindow(IntPtr h);
        [DllImport("user32.dll")] private static extern bool ShowWindow(IntPtr h, int cmd);
        [DllImport("user32.dll")] private static extern bool IsIconic(IntPtr h);
        [DllImport("user32.dll", CharSet = CharSet.Unicode)] private static extern IntPtr FindWindow(string cls, string title);

        private static Mutex mutex;

        /// <summary>Kung may bukas nang Control Panel, ipakita iyon. true kung meron.</summary>
        public static bool ActivateExisting()
        {
            var h = FindWindow(null, WindowTitle + " (Administrator)");
            if (h == IntPtr.Zero) h = FindWindow(null, WindowTitle);
            if (h == IntPtr.Zero) return false;
            if (IsIconic(h)) ShowWindow(h, 9);
            SetForegroundWindow(h);
            return true;
        }

        /// <summary>Isa lang ang bukas na Control Panel; kung meron na, iyon ang ipapakita.</summary>
        public static int Run(string page)
        {
            bool first;
            try { mutex = new Mutex(true, @"Local\KoppelPCMonitor.ControlPanel", out first); }
            catch (UnauthorizedAccessException) { first = false; }     // bukas na bilang Administrator
            if (!first)
            {
                var h = FindWindow(null, WindowTitle) ;
                if (h == IntPtr.Zero) h = FindWindow(null, WindowTitle + " (Administrator)");
                if (h != IntPtr.Zero) { if (IsIconic(h)) ShowWindow(h, 9); SetForegroundWindow(h); }
                return 0;
            }
            try { Application.Run(new ControlPanelForm(page)); }
            finally { try { mutex?.ReleaseMutex(); } catch { } try { mutex?.Dispose(); } catch { } }
            return 0;
        }

        // ----- state
        private readonly bool admin = Shell.IsAdmin;
        private MonitorConfig cfg;            // admin lang
        private MonitorStatus status;
        private DateTime statusStamp;
        private string svcState = "";
        private string page = "overview";
        private bool reporting;
        private DateTime reportStarted;

        // ----- layout
        private readonly Panel sidebar = new Panel { Dock = DockStyle.Left, BackColor = Theme.Sidebar };
        private readonly Panel header = new Panel { Dock = DockStyle.Top, BackColor = Theme.Bg };
        private readonly Panel body = new BufferedPanel { Dock = DockStyle.Fill, BackColor = Theme.Bg, AutoScroll = true };
        private readonly Label hTitle = new Label { AutoSize = false, Font = Theme.H1, ForeColor = Theme.Text, BackColor = Color.Transparent, UseMnemonic = false };
        private readonly Label hSub = new Label { AutoSize = false, Font = Theme.Body, ForeColor = Theme.Muted, BackColor = Color.Transparent, UseMnemonic = false, AutoEllipsis = true };
        private readonly FlowLayoutPanel hActions = new FlowLayoutPanel { FlowDirection = FlowDirection.RightToLeft, WrapContents = false, BackColor = Color.Transparent };
        private readonly List<NavButton> nav = new List<NavButton>();
        private readonly System.Windows.Forms.Timer timer = new System.Windows.Forms.Timer { Interval = 4000 };
        private readonly ToolTip tip = new ToolTip();
        private readonly KProgress busyBar = new KProgress { Dock = DockStyle.Bottom, Visible = false };

        public ControlPanelForm(string startPage)
        {
            Text = WindowTitle + (admin ? " (Administrator)" : "");
            Icon = Assets.AppIcon(32);
            Font = Theme.Body;
            AutoScaleMode = AutoScaleMode.None;
            BackColor = Theme.Bg;
            StartPosition = FormStartPosition.CenterScreen;
            ClientSize = Theme.Sz(1040, 680);
            MinimumSize = Theme.Sz(860, 560);

            BuildSidebar();
            BuildHeader();
            Controls.Add(body);
            Controls.Add(header);
            Controls.Add(sidebar);

            LoadData();
            var valid = new[] { "overview", "servers", "settings", "activity", "about" };
            Navigate(valid.Contains(startPage ?? "") ? startPage : "overview");

            timer.Tick += (s, e) => Tick();
            timer.Start();
        }

        protected override void Dispose(bool disposing) { if (disposing) { timer.Dispose(); tip.Dispose(); } base.Dispose(disposing); }

        // ================================================================ DATA
        private void LoadData()
        {
            status = StatusStore.Read();
            statusStamp = StatusStore.LastWrite;
            svcState = Shell.ServiceState();
            if (admin)
            {
                try { cfg = ConfigStore.Load(); }
                catch (Exception ex) { cfg = null; Log.Write("Control Panel: cannot read settings - " + ex.Message); }
            }
        }

        private void Tick()
        {
            var stamp = StatusStore.LastWrite;
            var svc = Shell.ServiceState();
            bool changed = stamp != statusStamp || svc != svcState;
            bool wasReporting = reporting;
            if (reporting && (stamp != statusStamp || (DateTime.Now - reportStarted).TotalSeconds > 45)) reporting = false;
            if (!changed && reporting == wasReporting) { if (page == "overview") UpdateHeaderSub(); return; }
            status = StatusStore.Read(); statusStamp = stamp; svcState = svc;
            if (ActiveForm != this && OwnedForms.Length > 0) return;          // may bukas na dialog
            if (page != "activity") Navigate(page, keepScroll: true);
        }

        private void SaveConfig(string what)
        {
            try
            {
                ConfigStore.Save(cfg);
                PipeClient.Send("reload", 2000);
                Log.Write("Control Panel: " + what);
            }
            catch (Exception ex)
            {
                MessageBox.Show(this, "Could not save: " + ex.Message, AppInfo.Name, MessageBoxButtons.OK, MessageBoxIcon.Error);
            }
        }

        // ================================================================ SIDEBAR
        private void BuildSidebar()
        {
            sidebar.Width = Theme.S(236);
            sidebar.Padding = Theme.Pad(16, 18, 16, 16);
            var logo = new Card { Fill = Color.White, Stroke = Theme.Border, Height = Theme.S(70), Padding = Theme.Pad(14, 10, 14, 10) };
            logo.Controls.Add(new PictureBox { Dock = DockStyle.Fill, Image = Assets.Logo, SizeMode = PictureBoxSizeMode.Zoom, BackColor = Color.White });
            var name = UI.Text(AppInfo.Name, Theme.BodyBold, Theme.Text, 24);
            var ver = UI.Text("Version " + AppInfo.VersionText, Theme.Small, Theme.Muted, 20);

            var items = new[]
            {
                new NavButton("overview", "Overview", Theme.GHome),
                new NavButton("servers", "Servers & tokens", Theme.GServer),
                new NavButton("settings", "Settings", Theme.GSettings),
                new NavButton("activity", "Activity", Theme.GHistory),
                new NavButton("about", "About", Theme.GInfo),
            };
            foreach (var n in items) { var key = n.Key; n.Click += (s, e) => Navigate(key); nav.Add(n); }

            // ibaba: admin / unlock
            var bottom = new Card { Dock = DockStyle.Bottom, Height = Theme.S(admin ? 64 : 108), Fill = admin ? Theme.SuccessBg : Color.White, Stroke = admin ? Color.Transparent : Theme.Border, Padding = Theme.Pad(14, 10, 14, 12) };
            if (admin)
            {
                UI.Stack(bottom,
                    UI.Text("Administrator", Theme.BodyBold, Theme.Success, 22),
                    UI.Text("You can change settings.", Theme.Small, Theme.Success, 20));
            }
            else
            {
                var unlock = new KButton("Unlock", BtnKind.Primary, Theme.GLock) { Dock = DockStyle.Bottom, Margin = Theme.Pad(0) };
                unlock.Click += (s, e) => Unlock();
                bottom.Controls.Add(UI.Text("Viewing only. Unlock to change servers, tokens and settings.", Theme.Small, Theme.Muted, 40));
                bottom.Controls[0].Dock = DockStyle.Top;
                bottom.Controls.Add(unlock);
            }
            sidebar.Controls.Add(bottom);
            var list = new List<Control> { logo, UI.Gap(12), name, ver, UI.Gap(14) };
            list.AddRange(items);
            UI.Stack(sidebar, list.ToArray());
            var sep = new Panel { Dock = DockStyle.Right, Width = 1, BackColor = Theme.Border };
            sidebar.Controls.Add(sep);
        }

        private void Unlock()
        {
            try { mutex?.ReleaseMutex(); } catch { }
            try { mutex?.Dispose(); } catch { }
            mutex = null;
            if (Shell.RelaunchElevated("--control " + page)) Close();
            else { try { mutex = new Mutex(true, @"Local\KoppelPCMonitor.ControlPanel", out _); } catch { } }
        }

        // ================================================================ HEADER
        private void BuildHeader()
        {
            header.Height = Theme.S(92);
            header.Padding = Theme.Pad(32, 22, 32, 8);
            hActions.Dock = DockStyle.Right; hActions.Width = Theme.S(520); hActions.Padding = Theme.Pad(0, 8, 0, 0);
            var text = new Panel { Dock = DockStyle.Fill, BackColor = Color.Transparent };
            hTitle.Dock = DockStyle.Top; hTitle.Height = Theme.S(36);
            hSub.Dock = DockStyle.Top; hSub.Height = Theme.S(22);
            text.Controls.Add(hSub); text.Controls.Add(hTitle);
            busyBar.Height = Theme.S(4);
            header.Controls.Add(text);
            header.Controls.Add(hActions);
            header.Controls.Add(busyBar);
        }

        private void SetHeader(string title, string sub, params Control[] actions)
        {
            hTitle.Text = title; hSub.Text = sub;
            hActions.SuspendLayout();
            hActions.Controls.Clear();
            foreach (var a in actions) hActions.Controls.Add(a);       // RightToLeft: unang action = pinakakanan
            hActions.ResumeLayout();
        }

        private void UpdateHeaderSub()
        {
            if (page != "overview") return;
            hSub.Text = OverviewSub();
        }

        // ================================================================ NAVIGATION
        private void Navigate(string key, bool keepScroll = false)
        {
            var scroll = keepScroll && page == key ? body.VerticalScroll.Value : 0;
            page = key;
            busyBar.Visible = reporting; busyBar.Marquee = reporting;
            foreach (var n in nav) n.Selected = n.Key == key;
            body.SuspendLayout();
            var old = body.Controls.Cast<Control>().ToList();
            body.Controls.Clear();
            foreach (var c in old) c.Dispose();
            body.Padding = Theme.Pad(32, 6, 32, 28);

            var items = new List<Control>();
            if (!admin && (key == "servers" || key == "settings")) items.AddRange(new Control[] { ViewOnlyBanner(), UI.Gap(14) });
            switch (key)
            {
                case "servers": items.AddRange(ServersPage()); break;
                case "settings": items.AddRange(SettingsPage()); break;
                case "activity": items.AddRange(ActivityPage()); break;
                case "about": items.AddRange(AboutPage()); break;
                default: items.AddRange(OverviewPage()); break;
            }
            UI.Stack(body, items.ToArray());
            body.ResumeLayout(true);
            if (scroll > 0) { try { body.AutoScrollPosition = new Point(0, scroll); } catch { } }
        }

        private Card ViewOnlyBanner()
        {
            var c = new Card { Fill = Theme.WarningBg, Stroke = Color.Transparent, Height = Theme.S(58), Padding = Theme.Pad(16, 10, 12, 10) };
            var b = new KButton("Unlock", BtnKind.Secondary, Theme.GLock) { Dock = DockStyle.Right };
            b.Click += (s, e) => Unlock();
            var t = new Label { Dock = DockStyle.Fill, TextAlign = ContentAlignment.MiddleLeft, ForeColor = Theme.Warning, BackColor = Color.Transparent,
                Text = "Viewing only. Changes need administrator rights - click Unlock." };
            c.Controls.Add(t); c.Controls.Add(b);
            return c;
        }

        private KButton ReportButton()
        {
            var b = new KButton(reporting ? "Reporting…" : "Report now", BtnKind.Primary, Theme.GSync) { Enabled = !reporting };
            b.Click += (s, e) => ReportNow();
            return b;
        }

        private void ReportNow()
        {
            if (!PipeClient.Send("reload", 3000))
            {
                MessageBox.Show(this, "The background service is not running. Start it in Settings, or run Repair from About.",
                    AppInfo.Name, MessageBoxButtons.OK, MessageBoxIcon.Warning);
                return;
            }
            reporting = true; reportStarted = DateTime.Now;
            Navigate(page, true);
        }

        // ================================================================ OVERVIEW
        private string OverviewSub()
        {
            if (status == null) return "No report yet.";
            var s = "Last report " + StatusStore.Ago(status.LastCycle);
            if (svcState == "Running") s += "  ·  next " + StatusStore.In(status.NextCycle);
            return s;
        }

        private IEnumerable<Control> OverviewPage()
        {
            SetHeader("Overview", OverviewSub(), ReportButton());

            // --- hero: overall na estado
            string overall = status?.Overall ?? "none";
            string kind, glyph, title, desc;
            if (svcState != "Running")
            {
                kind = "bad"; glyph = Theme.GStop; title = svcState == "Not installed" ? "Not installed" : "The service is stopped";
                desc = svcState == "Not installed" ? "Run the setup to install Koppel PC Monitor." : "This PC is not reporting. Start the service in Settings.";
            }
            else if (reporting) { kind = "info"; glyph = Theme.GSync; title = "Reporting…"; desc = "Sending this PC's details to the servers."; }
            else switch (overall)
            {
                case "ok": kind = "ok"; glyph = Theme.GCheck; title = "Reporting normally"; desc = "Every server that is turned on received the latest report."; break;
                case "partial": kind = "warn"; glyph = Theme.GWarning; title = "Some servers need attention"; desc = "At least one server is not receiving reports. See the list below."; break;
                case "waiting": kind = "warn"; glyph = Theme.GHistory; title = "Waiting for a server"; desc = "No server accepted a report yet. Add a token or wait for PC Inventory to be available."; break;
                case "idle": kind = "neutral"; glyph = Theme.GInfo; title = "No server is turned on"; desc = "Turn on a server in Servers & tokens."; break;
                case "none": kind = "info"; glyph = Theme.GHistory; title = "Starting"; desc = "The first report is sent about 20 seconds after the service starts."; break;
                default: kind = "bad"; glyph = Theme.GError; title = "Not reporting"; desc = "No server accepted the report. Check the tokens in Servers & tokens."; break;
            }
            var hero = new Card { Height = Theme.S(112), Padding = Theme.Pad(22, 20, 22, 20) };
            var icon = new HeroIcon(64) { Dock = DockStyle.Left };
            icon.Set(glyph, kind);
            var htext = new Panel { Dock = DockStyle.Fill, BackColor = Color.Transparent, Padding = Theme.Pad(18, 6, 0, 0) };
            UI.Stack(htext, UI.Text(title, Theme.H1, Theme.Text, 34), UI.Text(desc, Theme.Body, Theme.Muted, 24));
            var svc = new Pill("Service: " + svcState, svcState == "Running" ? "ok" : "bad") { Anchor = AnchorStyles.Top | AnchorStyles.Right };
            var svcWrap = new Panel { Dock = DockStyle.Right, Width = svc.Width + 4, BackColor = Color.Transparent };
            svc.Location = new Point(4, Theme.S(4)); svcWrap.Controls.Add(svc);
            hero.Controls.Add(htext); hero.Controls.Add(svcWrap); hero.Controls.Add(icon);
            if (reporting) { var bar = new KProgress { Dock = DockStyle.Bottom, Height = Theme.S(6), Marquee = true }; hero.Controls.Add(bar); }
            yield return hero;
            yield return UI.Gap(22);

            // --- mga server
            yield return SectionTitle("Servers", admin ? "Manage" : null, () => Navigate("servers"));
            var servers = status?.Servers ?? new List<ServerStatus>();
            if (servers.Count == 0 && cfg != null)
                servers = cfg.Servers.Select(s => new ServerStatus { Id = s.Id, Name = s.Name, Url = s.Url, Enabled = s.Enabled, State = s.Enabled ? "pending" : "disabled", TokenHint = ConfigStore.Hint(s.Token) }).ToList();
            foreach (var s in servers)
            {
                var sub = s.State == "ok" ? $"Last report {StatusStore.Ago(s.LastOk)}  ·  token {s.TokenHint}"
                        : s.State == "unavailable" ? "PC Inventory is not on this server yet - it connects by itself once it is."
                        : s.Message + (string.IsNullOrEmpty(s.LastOk) ? "" : $"  ·  last OK {StatusStore.Ago(s.LastOk)}");
                yield return new ResultRow(s.Name + "   " + AppInfo.WebUrl(s.Url), sub, Reporter.Label(s.State), Theme.KindOf(s.State)) { Height = Theme.S(60) };
            }
            if (servers.Count == 0) yield return UI.Text("No server yet.", Theme.Body, Theme.Muted, 30);
            yield return UI.Gap(18);

            // --- PC na ito
            yield return SectionTitle("This PC", "Copy details", CopyDetails);
            var kv = new KeyValueGrid();
            if (status != null)
                kv.Set(new[]
                {
                    ("Computer name", status.Hostname), ("Signed-in user", status.User),
                    ("Domain", status.Domain), ("Type", Cap(status.DType)),
                    ("IP address", status.Ip), ("MAC address", status.Mac),
                    ("Operating system", status.Os), ("Model", (status.Manufacturer + " " + status.Model).Trim()),
                    ("Serial number", status.Serial), ("Processor", status.Cpu),
                    ("Memory", status.Ram), ("Storage", status.Disk),
                });
            else kv.Set(new[] { ("Details", "Shown after the first report.") });
            var pc = new AutoCard { Padding = Theme.Pad(20, 14, 20, 14) };
            kv.Dock = DockStyle.Top;
            pc.Controls.Add(kv);
            yield return pc;
        }

        private static string Cap(string s) => string.IsNullOrEmpty(s) ? s : char.ToUpper(s[0]) + s.Substring(1);

        private void CopyDetails()
        {
            if (status == null) return;
            var lines = new[]
            {
                "Computer name: " + status.Hostname, "User: " + status.User, "Domain: " + status.Domain, "IP: " + status.Ip,
                "MAC: " + status.Mac, "OS: " + status.Os, "Model: " + status.Manufacturer + " " + status.Model, "Serial: " + status.Serial,
                "CPU: " + status.Cpu, "RAM: " + status.Ram, "Disk: " + status.Disk, $"{AppInfo.Name}: {AppInfo.VersionText}",
            };
            try { Clipboard.SetText(string.Join(Environment.NewLine, lines)); Toast("Copied"); } catch { }
        }

        private Control SectionTitle(string text, string action = null, Action onAction = null)
        {
            var p = new Panel { Height = Theme.S(38), BackColor = Color.Transparent };
            var l = new Label { Text = text, Font = Theme.H2, ForeColor = Theme.Text, Dock = DockStyle.Fill, TextAlign = ContentAlignment.MiddleLeft, BackColor = Color.Transparent };
            p.Controls.Add(l);
            if (action != null)
            {
                var b = new KButton(action, BtnKind.Ghost) { Dock = DockStyle.Right, Height = Theme.S(32) };
                b.Click += (s, e) => onAction?.Invoke();
                p.Controls.Add(b);
            }
            return p;
        }

        // ================================================================ SERVERS
        private IEnumerable<Control> ServersPage()
        {
            var add = new KButton("Add server", BtnKind.Secondary, Theme.GAdd) { Enabled = cfg != null };
            add.Click += (s, e) => EditServer(null);
            var addTok = new KButton("Add tokens", BtnKind.Primary, Theme.GKey) { Enabled = cfg != null };
            addTok.Click += (s, e) => AddTokens();
            SetHeader("Servers & tokens", "Each server uses the token it recognizes from the saved tokens.", addTok, add, ReportButton());

            var list = new List<Control>();
            if (cfg != null)
            {
                foreach (var s in cfg.Servers) list.Add(ServerCard(s, status?.Servers?.FirstOrDefault(x => x.Id == s.Id)));
            }
            else
            {
                foreach (var s in status?.Servers ?? new List<ServerStatus>())
                    list.Add(ServerCard(new ServerEntry { Id = s.Id, Name = s.Name, Url = s.Url, Enabled = s.Enabled }, s, s.TokenHint));
            }
            if (list.Count == 0) list.Add(UI.Text("No server yet.", Theme.Body, Theme.Muted, 30));
            list.Add(UI.Gap(14));

            // --- naka-save na mga token
            list.Add(SectionTitle("Saved tokens"));
            var tc = new AutoCard { Padding = Theme.Pad(20, 12, 16, 12) };
            var rows = new List<Control>();
            if (cfg == null) rows.Add(UI.Text("Unlock to see the saved tokens.", Theme.Body, Theme.Muted, 30));
            else if (cfg.Tokens.Count == 0) rows.Add(UI.Text("No token saved - not needed: this PC connects by itself with its own key.", Theme.Body, Theme.Muted, 30));
            else foreach (var t in cfg.Tokens.ToList()) rows.Add(TokenRow(t));
            rows.Add(UI.Para("Tokens are encrypted on this PC and are never shown in full. Prod 1 and Prod 2 share one token.", Theme.Soft, Theme.Small));
            UI.Stack(tc, rows.ToArray());
            list.Add(tc);
            return list;
        }

        private Control TokenRow(string t)
        {
            var row = new Panel { Height = Theme.S(42), BackColor = Color.White };
            var used = cfg.Servers.Where(s => s.Token == t).Select(s => s.Name).ToList();
            var l = new Label
            {
                Dock = DockStyle.Fill, TextAlign = ContentAlignment.MiddleLeft, BackColor = Color.White, UseMnemonic = false,
                Text = ConfigStore.Hint(t) + "     " + (used.Count > 0 ? "Used by " + string.Join(", ", used) : "Not used yet"),
                Font = Theme.Body, ForeColor = used.Count > 0 ? Theme.Text : Theme.Muted,
            };
            var del = new KButton("Remove", BtnKind.GhostDanger, Theme.GDelete) { Dock = DockStyle.Right, Height = Theme.S(34) };
            del.Click += (s, e) =>
            {
                var msg = used.Count > 0
                    ? $"Remove this token? {string.Join(", ", used)} will stop reporting unless another saved token works there."
                    : "Remove this token?";
                if (MessageBox.Show(this, msg, AppInfo.Name, MessageBoxButtons.YesNo, MessageBoxIcon.Question) != DialogResult.Yes) return;
                cfg.Tokens.Remove(t);
                foreach (var sv in cfg.Servers.Where(x => x.Token == t)) sv.Token = "";
                SaveConfig("token removed");
                Navigate("servers", true);
            };
            row.Controls.Add(l); row.Controls.Add(del);
            return row;
        }

        private Control ServerCard(ServerEntry s, ServerStatus st, string hint = null)
        {
            var card = new Card { Height = Theme.S(132), Padding = Theme.Pad(20, 14, 16, 12) };
            string state = !s.Enabled ? "disabled" : st?.State ?? (Reporter.HasAuth(s) ? "pending" : "notoken");

            // itaas: pangalan + pill
            var top = new Panel { Dock = DockStyle.Top, Height = Theme.S(28), BackColor = Color.Transparent };
            var name = new Label { Text = s.Name + (s.BuiltIn ? "" : "   (custom)"), Font = Theme.H2, ForeColor = Theme.Text, Dock = DockStyle.Fill, TextAlign = ContentAlignment.MiddleLeft, BackColor = Color.Transparent, UseMnemonic = false };
            var pill = new Pill(Reporter.Label(state), Theme.KindOf(state));
            var pillWrap = new Panel { Dock = DockStyle.Right, Width = pill.Width + 2, BackColor = Color.Transparent };
            pill.Location = new Point(0, (top.Height - pill.Height) / 2); pillWrap.Controls.Add(pill);
            top.Controls.Add(name); top.Controls.Add(pillWrap);

            var url = UI.Text(AppInfo.Endpoint(s.Url), Theme.Small, Theme.Muted, 20);
            url.Dock = DockStyle.Top;
            string tok = cfg != null ? (string.IsNullOrEmpty(s.Token) ? "no token yet" : "token " + ConfigStore.Hint(s.Token)) : (string.IsNullOrEmpty(hint) ? "no token yet" : "token " + hint);
            string extra = state == "ok" ? "last report " + StatusStore.Ago(st?.LastOk)
                         : state == "unavailable" ? "PC Inventory is not on this server yet"
                         : st?.Message ?? "";
            var meta = UI.Text(tok + (extra != "" ? "  ·  " + extra : ""), Theme.Small, state == "ok" || state == "disabled" ? Theme.Muted : Theme.KindColor(state), 20);
            meta.Dock = DockStyle.Top;

            // ibaba: mga button
            var bottom = new FlowLayoutPanel { Dock = DockStyle.Bottom, Height = Theme.S(38), FlowDirection = FlowDirection.LeftToRight, WrapContents = false, BackColor = Color.Transparent, Padding = Theme.Pad(0) };
            var toggle = new KToggle(s.Enabled ? "On" : "Off", null, s.Enabled) { Width = Theme.S(90), Height = Theme.S(34), Enabled = cfg != null, Margin = Theme.Pad(0, 2, 8, 0) };
            toggle.CheckedChanged += (o, e) =>
            {
                if (cfg == null) return;
                s.Enabled = toggle.Checked;
                SaveConfig($"{s.Name} turned {(s.Enabled ? "on" : "off")}");
                BeginInvoke(new Action(() => Navigate("servers", true)));
            };
            bottom.Controls.Add(toggle);
            if (cfg != null)
            {
                var edit = new KButton("Edit", BtnKind.Ghost, Theme.GEdit) { Height = Theme.S(34) };
                edit.Click += (o, e) => EditServer(s);
                bottom.Controls.Add(edit);
                if (!s.BuiltIn)
                {
                    var del = new KButton("Remove", BtnKind.GhostDanger, Theme.GDelete) { Height = Theme.S(34) };
                    del.Click += (o, e) =>
                    {
                        if (MessageBox.Show(this, $"Remove the server \"{s.Name}\"?", AppInfo.Name, MessageBoxButtons.YesNo, MessageBoxIcon.Question) != DialogResult.Yes) return;
                        cfg.Servers.Remove(s); SaveConfig("server removed: " + s.Name); Navigate("servers", true);
                    };
                    bottom.Controls.Add(del);
                }
            }
            var open = new KButton("Open ITSM", BtnKind.Ghost, Theme.GGlobe) { Height = Theme.S(34) };
            open.Click += (o, e) => Shell.Open(AppInfo.WebUrl(s.Url));
            bottom.Controls.Add(open);
            foreach (Control c in bottom.Controls) if (c is KButton kb) kb.Margin = Theme.Pad(0, 2, 4, 0);

            card.Controls.Add(bottom);
            UI.Stack(card, top, UI.Gap(2), url, meta);
            var wrap = new Panel { Height = card.Height + Theme.S(12), BackColor = Color.Transparent };
            card.Dock = DockStyle.Top; wrap.Controls.Add(card);
            return wrap;
        }

        private void EditServer(ServerEntry s)
        {
            if (cfg == null) return;
            using (var d = new ServerEditDialog(s, cfg))
            {
                if (d.ShowDialog(this) != DialogResult.OK) return;
                if (s == null) cfg.Servers.Add(d.Result);
                if (!string.IsNullOrEmpty(d.Result.Token) && !cfg.Tokens.Contains(d.Result.Token)) cfg.Tokens.Add(d.Result.Token);
                SaveConfig((s == null ? "server added: " : "server changed: ") + d.Result.Name);
                Navigate("servers", true);
            }
        }

        private void AddTokens()
        {
            if (cfg == null) return;
            using (var d = new AddTokensDialog(cfg))
            {
                if (d.ShowDialog(this) != DialogResult.OK) return;
                foreach (var t in d.Tokens) if (!cfg.Tokens.Contains(t)) cfg.Tokens.Add(t);
                foreach (var kv in d.Matched) { var s = cfg.Servers.FirstOrDefault(x => x.Id == kv.Key); if (s != null) s.Token = kv.Value; }
                SaveConfig($"{d.Tokens.Count} token(s) added");
                reporting = true; reportStarted = DateTime.Now;
                Navigate("servers", true);
            }
        }

        // ================================================================ SETTINGS
        private IEnumerable<Control> SettingsPage()
        {
            SetHeader("Settings", "How often this PC reports and how the app behaves.");
            bool can = cfg != null;

            // --- pag-uulat
            yield return SectionTitle("Reporting");
            var rc = new AutoCard { Padding = Theme.Pad(20, 14, 20, 14) };
            var irow = new Panel { Height = Theme.S(44), BackColor = Color.White };
            var ilabel = new Label { Text = "Report every", Dock = DockStyle.Left, Width = Theme.S(150), TextAlign = ContentAlignment.MiddleLeft, Font = Theme.BodyBold, BackColor = Color.White };
            var combo = new ComboBox { DropDownStyle = ComboBoxStyle.DropDownList, Width = Theme.S(150), Font = Theme.Body, Enabled = can, FlatStyle = FlatStyle.System };
            var choices = new[] { 1, 2, 3, 5, 8 };
            foreach (var c in choices) combo.Items.Add(c == 1 ? "1 minute" : c + " minutes");
            int cur = cfg?.IntervalMinutes ?? status?.IntervalMinutes ?? 5;
            combo.SelectedIndex = Math.Max(0, Array.IndexOf(choices, choices.OrderBy(c => Math.Abs(c - cur)).First()));
            combo.SelectedIndexChanged += (s, e) => { if (cfg == null) return; cfg.IntervalMinutes = choices[combo.SelectedIndex]; SaveConfig("interval " + cfg.IntervalMinutes + " min"); Toast("Saved"); };
            var cwrap = new Panel { Dock = DockStyle.Left, Width = Theme.S(160), Padding = Theme.Pad(0, 9, 0, 0), BackColor = Color.White };
            combo.Dock = DockStyle.Top; cwrap.Controls.Add(combo);
            irow.Controls.Add(new Label { Text = "ITSM shows a PC as offline after 10 minutes without a report.", Dock = DockStyle.Fill, TextAlign = ContentAlignment.MiddleLeft, ForeColor = Theme.Muted, Font = Theme.Small, BackColor = Color.White });
            irow.Controls.Add(cwrap); irow.Controls.Add(ilabel);

            var tNotify = new KToggle("Notifications", "Show a message near the clock when reporting stops working.", cfg?.Notify ?? status?.Notify ?? true) { Enabled = can };
            tNotify.CheckedChanged += (s, e) => { if (cfg == null) return; cfg.Notify = tNotify.Checked; SaveConfig("notifications " + (cfg.Notify ? "on" : "off")); Toast("Saved"); };
            var tTray = new KToggle("Show the tray icon when someone signs in", "Applies to every user of this PC.", Shell.TrayAutostart) { Enabled = can };
            tTray.CheckedChanged += (s, e) =>
            {
                try
                {
                    var i = Installer.Detect();
                    Shell.SetTrayAutostart(tTray.Checked, i.Installed ? i.Exe : AppInfo.ExePath);
                    Log.Write("Control Panel: tray at sign-in " + (tTray.Checked ? "on" : "off"));
                    Toast("Saved");
                }
                catch (Exception ex) { MessageBox.Show(this, ex.Message, AppInfo.Name); }
            };
            var tInsecure = new KToggle("Allow the Koppel server's own HTTPS certificate", "Needed for https://115.88.1.63 (self-signed). Used by new servers.", cfg?.InsecureDefault ?? true) { Enabled = can };
            tInsecure.CheckedChanged += (s, e) => { if (cfg == null) return; cfg.InsecureDefault = tInsecure.Checked; SaveConfig("insecure default " + tInsecure.Checked); Toast("Saved"); };
            var urow = new Panel { Height = Theme.S(44), BackColor = Color.White };
            var ulabel = new Label { Text = "Updates from", Dock = DockStyle.Left, Width = Theme.S(150), TextAlign = ContentAlignment.MiddleLeft, Font = Theme.BodyBold, BackColor = Color.White };
            var uch = new ComboBox { DropDownStyle = ComboBoxStyle.DropDownList, Font = Theme.Body, Enabled = can, FlatStyle = FlatStyle.System, Dock = DockStyle.Top };
            uch.Items.Add("Production (recommended)"); uch.Items.Add("Staging (test builds)");
            uch.SelectedIndex = cfg?.UpdateChannel == "staging" ? 1 : 0;
            uch.SelectedIndexChanged += (s, e) => { if (cfg == null) return; cfg.UpdateChannel = uch.SelectedIndex == 1 ? "staging" : "production"; SaveConfig("update channel " + cfg.UpdateChannel); PipeClient.Send("check", 2000); Toast("Saved"); };
            var uwrap = new Panel { Dock = DockStyle.Left, Width = Theme.S(220), Padding = Theme.Pad(0, 9, 0, 0), BackColor = Color.White };
            uwrap.Controls.Add(uch);
            urow.Controls.Add(new Label { Text = "If Production has no update yet, Staging is used.", Dock = DockStyle.Fill, TextAlign = ContentAlignment.MiddleLeft, ForeColor = Theme.Muted, Font = Theme.Small, BackColor = Color.White, Padding = Theme.Pad(12, 0, 0, 0) });
            urow.Controls.Add(uwrap); urow.Controls.Add(ulabel);
            UI.Stack(rc, irow, urow, new Line(), UI.Gap(10), tNotify, UI.Gap(6), tTray, UI.Gap(6), tInsecure);
            yield return rc;
            yield return UI.Gap(18);

            // --- service
            yield return SectionTitle("Background service");
            var sc = new Card { Height = Theme.S(84), Padding = Theme.Pad(20, 14, 16, 14) };
            var pill = new Pill(svcState, svcState == "Running" ? "ok" : "bad");
            var stext = new Panel { Dock = DockStyle.Fill, BackColor = Color.Transparent };
            var sname = UI.Text(AppInfo.ServiceName + "  (runs as SYSTEM, starts with Windows)", Theme.BodyBold, Theme.Text, 24);
            var since = UI.Text(status != null && !string.IsNullOrEmpty(status.ServiceStarted) ? "Started " + StatusStore.Ago(status.ServiceStarted) : "", Theme.Small, Theme.Muted, 22);
            var pwrap = new Panel { Height = Theme.S(26), BackColor = Color.Transparent };
            pwrap.Controls.Add(pill); pill.Location = new Point(0, 0);
            UI.Stack(stext, sname, since);
            var btns = new FlowLayoutPanel { Dock = DockStyle.Right, Width = Theme.S(330), FlowDirection = FlowDirection.RightToLeft, WrapContents = false, BackColor = Color.Transparent, Padding = Theme.Pad(0, 6, 0, 0) };
            var restart = new KButton("Restart", BtnKind.Secondary, Theme.GRefresh) { Enabled = can && svcState == "Running" };
            var stop = new KButton("Stop", BtnKind.Secondary, Theme.GStop) { Enabled = can && svcState == "Running" };
            var start = new KButton("Start", BtnKind.Primary, Theme.GPlay) { Enabled = can && svcState != "Running" && svcState != "Not installed" };
            restart.Click += async (s, e) => await ServiceAction("restart");
            stop.Click += async (s, e) => await ServiceAction("stop");
            start.Click += async (s, e) => await ServiceAction("start");
            btns.Controls.Add(restart); btns.Controls.Add(stop); btns.Controls.Add(start);
            var pillCol = new Panel { Dock = DockStyle.Left, Width = pill.Width + Theme.S(14), BackColor = Color.Transparent, Padding = Theme.Pad(0, 14, 0, 0) };
            pillCol.Controls.Add(pill); pill.Location = new Point(0, Theme.S(14));
            sc.Controls.Add(stext); sc.Controls.Add(btns); sc.Controls.Add(pillCol);
            yield return sc;
        }

        private async Task ServiceAction(string what)
        {
            if (what == "stop" && MessageBox.Show(this, "Stop the service? This PC stops reporting until it is started again or the PC restarts.",
                    AppInfo.Name, MessageBoxButtons.YesNo, MessageBoxIcon.Warning) != DialogResult.Yes) return;
            UseWaitCursor = true;
            busyBar.Visible = true; busyBar.Marquee = true;
            try
            {
                await Task.Run(() =>
                {
                    if (what != "start") Shell.StopService();
                    if (what != "stop") Shell.StartService();
                });
                Log.Write("Control Panel: service " + what);
            }
            catch (Exception ex) { MessageBox.Show(this, ex.Message, AppInfo.Name, MessageBoxButtons.OK, MessageBoxIcon.Error); }
            finally { UseWaitCursor = false; busyBar.Marquee = false; busyBar.Visible = false; }
            svcState = Shell.ServiceState();
            Navigate("settings", true);
        }

        // ================================================================ ACTIVITY
        private IEnumerable<Control> ActivityPage()
        {
            var box = new TextBox
            {
                Multiline = true, ReadOnly = true, ScrollBars = ScrollBars.Both, WordWrap = false, Font = Theme.Mono,
                BackColor = Color.White, ForeColor = Theme.Text, BorderStyle = BorderStyle.None, Dock = DockStyle.Fill,
            };
            void Load()
            {
                var text = Log.Tail(500);
                var lines = text.Replace("\r\n", "\n").Split('\n').Where(l => l.Length > 0).Reverse();     // pinakabago sa itaas
                box.Text = string.Join(Environment.NewLine, lines);
                box.SelectionStart = 0; box.SelectionLength = 0;
            }
            var refresh = new KButton("Refresh", BtnKind.Secondary, Theme.GRefresh);
            refresh.Click += (s, e) => Load();
            var folder = new KButton("Open folder", BtnKind.Secondary, Theme.GFolder);
            folder.Click += (s, e) => Shell.Open(AppInfo.DataDir);
            var copy = new KButton("Copy", BtnKind.Ghost, Theme.GCopy);
            copy.Click += (s, e) => { try { Clipboard.SetText(box.Text.Length > 0 ? box.Text : " "); Toast("Copied"); } catch { } };
            SetHeader("Activity", "Newest first. Tokens are never written to the log.", refresh, folder, copy);
            Load();
            var card = new Card { Padding = Theme.Pad(16, 12, 6, 12) };
            card.Controls.Add(box);
            // punuin ang natitirang taas ng body
            var holder = new Panel { BackColor = Color.Transparent };
            void Size() { holder.Height = Math.Max(Theme.S(300), body.ClientSize.Height - body.Padding.Vertical - Theme.S(4)); }
            Size();
            body.Resize += (s, e) => { if (page == "activity") Size(); };
            card.Dock = DockStyle.Fill;
            holder.Controls.Add(card);
            yield return holder;
        }

        // ================================================================ ABOUT
        private IEnumerable<Control> AboutPage()
        {
            SetHeader("About", "Official PC monitoring app of " + AppInfo.Publisher + ".");
            var info = Installer.Detect();

            var top = new Card { Height = Theme.S(140), Padding = Theme.Pad(24, 20, 24, 20) };
            var logo = new PictureBox { Image = Assets.Logo, SizeMode = PictureBoxSizeMode.Zoom, Dock = DockStyle.Left, Width = Theme.S(220), BackColor = Color.White };
            var t = new Panel { Dock = DockStyle.Fill, BackColor = Color.Transparent, Padding = Theme.Pad(28, 4, 0, 0) };
            UI.Stack(t,
                UI.Text(AppInfo.Name, Theme.Title, Theme.Text, 38),
                UI.Text("Version " + AppInfo.VersionText, Theme.Body, Theme.Muted, 22),
                UI.Text("Publisher: " + AppInfo.Publisher, Theme.Body, Theme.Text, 22),
                UI.Text("Developer: " + AppInfo.Developer, Theme.Body, Theme.Text, 22));
            top.Controls.Add(t); top.Controls.Add(logo);
            yield return top;
            yield return UI.Gap(16);

            var exe = info.Installed ? info.Exe : AppInfo.ExePath;
            string signer = Shell.SignedBy(exe);
            var kv = new KeyValueGrid { Columns = 1 };
            kv.Set(new[]
            {
                ("Digital signature", string.IsNullOrEmpty(signer) ? "Not signed" : signer),
                ("Installed in", info.Installed ? info.Dir : "Not installed"),
                ("Settings and log", AppInfo.DataDir),
                ("Service", AppInfo.ServiceName + " - " + svcState),
                ("Copyright", "© 2026 " + AppInfo.Publisher + ". All rights reserved."),
            });
            kv.Dock = DockStyle.Top;
            var dc = new AutoCard { Padding = Theme.Pad(20, 14, 20, 14) };
            dc.Controls.Add(kv);
            yield return dc;
            yield return UI.Gap(18);

            // --- updates (galing sa server)
            yield return SectionTitle("Updates");
            var uc = new Card { Height = Theme.S(78), Padding = Theme.Pad(20, 12, 16, 12) };
            string ust;
            string ukind = "ok";
            if (status != null && !string.IsNullOrEmpty(status.UpdateVersion)) { ust = $"Version {status.UpdateVersion} is available" + (status.UpdateState == "failed" ? " - last try failed: " + status.UpdateMessage : status.UpdateState != "" ? " - " + status.UpdateMessage : ""); ukind = status.UpdateState == "failed" ? "bad" : "info"; }
            else if (status != null && !string.IsNullOrEmpty(status.UpdateChecked)) ust = "Up to date  ·  checked " + StatusStore.Ago(status.UpdateChecked);
            else { ust = "Not checked yet"; ukind = "neutral"; }
            var utext = new Panel { Dock = DockStyle.Fill, BackColor = Color.Transparent };
            UI.Stack(utext, UI.Text(ust, Theme.BodyBold, Theme.KindColor(ukind == "info" ? "unavailable" : ukind == "bad" ? "error" : "ok"), 24),
                UI.Text("Updates download from your Koppel ITSM server, signed by " + AppInfo.Publisher + ".", Theme.Small, Theme.Muted, 20));
            var ubtns = new FlowLayoutPanel { Dock = DockStyle.Right, Width = Theme.S(300), FlowDirection = FlowDirection.RightToLeft, WrapContents = false, BackColor = Color.Transparent, Padding = Theme.Pad(0, 6, 0, 0) };
            bool hasUpd = status != null && !string.IsNullOrEmpty(status.UpdateVersion);
            var upNow = new KButton("Update now", BtnKind.Primary, Theme.GSync) { Visible = hasUpd && status.UpdateState != "downloading" && status.UpdateState != "installing" };
            upNow.Click += (s, e) => { if (PipeClient.Send("update", 3000)) { busyBar.Visible = true; busyBar.Marquee = true; Toast("Updating…"); } else MessageBox.Show(this, "The background service is not running.", AppInfo.Name); };
            var chk = new KButton("Check now", BtnKind.Secondary, Theme.GRefresh);
            chk.Click += (s, e) => { if (PipeClient.Send("check", 3000)) { Toast("Checking…"); busyBar.Visible = true; busyBar.Marquee = true; } };
            ubtns.Controls.Add(upNow); ubtns.Controls.Add(chk);
            uc.Controls.Add(utext); uc.Controls.Add(ubtns);
            yield return uc;
            yield return UI.Gap(18);

            yield return SectionTitle("Maintenance");
            var row = new FlowLayoutPanel { Height = Theme.S(44), FlowDirection = FlowDirection.LeftToRight, WrapContents = false, BackColor = Color.Transparent };
            var repair = new KButton("Repair or change", BtnKind.Secondary, Theme.GRepair) { Margin = Theme.Pad(0, 0, 8, 0), Enabled = info.Installed };
            repair.Click += (s, e) => RunSelf("--setup");
            var uninstall = new KButton("Uninstall", BtnKind.GhostDanger, Theme.GDelete) { Margin = Theme.Pad(0, 0, 8, 0), Enabled = info.Installed };
            uninstall.Click += (s, e) => RunSelf("--uninstall");
            var web = new KButton("Open Koppel ITSM", BtnKind.Ghost, Theme.GGlobe) { Margin = Theme.Pad(0, 0, 8, 0) };
            web.Click += (s, e) => Shell.Open(AppInfo.WebUrl((cfg?.Servers ?? new List<ServerEntry>()).FirstOrDefault(x => x.Enabled && !string.IsNullOrEmpty(x.Token))?.Url ?? AppInfo.Catalog[0].Url));
            row.Controls.Add(repair); row.Controls.Add(uninstall); row.Controls.Add(web);
            yield return row;
        }

        private void RunSelf(string args)
        {
            var info = Installer.Detect();
            var exe = info.Installed ? info.Exe : AppInfo.ExePath;
            try { Process.Start(new ProcessStartInfo(exe, args) { UseShellExecute = true }); }
            catch (Exception ex) { Log.Write("Control Panel: " + ex.Message); }
        }

        // ================================================================ TOAST
        private Label toast;
        private System.Windows.Forms.Timer toastTimer;
        private void Toast(string text)
        {
            if (toast == null)
            {
                toast = new Label { AutoSize = false, TextAlign = ContentAlignment.MiddleCenter, BackColor = Theme.Text, ForeColor = Color.White, Font = Theme.BodyBold, Visible = false };
                Controls.Add(toast);
                toastTimer = new System.Windows.Forms.Timer { Interval = 1600 };
                toastTimer.Tick += (s, e) => { toast.Visible = false; toastTimer.Stop(); };
            }
            toast.Text = Theme.GCheck.Length > 0 ? "✓  " + text : text;
            toast.Size = new Size(TextRenderer.MeasureText(toast.Text, toast.Font).Width + Theme.S(40), Theme.S(36));
            toast.Location = new Point(sidebar.Width + (ClientSize.Width - sidebar.Width - toast.Width) / 2, ClientSize.Height - toast.Height - Theme.S(24));
            toast.Visible = true; toast.BringToFront();
            toastTimer.Stop(); toastTimer.Start();
        }
    }

    // ======================================================================= helpers
    internal sealed class BufferedPanel : Panel
    {
        public BufferedPanel() { DoubleBuffered = true; SetStyle(ControlStyles.OptimizedDoubleBuffer | ControlStyles.AllPaintingInWmPaint, true); }
    }

    /// <summary>Mga pares ng label at value na naka-ayos sa 2 (o 1) column.</summary>
    internal sealed class KeyValueGrid : Control
    {
        private (string k, string v)[] items = new (string, string)[0];
        public int Columns = 2;

        public KeyValueGrid()
        {
            SetStyle(ControlStyles.UserPaint | ControlStyles.AllPaintingInWmPaint | ControlStyles.OptimizedDoubleBuffer | ControlStyles.ResizeRedraw, true);
        }

        public void Set((string, string)[] kv) { items = kv; Relayout(); Invalidate(); }
        private int RowH => Theme.S(Columns == 1 ? 34 : 50);
        private void Relayout() { int rows = (items.Length + Columns - 1) / Columns; Height = rows * RowH; }
        protected override void OnResize(EventArgs e) { base.OnResize(e); Relayout(); }

        protected override void OnPaint(PaintEventArgs e)
        {
            var g = e.Graphics;
            g.Clear(Theme.BackOf(Parent));
            int colW = Width / Columns;
            var tf = TextFormatFlags.NoPrefix | TextFormatFlags.EndEllipsis | TextFormatFlags.SingleLine;
            for (int i = 0; i < items.Length; i++)
            {
                int c = i % Columns, r = i / Columns;
                int x = c * colW, y = r * RowH;
                var (k, v) = items[i];
                if (string.IsNullOrEmpty(v)) v = "—";
                if (Columns == 1)
                {
                    TextRenderer.DrawText(g, k, Theme.Body, new Rectangle(x, y, Theme.S(170), RowH), Theme.Muted, tf | TextFormatFlags.VerticalCenter);
                    TextRenderer.DrawText(g, v, Theme.Body, new Rectangle(x + Theme.S(170), y, Width - Theme.S(170), RowH), Theme.Text, tf | TextFormatFlags.VerticalCenter);
                }
                else
                {
                    TextRenderer.DrawText(g, k, Theme.Small, new Rectangle(x, y + Theme.S(4), colW - Theme.S(16), Theme.S(18)), Theme.Muted, tf);
                    TextRenderer.DrawText(g, v, Theme.BodyBold, new Rectangle(x, y + Theme.S(22), colW - Theme.S(16), Theme.S(22)), Theme.Text, tf);
                }
                if (r > 0)
                    using (var p = new Pen(Theme.Divider)) g.DrawLine(p, x, y, x + colW - Theme.S(16), y);
            }
        }
    }
}

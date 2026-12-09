// ============================================================================
//  TRAY APP
//  ANO ITO : Ang icon malapit sa orasan. Tumatakbo bilang ordinaryong user
//            pag-login (HKLM Run). Binabasa lang ang status file ng service.
//            Right-click: Open Control Panel, Report now, Open ITSM, Activity,
//            Settings, About, Hide tray icon.
//            Ang service ang nag-uulat - ang pagsara ng tray ay hindi
//            humihinto sa pag-uulat.
// ============================================================================
using System;
using System.Diagnostics;
using System.Drawing;
using System.Drawing.Drawing2D;
using System.Linq;
using System.Runtime.InteropServices;
using System.Threading;
using System.Windows.Forms;

namespace Koppel.PcMonitor
{
    internal sealed class TrayApp : ApplicationContext
    {
        /// <param name="restarted">Galing sa lumang tray / sa service pagkatapos ng update:
        /// hintayin munang magsara ang luma (hanggang 15 segundo).</param>
        public static int Run(bool restarted = false)
        {
            bool first;
            try { trayMutex = new Mutex(true, @"Local\KoppelPCMonitor.Tray", out first); }
            catch (UnauthorizedAccessException) { return 0; }
            if (!first && restarted)
            {
                try { first = trayMutex.WaitOne(15000); }
                catch (AbandonedMutexException) { first = true; }   // biglang nagsara ang luma - atin na
            }
            if (!first) { trayMutex.Dispose(); return 0; }
            Application.Run(new TrayApp());
            try { trayMutex?.ReleaseMutex(); trayMutex?.Dispose(); } catch { }
            return 0;
        }

        private static Mutex trayMutex;
        [DllImport("user32.dll")] private static extern bool DestroyIcon(IntPtr h);

        private readonly NotifyIcon icon = new NotifyIcon();
        private readonly ContextMenuStrip menu = new ContextMenuStrip();
        private readonly System.Windows.Forms.Timer timer = new System.Windows.Forms.Timer { Interval = 5000 };
        private readonly Bitmap baseIcon;
        private IntPtr lastHandle = IntPtr.Zero;
        private ToolStripLabel headerState, headerSub;
        private ToolStripMenuItem itsmMenu, updateItem;
        private ToolStripSeparator updateSep;
        private bool cancelledThisSession;
        private string renameShown = "";
        private UpdatePrompt prompt;
        private DateTime lastVersionCheck = DateTime.MinValue;
        private DateTime stamp = DateTime.MinValue;
        private string lastOverall = null, lastKind = null;
        private DateTime lastBalloon = DateTime.MinValue;

        private TrayApp()
        {
            baseIcon = Assets.IconBitmap(Theme.S(16));
            BuildMenu();
            icon.ContextMenuStrip = menu;
            icon.Text = AppInfo.Name;
            // Left-click = menu lang (walang UAC). Ang Control Panel ay nasa menu (admin).
            icon.MouseClick += (s, e) => { if (e.Button == MouseButtons.Left) ShowMenu(); };
            icon.BalloonTipClicked += (s, e) => ShowMenu();
            SetIcon("neutral");
            icon.Visible = true;
            timer.Tick += (s, e) => Refresh(false);
            timer.Start();
            Refresh(true);
        }

        // ================================================================ MENU
        private void ShowMenu()
        {
            try
            {
                typeof(NotifyIcon).GetMethod("ShowContextMenu", System.Reflection.BindingFlags.Instance | System.Reflection.BindingFlags.NonPublic)
                    ?.Invoke(icon, null);
            }
            catch { }
        }

        private void BuildMenu()
        {
            menu.Renderer = new MenuRenderer();
            menu.Font = Theme.Body;
            menu.ShowImageMargin = true;
            menu.Padding = new Padding(0, Theme.S(4), 0, Theme.S(4));

            var title = new ToolStripLabel(AppInfo.Name) { Font = Theme.H2, ForeColor = Theme.Text, Margin = Theme.Pad(4, 6, 12, 0), Image = new Bitmap(baseIcon) };
            headerState = new ToolStripLabel("Checking…") { Font = Theme.BodyBold, ForeColor = Theme.Muted, Margin = Theme.Pad(4, 2, 12, 0) };
            headerSub = new ToolStripLabel("") { Font = Theme.Small, ForeColor = Theme.Muted, Margin = Theme.Pad(4, 0, 12, 6) };

            itsmMenu = Item("Open Koppel ITSM", Theme.GGlobe, null);
            menu.Opening += (s, e) => { Refresh(true); FillItsm(); };

            updateItem = Bold(Item("Install update", Theme.GSync, () => ShowPrompt(true)));
            updateSep = new ToolStripSeparator();
            var cp = Bold(Item("Open Control Panel", Theme.GShield, () => Open(null)));
            cp.ShortcutKeyDisplayString = "Admin";
            cp.ToolTipText = "Needs the local administrator password";
            menu.Items.AddRange(new ToolStripItem[]
            {
                title, headerState, headerSub,
                new ToolStripSeparator(),
                updateItem, updateSep,
                cp,
                Item("Report now", Theme.GSync, ReportNow),
                itsmMenu,
                new ToolStripSeparator(),
                Item("Hide tray icon", Theme.GClose, Quit),
            });
            updateItem.Visible = updateSep.Visible = false;
        }


        private static ToolStripMenuItem Bold(ToolStripMenuItem i) { i.Font = Theme.BodyBold; return i; }

        private static ToolStripMenuItem Item(string text, string glyph, Action click)
        {
            var i = new ToolStripMenuItem(text) { Image = Theme.GlyphImage(glyph, Theme.Primary, Theme.S(16)), Padding = Theme.Pad(0, 4, 0, 4) };
            if (click != null) i.Click += (s, e) => click();
            return i;
        }

        private void FillItsm()
        {
            itsmMenu.DropDownItems.Clear();
            var st = StatusStore.Read();
            var servers = st?.Servers?.Where(s => s.Enabled).ToList();
            if (servers == null || servers.Count == 0)
                servers = AppInfo.ActiveCatalog.Select(d => new ServerStatus { Name = d.Name, Url = d.Url, State = "pending" }).ToList();
            foreach (var s in servers)
            {
                var url = AppInfo.WebUrl(s.Url);
                var kind = Theme.KindOf(s.State);
                var it = new ToolStripMenuItem(s.Name) { Image = Dot(Theme.Kind(kind).fg), ShortcutKeyDisplayString = Reporter.Label(s.State) };
                it.Click += (o, e) => Shell.Open(url);
                itsmMenu.DropDownItems.Add(it);
            }
            itsmMenu.DropDown.Renderer = menu.Renderer;
        }

        private static Bitmap Dot(Color c)
        {
            int n = Theme.S(16);
            var b = new Bitmap(n, n);
            using (var g = Graphics.FromImage(b))
            using (var br = new SolidBrush(c))
            {
                g.SmoothingMode = SmoothingMode.AntiAlias;
                int d = Theme.S(8);
                g.FillEllipse(br, (n - d) / 2f, (n - d) / 2f, d, d);
            }
            return b;
        }

        // ================================================================ STATE
        private void Refresh(bool force)
        {
            var w = StatusStore.LastWrite;
            var svc = Shell.ServiceState();
            if (!force && w == stamp && svc == "Running" && lastKind != null && lastKind != "bad-svc") { UpdateSub(); UpdateChecks(lastSt); return; }
            stamp = w;
            var st = StatusStore.Read();

            string kind, text, tipText;
            string overall = st?.Overall ?? "none";
            if (svc != "Running")
            {
                kind = "bad"; text = svc == "Not installed" ? "Not installed" : "Service stopped";
                tipText = "Not reporting - service " + svc.ToLower();
                overall = "stopped";
            }
            else switch (overall)
            {
                case "ok": kind = "ok"; text = "Reporting normally"; tipText = "Reporting normally"; break;
                case "partial": kind = "warn"; text = "Some servers need attention"; tipText = "Some servers need attention"; break;
                case "waiting": kind = "warn"; text = "Waiting for a server"; tipText = "Waiting for a server"; break;
                case "idle": kind = "neutral"; text = "No server turned on"; tipText = "No server turned on"; break;
                case "none": kind = "info"; text = "Starting…"; tipText = "Starting"; break;
                default: kind = "bad"; text = "Not reporting"; tipText = "Not reporting - check the tokens"; break;
            }

            // Lumang status = baka hindi tumatakbo nang maayos ang service
            var last = StatusStore.Parse(st?.LastCycle);
            if (svc == "Running" && last.HasValue && st != null && (DateTime.Now - last.Value).TotalMinutes > Math.Max(15, st.IntervalMinutes * 3))
            { kind = "warn"; text = "No report for a while"; tipText = "No report since " + StatusStore.Ago(st.LastCycle); overall = "stale"; }

            if (UpdateChecks(st)) return;

            headerState.Text = "●  " + text;
            headerState.ForeColor = Theme.Kind(kind).fg;
            UpdateSub(st);
            SetIcon(kind);
            var tt = AppInfo.Name + "\n" + tipText;
            icon.Text = tt.Length > 63 ? tt.Substring(0, 63) : tt;

            // Abiso kapag lumala ang estado (hindi sa unang pagbasa)
            bool notify = st?.Notify ?? true;
            if (notify && lastOverall != null && overall != lastOverall && (kind == "bad" || overall == "stale" || overall == "partial")
                && (DateTime.Now - lastBalloon).TotalMinutes > 10)
            {
                lastBalloon = DateTime.Now;
                icon.ShowBalloonTip(8000, AppInfo.Name, text + ". Click the Koppel icon for details.", kind == "bad" ? ToolTipIcon.Error : ToolTipIcon.Warning);
            }
            if (notify && lastOverall != null && lastOverall != "ok" && lastOverall != "none" && overall == "ok")
                icon.ShowBalloonTip(4000, AppInfo.Name, "Reporting normally again.", ToolTipIcon.Info);
            lastOverall = overall;
            lastKind = svc != "Running" ? "bad-svc" : kind;
        }

        // ================================================================ UPDATE / RENAME / RESTART
        /// <summary>true kung nagre-restart ang tray (huwag nang ituloy).</summary>
        private bool UpdateChecks(MonitorStatus st)
        {
            // 1) Na-install na ang bagong version sa ilalim natin -> buksan ang bago
            if ((DateTime.Now - lastVersionCheck).TotalSeconds >= 15)
            {
                lastVersionCheck = DateTime.Now;
                var i = Installer.Detect();
                // Ang exe lang sa disk ang batayan (iwas restart-loop kung iba ang sumulat ng status)
                if (i.Installed && System.IO.File.Exists(i.Exe) && i.Version != null && i.Version > Updater.Mine) { RestartInto(i.Exe); return true; }
            }

            // 2) May update sa server
            var avail = st?.UpdateVersion ?? "";
            bool has = avail != "" && Version.TryParse(avail, out var v) && v > Updater.Mine;
            updateItem.Visible = updateSep.Visible = has;
            if (has)
            {
                updateItem.Text = "Install update " + avail;
                if (st.UpdateMandatory) { /* ang service na ang mag-i-install */ }
                else if (!cancelledThisSession && !Prefs.NeverAskUpdates && DateTime.Now >= Prefs.SnoozeUntil && prompt == null) ShowPrompt(false);
            }
            if (prompt != null) prompt.UpdateFrom(st);

            // 3) Pinalitan ng IT ang pangalan ng PC -> paalalahanan na mag-restart
            var ren = st?.PendingRename ?? "";
            if (ren != "" && ren != renameShown)
            {
                renameShown = ren;
                icon.ShowBalloonTip(15000, AppInfo.Name, $"IT changed this computer's name to {ren}. Save your work and restart the PC to finish.", ToolTipIcon.Info);
            }
            return false;
        }

        private void ShowPrompt(bool fromMenu)
        {
            var st = StatusStore.Read();
            if (st == null || string.IsNullOrEmpty(st.UpdateVersion)) return;
            if (prompt != null) { prompt.Activate(); return; }
            prompt = new UpdatePrompt(st);
            prompt.FormClosed += (s, e) =>
            {
                switch (prompt.Choice)
                {
                    case UpdateChoice.Later: Prefs.SnoozeUntil = DateTime.Now.AddHours(4); break;
                    case UpdateChoice.Cancel: cancelledThisSession = true; break;
                    case UpdateChoice.Never: Prefs.NeverAskUpdates = true; break;
                }
                prompt = null;
            };
            prompt.Show();
            prompt.Activate();
        }

        private void RestartInto(string exe)
        {
            Log.Write("Tray: restarting into the new version");
            timer.Stop();
            // Ipakita sandali na tapos na, saka isara ang lahat ng window ng lumang version
            if (prompt != null) { try { prompt.ShowDone(); prompt.Refresh(); System.Threading.Thread.Sleep(1500); prompt.Close(); } catch { } }
            try { icon.Visible = false; icon.Dispose(); } catch { }
            try { trayMutex?.ReleaseMutex(); trayMutex?.Dispose(); trayMutex = null; } catch { }
            try { Process.Start(new ProcessStartInfo(exe, "--tray --restarted") { UseShellExecute = false }); } catch (Exception ex) { Log.Write("Tray restart: " + ex.Message); }
            // Siguradong magsasara ang lumang process (kahit may bukas pang window)
            Environment.Exit(0);
        }

        private MonitorStatus lastSt;
        private void UpdateSub(MonitorStatus st = null)
        {
            if (st != null) lastSt = st;
            st = lastSt;
            headerSub.Text = st == null ? "No report yet" : "Last report " + StatusStore.Ago(st.LastCycle) + (st.Hostname != "" ? "  ·  " + st.Hostname : "");
        }

        /// <summary>Koppel icon + maliit na bilog ng estado sa kanang-ibaba.</summary>
        private void SetIcon(string kind)
        {
            int n = baseIcon.Width;
            using (var b = new Bitmap(n, n))
            {
                using (var g = Graphics.FromImage(b))
                {
                    g.SmoothingMode = SmoothingMode.AntiAlias;
                    g.DrawImage(baseIcon, 0, 0, n, n);
                    if (kind != "ok")
                    {
                        float d = n * 0.5f;
                        var r = new RectangleF(n - d, n - d, d - 0.5f, d - 0.5f);
                        using (var w = new SolidBrush(Color.White)) g.FillEllipse(w, r.X - 1, r.Y - 1, r.Width + 2, r.Height + 2);
                        using (var br = new SolidBrush(Theme.Kind(kind).fg)) g.FillEllipse(br, r);
                    }
                }
                var h = b.GetHicon();
                var old = icon.Icon;
                icon.Icon = Icon.FromHandle(h);
                old?.Dispose();
                if (lastHandle != IntPtr.Zero) DestroyIcon(lastHandle);
                lastHandle = h;
            }
        }

        // ================================================================ ACTIONS
        private void Open(string page)
        {
            var i = Installer.Detect();
            var exe = i.Installed ? i.Exe : AppInfo.ExePath;
            try { Process.Start(new ProcessStartInfo(exe, "--control" + (page != null ? " " + page : "")) { UseShellExecute = false }); }
            catch (Exception ex) { Log.Write("Tray: " + ex.Message); }
        }

        private void ReportNow()
        {
            if (PipeClient.Send("reload", 3000))
                icon.ShowBalloonTip(3000, AppInfo.Name, "Sending a report now…", ToolTipIcon.Info);
            else
                icon.ShowBalloonTip(6000, AppInfo.Name, "The background service is not running. Open the Control Panel to start it.", ToolTipIcon.Warning);
        }

        private void Quit()
        {
            if (MessageBox.Show("Hide the tray icon?\n\nThis PC keeps reporting in the background. The icon comes back the next time you sign in, or open Koppel PC Monitor from the Start menu.",
                    AppInfo.Name, MessageBoxButtons.OKCancel, MessageBoxIcon.Information) != DialogResult.OK) return;
            ExitThread();
        }

        protected override void ExitThreadCore()
        {
            timer.Stop();
            icon.Visible = false;
            icon.Dispose();
            if (lastHandle != IntPtr.Zero) DestroyIcon(lastHandle);
            base.ExitThreadCore();
        }
    }

    // ======================================================================= menu look
    /// <summary>Malinis na menu: puting background, bilog na highlight, manipis na separator.</summary>
    internal sealed class MenuRenderer : ToolStripProfessionalRenderer
    {
        public MenuRenderer() : base(new MenuColors()) { RoundedEdges = false; }

        protected override void OnRenderMenuItemBackground(ToolStripItemRenderEventArgs e)
        {
            if (!e.Item.Selected || !e.Item.Enabled || e.Item is ToolStripLabel) return;
            var g = e.Graphics;
            g.SmoothingMode = SmoothingMode.AntiAlias;
            var r = new RectangleF(4, 1, e.Item.Width - 8, e.Item.Height - 2);
            using (var p = Theme.Round(r, Theme.S(6)))
            using (var b = new SolidBrush(Theme.PrimarySoft)) g.FillPath(b, p);
        }

        protected override void OnRenderSeparator(ToolStripSeparatorRenderEventArgs e)
        {
            int y = e.Item.Height / 2;
            using (var p = new Pen(Theme.Divider)) e.Graphics.DrawLine(p, 12, y, e.Item.Width - 12, y);
        }

        protected override void OnRenderItemText(ToolStripItemTextRenderEventArgs e)
        {
            if (e.Item is ToolStripMenuItem && e.Item.Enabled && !(e.Item is ToolStripLabel)) e.TextColor = Theme.Text;
            base.OnRenderItemText(e);
        }

        protected override void OnRenderImageMargin(ToolStripRenderEventArgs e) { }

        protected override void OnRenderToolStripBorder(ToolStripRenderEventArgs e)
        {
            using (var p = new Pen(Theme.BorderStrong)) e.Graphics.DrawRectangle(p, 0, 0, e.AffectedBounds.Width - 1, e.AffectedBounds.Height - 1);
        }
    }

    internal sealed class MenuColors : ProfessionalColorTable
    {
        public override Color ToolStripDropDownBackground => Color.White;
        public override Color ImageMarginGradientBegin => Color.White;
        public override Color ImageMarginGradientMiddle => Color.White;
        public override Color ImageMarginGradientEnd => Color.White;
        public override Color MenuBorder => Theme.BorderStrong;
        public override Color MenuItemBorder => Color.Transparent;
        public override Color MenuItemSelected => Theme.PrimarySoft;
        public override Color SeparatorDark => Theme.Divider;
        public override Color SeparatorLight => Color.White;
    }
}

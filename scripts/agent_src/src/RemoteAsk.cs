// ============================================================================
//  REMOTE ASK  (1.3.12)  - parang AnyDesk: Koppel pop-up na may pangalan ng IT
// ============================================================================
//  ANO ITO : Bago ma-remote ang PC, tinatanong muna si user gamit ang SARILING
//            pop-up ng Koppel PC Monitor: pangalan at posisyon ng IT sa ITSM,
//            Allow / Deny. (Ang Windows na "Remote Control Request" ay laging
//            "PC\localadmin" ang nakasulat - hindi iyon mababago.)
//
//  DALOY   : 1. ITSM: IT -> Connect RDP -> request (pcinv_remote_req_tb)
//            2. Service (SYSTEM): Poll() kada ~4 s habang may naka-login
//               -> may "ask" -> ShowInSession(): bubuksan ang "--ask-remote"
//               sa session ni user (token niya mismo, walang admin)
//            3. User: Allow -> exit 10 | Deny -> 11 | walang sagot -> 12
//            4. Allow: RemoteSupport.AllowControl() = pansamantalang walang
//               Windows Yes/No (ilang minuto lang, bumabalik nang kusa);
//               saka sasagutin ang ITSM -> ibibigay sa IT ang link.
//               Kung lumabas pa rin ang Windows Yes/No, ang pop-up process
//               ang pipindot ng "Yes" (si user na mismo ang nag-Allow).
//
//  DATA    : walang bagong file; ang sagot ay nasa ITSM (pcinv_agent.php)
// ============================================================================
using System;
using System.Collections.Generic;
using System.Diagnostics;
using System.Drawing;
using System.Linq;
using System.Runtime.InteropServices;
using System.Text;
using System.Threading;
using System.Web.Script.Serialization;
using System.Windows.Forms;

namespace Koppel.PcMonitor
{
    internal static class RemoteAsk
    {
        public const int ExitAllow = 10, ExitDeny = 11, ExitTimeout = 12;
        /// <summary>Ilang segundo bukas ang shadow nang walang Windows Yes/No pagka-Allow.</summary>
        public const int AllowSeconds = 180;

        // ================================================================ SERVICE (SYSTEM)
        private static readonly HashSet<string> handled = new HashSet<string>();

        // Mga server na nagsabing kaya nila ito ("can_ask" sa sagot ng ulat). Ang iba: HINDI pino-poll.
        private static readonly Dictionary<string, bool> capable = new Dictionary<string, bool>();
        public static void SetCapable(ServerEntry s, SendResult r)
        {
            if (!r.Ok || r.Json == null) return;           // hindi naabot: panatilihin ang huling alam
            lock (capable) capable[s.Id ?? s.Url] = r.Json.ContainsKey("can_ask");
        }
        private static bool CanAsk(ServerEntry s) { lock (capable) return capable.TryGetValue(s.Id ?? s.Url, out var c) && c; }

        /// <summary>
        /// Isang ikot: tanungin ang bawat server kung may remote request para sa PC na ito.
        /// Ibinabalik kung may naka-login (kung wala, mas madalang ang ikot).
        /// </summary>
        public static bool Poll(MonitorConfig cfg)
        {
            int sid = ActiveConsoleSession();
            if (sid <= 0) return false;
            var st = StatusStore.Read();
            // ask_host / ask_mac (hindi hostname / mac): ang lumang ITSM ay tatanggi (422) sa halip na
            // i-save ito bilang ulat na walang laman (1.3.12 bug: nabubura ang IP / user ng PC).
            var id = new Dictionary<string, object>
            {
                ["ask_host"] = Environment.MachineName,
                ["ask_mac"] = st?.Mac ?? "",
            };
            foreach (var s in cfg.Servers.Where(x => x.Enabled && Reporter.HasAuth(x) && CanAsk(x)))
            {
                var body = new Dictionary<string, object>(id) { ["poll"] = true };
                var r = Reporter.Ask(s, body);
                if (!r.Ok || r.Json == null || !(r.Json.TryGetValue("ask", out var a) && a is Dictionary<string, object> ask)) continue;
                string key = Convert.ToString(ask.TryGetValue("key", out var k) ? k : "");
                if (key.Length != 32) continue;
                lock (handled) { if (!handled.Add(key)) continue; if (handled.Count > 200) handled.Clear(); }
                var srv = s;
                new Thread(() => Handle(srv, id, key, ask, sid)) { IsBackground = true, Name = "ask" }.Start();
            }
            return true;
        }

        private static void Handle(ServerEntry s, Dictionary<string, object> id, string key, Dictionary<string, object> ask, int sid)
        {
            string by = Clean(ask.TryGetValue("by", out var b) ? b : "", 150);
            string title = Clean(ask.TryGetValue("title", out var t) ? t : "", 150);
            int secs = 60;
            try { secs = Math.Max(15, Math.Min(120, Convert.ToInt32(ask.TryGetValue("secs", out var x) ? x : 60))); } catch { }
            Log.Write($"Remote request from {by} ({s.Name}) - asking the user");

            string result, msg = "";
            var arg = Convert.ToBase64String(Encoding.UTF8.GetBytes(new JavaScriptSerializer().Serialize(
                new Dictionary<string, object> { ["by"] = by, ["title"] = title, ["secs"] = secs, ["pc"] = Environment.MachineName })));
            var exe = Installer.Detect().Exe;
            if (string.IsNullOrEmpty(exe)) exe = AppInfo.ExePath;
            int code = TrayLauncher.RunInSessionWait(sid, exe, "--ask-remote " + arg, (secs + 15) * 1000, out var err);
            if (code == ExitAllow)
            {
                // Pansamantalang walang Windows Yes/No - si user na mismo ang nag-Allow
                try { RemoteSupport.AllowControl(AllowSeconds); }
                catch (Exception ex) { Log.Write("Remote request: " + ex.Message); }
                // 1.3.20: ang taga-pindot ng Windows "Yes" ay SYSTEM (sa session ni user) para hindi ma-block
                var ce = TrayLauncher.StartAsSystemInSession(sid, exe, "--click-yes " + AllowSeconds);
                if (ce != null) Log.Write("Remote request: could not start the Yes helper (" + ce + ")");
                result = "allow";
            }
            else if (code == ExitDeny) result = "deny";
            else if (code == ExitTimeout) result = "timeout";
            else { result = "failed"; msg = err ?? ("exit " + code); }
            Log.Write($"Remote request from {by}: " + (result == "allow" ? "allowed by the user" : result == "deny" ? "declined by the user" : result == "timeout" ? "no answer" : "could not ask (" + msg + ")"));

            var ans = new Dictionary<string, object>(id) { ["answer"] = key, ["result"] = result, ["msg"] = msg };
            for (int i = 0; i < 3; i++) { if (Reporter.Ask(s, ans).Ok) break; Thread.Sleep(2000); }
        }

        private static string Clean(object v, int max)
        {
            var s = new string(Convert.ToString(v ?? "").Where(c => !char.IsControl(c)).ToArray()).Trim();
            return s.Length > max ? s.Substring(0, max) : s;
        }

        /// <summary>Session ng user na nakaupo sa PC (console). -1 kung walang naka-login.</summary>
        private static int ActiveConsoleSession()
        {
            uint sid = WTSGetActiveConsoleSessionId();
            if (sid == 0xFFFFFFFF || sid == 0) return RemoteSupport.ActiveSession("");   // hal. naka-RDP ang user
            // May user ba talaga (hindi lang login screen)?
            foreach (var p in Process.GetProcessesByName("explorer"))
                using (p) if (p.SessionId == sid) return (int)sid;
            return -1;
        }
        [DllImport("kernel32.dll")] private static extern uint WTSGetActiveConsoleSessionId();

        // ================================================================ USER SESSION (--ask-remote)
        public static int Run(string b64)
        {
            Dictionary<string, object> a;
            try { a = new JavaScriptSerializer().Deserialize<Dictionary<string, object>>(Encoding.UTF8.GetString(Convert.FromBase64String(b64 ?? ""))); }
            catch { return 2; }
            string by = Clean(a.TryGetValue("by", out var b) ? b : "", 150);
            string title = Clean(a.TryGetValue("title", out var t) ? t : "", 150);
            string pc = Clean(a.TryGetValue("pc", out var p) ? p : "", 64);
            int secs = 60;
            try { secs = Math.Max(15, Math.Min(120, Convert.ToInt32(a.TryGetValue("secs", out var x) ? x : 60))); } catch { }
            if (by == "") by = "IT Support";

            int code;
            using (var f = new AskForm(by, title, pc, secs))
            {
                f.ShowDialog();
                code = f.Code;
            }
            // 1.3.16: sumagot AGAD (dati naghihintay muna ng hanggang 2 minuto dito -> nag-e-expire ang
            // request sa ITSM bago dumating ang Allow). Ang pagbabantay sa Windows "Yes" ay hiwalay na process.
            // 1.3.20: ang service na (SYSTEM) ang nagpapatakbo ng taga-pindot ng Windows "Yes"
            return code;
        }

        /// <summary>--click-yes N: hiwalay na process (session ni user) na pumipindot ng Windows "Yes".</summary>
        public static int RunClickYes(string secs)
        {
            int n = 120;
            int.TryParse(secs, out n);
            ClickWindowsYes(Math.Max(10, Math.Min(180, n)));
            return 0;
        }

        /// <summary>
        /// Pamalit lang: kung lumabas pa rin ang Windows "Remote Control Request" (hal. hindi
        /// pa nailalapat ang setting), pindutin ang "Yes" - si user na ang nag-Allow sa Koppel.
        /// </summary>
        private static void ClickWindowsYes(int seconds)
        {
            var until = DateTime.Now.AddSeconds(Math.Min(seconds, 120));
            bool warned = false;
            while (DateTime.Now < until)
            {
                IntPtr found = IntPtr.Zero;
                EnumWindows((h, l) =>
                {
                    if (!IsWindowVisible(h)) return true;
                    var sb = new StringBuilder(256); GetWindowText(h, sb, sb.Capacity);
                    var cls = new StringBuilder(64); GetClassName(h, cls, cls.Capacity);
                    var title = sb.ToString();
                    if (cls.ToString() == "#32770" && (title.IndexOf("Remote Control Request", StringComparison.OrdinalIgnoreCase) >= 0
                                                    || title.IndexOf("Remote Control", StringComparison.OrdinalIgnoreCase) >= 0)) { found = h; return false; }
                    return true;
                }, IntPtr.Zero);
                if (found != IntPtr.Zero)
                {
                    var yes = GetDlgItem(found, 6);   // IDYES
                    if (yes == IntPtr.Zero) yes = FindButton(found, "yes");
                    // WM_COMMAND(IDYES) - gumagana kahit hindi naka-focus ang window (BM_CLICK minsan hindi)
                    SendMessage(found, 0x0111 /* WM_COMMAND */, (IntPtr)6, yes);
                    Thread.Sleep(500);
                    if (IsWindow(found) && IsWindowVisible(found) && yes != IntPtr.Zero)
                        SendMessage(yes, 0x00F5 /* BM_CLICK */, IntPtr.Zero, IntPtr.Zero);
                    Thread.Sleep(300);
                    bool gone = !IsWindow(found) || !IsWindowVisible(found);
                    if (gone) { Log.Write("Remote control: Windows prompt answered Yes (user allowed in Koppel)"); return; }
                    if (!warned) { warned = true; Log.Write("Remote control: Windows prompt found but Yes could not be pressed"); }
                }
                Thread.Sleep(400);
            }
        }

        private static IntPtr FindButton(IntPtr dlg, string text)
        {
            IntPtr hit = IntPtr.Zero;
            EnumChildWindows(dlg, (c, l) =>
            {
                var sb = new StringBuilder(64); GetWindowText(c, sb, sb.Capacity);
                if (sb.ToString().Replace("&", "").Trim().Equals(text, StringComparison.OrdinalIgnoreCase)) { hit = c; return false; }
                return true;
            }, IntPtr.Zero);
            return hit;
        }

        private delegate bool EnumProc(IntPtr h, IntPtr l);
        [DllImport("user32.dll")] private static extern bool EnumChildWindows(IntPtr p, EnumProc cb, IntPtr l);
        [DllImport("user32.dll")] private static extern bool IsWindow(IntPtr h);
        [DllImport("user32.dll")] private static extern bool EnumWindows(EnumProc cb, IntPtr l);
        [DllImport("user32.dll")] private static extern bool IsWindowVisible(IntPtr h);
        [DllImport("user32.dll", CharSet = CharSet.Unicode)] private static extern int GetWindowText(IntPtr h, StringBuilder s, int n);
        [DllImport("user32.dll", CharSet = CharSet.Unicode)] private static extern int GetClassName(IntPtr h, StringBuilder s, int n);
        [DllImport("user32.dll")] private static extern IntPtr GetDlgItem(IntPtr h, int id);
        [DllImport("user32.dll")] private static extern IntPtr SendMessage(IntPtr h, int msg, IntPtr w, IntPtr l);
    }

    /// <summary>Ang pop-up na nakikita ni user.</summary>
    internal sealed class AskForm : KDialog
    {
        public int Code { get; private set; } = RemoteAsk.ExitTimeout;
        private readonly System.Windows.Forms.Timer timer = new System.Windows.Forms.Timer { Interval = 1000 };
        private int left;

        public AskForm(string by, string title, string pc, int secs) : base("Koppel PC Monitor - Remote support request", 520, 330)
        {
            StartPosition = FormStartPosition.CenterScreen;
            ShowInTaskbar = true;
            TopMost = true;
            left = secs;
            Ok.Text = "Allow";
            Cancel.Text = "Deny";

            var note = UI.Para("");
            UI.Stack(Body,
                UI.Text("IT Support wants to connect", Theme.Small, Theme.Muted, 22),
                UI.Text(by, Theme.H1, Theme.Text, 36),
                UI.Text(title != "" ? title : "IT Koppel", Theme.BodyBold, Theme.Primary, 24),
                UI.Gap(8),
                UI.Para("wants to see and control your screen" + (pc != "" ? " on " + pc : "") + " to help you. "
                      + "You stay signed in and will see everything they do."),
                UI.Gap(8),
                note);
            void Tick() => note.Text = "Not you who asked for help? Click Deny.   (Closes in " + left + " s)";
            Tick();

            Ok.Click += (s, e) => { Code = RemoteAsk.ExitAllow; DialogResult = DialogResult.OK; Close(); };
            Cancel.Click += (s, e) => { Code = RemoteAsk.ExitDeny; };
            timer.Tick += (s, e) =>
            {
                left--;
                if (left <= 0) { timer.Stop(); Code = RemoteAsk.ExitTimeout; DialogResult = DialogResult.Abort; Close(); return; }
                Tick();
            };
            Shown += (s, e) =>
            {
                Activate(); BringToFront();
                System.Media.SystemSounds.Asterisk.Play();
                FlashWindowEx(this);
                timer.Start();
                Cancel.Focus();          // Enter = hindi aksidenteng Allow
            };
            FormClosing += (s, e) => { timer.Stop(); if (DialogResult == DialogResult.Cancel && Code == RemoteAsk.ExitTimeout) Code = RemoteAsk.ExitDeny; };
        }

        private static void FlashWindowEx(Form f)
        {
            try
            {
                var fi = new FLASHWINFO { cbSize = (uint)Marshal.SizeOf(typeof(FLASHWINFO)), hwnd = f.Handle, dwFlags = 3 | 12, uCount = 5, dwTimeout = 0 };
                FlashWindowEx(ref fi);
            }
            catch { }
        }
        [StructLayout(LayoutKind.Sequential)]
        private struct FLASHWINFO { public uint cbSize; public IntPtr hwnd; public uint dwFlags; public uint uCount; public uint dwTimeout; }
        [DllImport("user32.dll")] private static extern bool FlashWindowEx(ref FLASHWINFO fi);
    }
}

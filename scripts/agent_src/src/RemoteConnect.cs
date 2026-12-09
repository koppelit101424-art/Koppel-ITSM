// ============================================================================
//  REMOTE CONNECT  (v1.3.5)
//  ANO ITO : Ang "Connect RDP" button ng ITSM ay nagbubukas ng link na
//            koppel-rdp://connect/?ip=..&port=..&session=..&user=..&name=..
//            Ang exe na ito (naka-install sa PC ng IT) ang sumasalo:
//              1) maliit na window - naka-fill na ang HOSTNAME\localadmin ng PC
//                 na ire-remote, password na lang ang ita-type
//              2) may naka-login na user -> mstsc /shadow (HINDI siya nalo-logout;
//                 lalabas sa kanya ang "Allow?") ; wala -> bagong RDP session
//  GAMIT   : RemoteConnect.Register(exe) / Unregister()  - Installer (admin)
//            RemoteConnect.Run(url)                      - Program (--connect)
//  TANDA   : Ang password ay inilalagay sa Windows Credential Manager
//            (TERMSRV/ip, para lang sa sign-in na ito) at binubura pagkalipas
//            ng 30 segundo; kung may dati nang naka-save, ibinabalik iyon.
//            Walang password na ipinapadala sa ITSM.
// ============================================================================
using System;
using System.Linq;
using System.Collections.Generic;
using System.Diagnostics;
using System.Drawing;
using System.Net;
using System.Runtime.InteropServices;
using System.Text.RegularExpressions;
using System.Threading;
using System.Windows.Forms;
using Microsoft.Win32;

namespace Koppel.PcMonitor
{
    internal static class RemoteConnect
    {
        public const string Scheme = "koppel-rdp";
        private const string ClassesKey = @"SOFTWARE\Classes\" + Scheme;

        // ------------------------------------------------------------ URL protocol
        public static void Register(string exe)
        {
            try
            {
                using (var k = Shell.LocalMachine.CreateSubKey(ClassesKey))
                {
                    k.SetValue("", "URL:Koppel Remote Desktop");
                    k.SetValue("URL Protocol", "");
                    using (var i = k.CreateSubKey("DefaultIcon")) i.SetValue("", exe + ",0");
                    using (var c = k.CreateSubKey(@"shell\open\command")) c.SetValue("", $"\"{exe}\" --connect \"%1\"");
                }
            }
            catch (Exception ex) { Log.Write("Could not register koppel-rdp links: " + ex.Message); }
        }

        public static void Unregister()
        {
            try { Shell.LocalMachine.DeleteSubKeyTree(ClassesKey, false); } catch { }
        }

        // ------------------------------------------------------------ link -> connect
        internal sealed class Target
        {
            public string Ip = "", Name = "", User = "", SignedIn = "";
            public bool Domain;                     // 1.3.18: PC na naka-AD -> domain admin ang hihingin
            public List<string> Admins = new List<string>();   // 1.3.20: maraming local admin -> cards na pagpipilian
            public int Port = 3389, Session;
            public string Address => Ip.Contains(":") ? (Port == 3389 ? "[" + Ip + "]" : "[" + Ip + "]:" + Port) : (Port == 3389 ? Ip : Ip + ":" + Port);
        }

        public static int Run(string url)
        {
            var t = Parse(url);
            if (t == null)
            {
                MessageBox.Show("This link is not a valid Koppel ITSM connect link.", AppInfo.Name, MessageBoxButtons.OK, MessageBoxIcon.Warning);
                return 2;
            }
            using (var dlg = new ConnectDialog(t))
            {
                if (dlg.ShowDialog() != DialogResult.OK) return 0;
                if (t.Domain || dlg.UserName.Contains("@")) LastDomainUser = dlg.UserName;   // username lang (walang password)
                Connect(t, dlg.UserName, dlg.Password);
            }
            return 0;
        }

        /// <summary>1.3.18: huling domain admin username na ginamit ng IT sa PC na ito (HKCU; walang password).</summary>
        public static string LastDomainUser
        {
            get
            {
                try { using (var k = Microsoft.Win32.Registry.CurrentUser.OpenSubKey(@"Software\Koppel\PCMonitor")) return Convert.ToString(k?.GetValue("LastDomainUser") ?? ""); }
                catch { return ""; }
            }
            set
            {
                try { using (var k = Microsoft.Win32.Registry.CurrentUser.CreateSubKey(@"Software\Koppel\PCMonitor")) k.SetValue("LastDomainUser", value ?? ""); }
                catch { }
            }
        }

        private static readonly Regex SafeUser = new Regex(@"^[\p{L}\p{N}_.@\\ -]{1,104}$");
        private static readonly Regex SafeName = new Regex(@"^[\p{L}\p{N}_.\- ]{0,64}$");

        public static Target Parse(string url)
        {
            if (string.IsNullOrEmpty(url) || !url.StartsWith(Scheme + ":", StringComparison.OrdinalIgnoreCase)) return null;
            int q = url.IndexOf('?');
            if (q < 0) return null;
            var p = new Dictionary<string, string>(StringComparer.OrdinalIgnoreCase);
            foreach (var part in url.Substring(q + 1).Split('&'))
            {
                int eq = part.IndexOf('=');
                if (eq <= 0) continue;
                try { p[part.Substring(0, eq)] = Uri.UnescapeDataString(part.Substring(eq + 1).Replace('+', ' ')); } catch { }
            }
            var t = new Target();
            if (!p.TryGetValue("ip", out var ip) || !IPAddress.TryParse(ip, out var addr)) return null;
            t.Ip = addr.ToString();
            if (p.TryGetValue("port", out var ps) && int.TryParse(ps, out var port) && port > 0 && port < 65536) t.Port = port;
            if (p.TryGetValue("session", out var ss) && int.TryParse(ss, out var sid) && sid > 0 && sid < 65536) t.Session = sid;
            if (p.TryGetValue("user", out var u) && SafeUser.IsMatch(u)) t.User = u;
            if (p.TryGetValue("name", out var n) && SafeName.IsMatch(n)) t.Name = n;
            if (p.TryGetValue("signed_in", out var si) && SafeUser.IsMatch(si)) t.SignedIn = si;
            t.Domain = p.TryGetValue("domain", out var dm) && dm == "1";
            if (p.TryGetValue("admins", out var al))
                foreach (var a in al.Split(','))
                {
                    var an = a.Trim();
                    if (an != "" && SafeUser.IsMatch(an) && !an.Contains("\\") && t.Admins.Count < 8 && !t.Admins.Contains(an, StringComparer.OrdinalIgnoreCase)) t.Admins.Add(an);
                }
            return t;
        }

        private static void Connect(Target t, string user, string password)
        {
            string credTarget = "TERMSRV/" + t.Ip;
            IntPtr previous = IntPtr.Zero;
            bool wrote = false;
            if (password != "")
            {
                CredRead(credTarget, CRED_TYPE_DOMAIN_PASSWORD, 0, out previous);
                wrote = WriteCred(credTarget, user, password);
            }

            string args = "/v:" + t.Address + (t.Session > 0 ? " /shadow:" + t.Session + " /control" : "");
            try
            {
                // Shadow: ginagamit ng mstsc ang Windows login ng PC MO (hindi ang naka-save).
                // Kaya patakbuhin ito na ang network sign-in ay ang local admin ng PC na
                // ire-remote (parang "runas /netonly") - walang lalabas na ibang account.
                if (t.Session > 0 && password != "" && StartNetOnly(user, password, Shell.Sys("mstsc.exe"), args)) { }
                else Process.Start(Shell.Sys("mstsc.exe"), args);
            }
            catch (Exception ex)
            {
                MessageBox.Show("Could not start Remote Desktop: " + ex.Message, AppInfo.Name, MessageBoxButtons.OK, MessageBoxIcon.Error);
            }

            if (!wrote) { if (previous != IntPtr.Zero) CredFree(previous); return; }
            // Sapat na oras para mag-sign in ang mstsc, saka ibalik/burahin ang credential
            Thread.Sleep(30000);
            if (previous != IntPtr.Zero) { CredWriteRaw(previous, 0); CredFree(previous); }
            else CredDelete(credTarget, CRED_TYPE_DOMAIN_PASSWORD, 0);
        }

        // ------------------------------------------------------------ runas /netonly
        private const int LOGON_NETCREDENTIALS_ONLY = 2;

        [StructLayout(LayoutKind.Sequential, CharSet = CharSet.Unicode)]
        private struct STARTUPINFO
        {
            public int cb;
            public string lpReserved, lpDesktop, lpTitle;
            public int dwX, dwY, dwXSize, dwYSize, dwXCountChars, dwYCountChars, dwFillAttribute, dwFlags;
            public short wShowWindow, cbReserved2;
            public IntPtr lpReserved2, hStdInput, hStdOutput, hStdError;
        }
        [StructLayout(LayoutKind.Sequential)]
        private struct PROCESS_INFORMATION { public IntPtr hProcess, hThread; public int dwProcessId, dwThreadId; }

        [DllImport("advapi32.dll", CharSet = CharSet.Unicode, SetLastError = true)]
        private static extern bool CreateProcessWithLogonW(string user, string domain, string password, int logonFlags,
            string app, System.Text.StringBuilder cmd, int flags, IntPtr env, string dir, ref STARTUPINFO si, out PROCESS_INFORMATION pi);
        [DllImport("kernel32.dll")]
        private static extern bool CloseHandle(IntPtr h);

        /// <summary>Patakbuhin ang app na ang NETWORK sign-in ay HOST\user (lokal pa rin ang session mo).</summary>
        private static bool StartNetOnly(string user, string password, string exe, string args)
        {
            int cut = user.IndexOf('\\');
            // DOMAIN\user | PC\user | user@domain.local (UPN: domain = null, ayon sa Windows)
            string dom = cut > 0 ? user.Substring(0, cut) : user.Contains("@") ? null : ".";
            string name = cut > 0 ? user.Substring(cut + 1) : user;
            var si = new STARTUPINFO { cb = Marshal.SizeOf(typeof(STARTUPINFO)) };
            var cmd = new System.Text.StringBuilder("\"" + exe + "\" " + args);
            if (!CreateProcessWithLogonW(name, dom, password, LOGON_NETCREDENTIALS_ONLY, null, cmd, 0, IntPtr.Zero,
                                         Environment.GetFolderPath(Environment.SpecialFolder.System), ref si, out var pi))
            {
                Log.Write("Connect: could not start Remote Desktop as " + user + " (error " + Marshal.GetLastWin32Error() + ")");
                return false;
            }
            CloseHandle(pi.hThread); CloseHandle(pi.hProcess);
            return true;
        }

        // ------------------------------------------------------------ Credential Manager
        private const int CRED_TYPE_DOMAIN_PASSWORD = 2, CRED_PERSIST_SESSION = 1;

        [StructLayout(LayoutKind.Sequential, CharSet = CharSet.Unicode)]
        private struct CREDENTIAL
        {
            public int Flags, Type;
            public string TargetName, Comment;
            public System.Runtime.InteropServices.ComTypes.FILETIME LastWritten;
            public int CredentialBlobSize;
            public IntPtr CredentialBlob;
            public int Persist, AttributeCount;
            public IntPtr Attributes;
            public string TargetAlias, UserName;
        }

        [DllImport("advapi32.dll", EntryPoint = "CredWriteW", CharSet = CharSet.Unicode, SetLastError = true)]
        private static extern bool CredWrite(ref CREDENTIAL c, int flags);
        [DllImport("advapi32.dll", EntryPoint = "CredWriteW", CharSet = CharSet.Unicode, SetLastError = true)]
        private static extern bool CredWriteRaw(IntPtr c, int flags);
        [DllImport("advapi32.dll", EntryPoint = "CredReadW", CharSet = CharSet.Unicode, SetLastError = true)]
        private static extern bool CredRead(string target, int type, int flags, out IntPtr cred);
        [DllImport("advapi32.dll", EntryPoint = "CredDeleteW", CharSet = CharSet.Unicode, SetLastError = true)]
        private static extern bool CredDelete(string target, int type, int flags);
        [DllImport("advapi32.dll")]
        private static extern void CredFree(IntPtr buf);

        private static bool WriteCred(string target, string user, string password)
        {
            IntPtr blob = Marshal.StringToCoTaskMemUni(password);
            try
            {
                var c = new CREDENTIAL
                {
                    Type = CRED_TYPE_DOMAIN_PASSWORD, TargetName = target, UserName = user,
                    CredentialBlob = blob, CredentialBlobSize = password.Length * 2, Persist = CRED_PERSIST_SESSION,
                };
                if (CredWrite(ref c, 0)) return true;
                Log.Write("Connect: could not save the sign-in for " + target + " (error " + Marshal.GetLastWin32Error() + ")");
                return false;
            }
            finally { Marshal.ZeroFreeCoTaskMemUnicode(blob); }
        }
    }

    // ======================================================================= Dialog
    internal sealed class ConnectDialog : KDialog
    {
        private readonly KInput user = new KInput();
        private readonly KInput pass = new KInput();
        public string UserName => user.Text.Trim();
        public string Password => pass.Box.Text;

        private AdminCard chosen;
        private static int CardRows(RemoteConnect.Target t) => t.Admins.Count > 1 && !t.Domain ? (t.Admins.Count + 1) / 2 : 0;

        public ConnectDialog(RemoteConnect.Target t) : base("Connect - " + (t.Name != "" ? t.Name : t.Ip), 560,
            (t.Session > 0 ? 500 : 430) + (CardRows(t) > 0 ? 6 + CardRows(t) * 76 : 0))
        {
            StartPosition = FormStartPosition.CenterScreen;
            ShowInTaskbar = true;
            TopMost = true;
            Ok.Text = "Connect";
            // PC na naka-AD: domain admin (KOPPEL\...) - ang huling ginamit mo, kung pareho ang domain
            string prefill = t.User != "" ? t.User : (t.Name != "" ? t.Name + "\\" : "");
            if (t.Domain && prefill.EndsWith("\\"))
            {
                var last = RemoteConnect.LastDomainUser;
                if (last.StartsWith(prefill, StringComparison.OrdinalIgnoreCase) && last.Length > prefill.Length) prefill = last;
            }
            user.Text = prefill;
            pass.Box.UseSystemPasswordChar = true;
            bool askUser = prefill == "" || prefill.EndsWith("\\");

            var items = new List<Control>
            {
                UI.Text(t.Name != "" ? t.Name : t.Ip, Theme.H1, Theme.Text, 36),
                UI.Text(t.Ip + (t.Port != 3389 ? " : " + t.Port : ""), Theme.Small, Theme.Muted, 22),
                UI.Gap(6),
            };
            if (t.Session > 0)
            {
                // Sino ang naka-sign in ngayon - ang screen niya ang makikita mo
                items.Add(FieldLabel("Signed in on this PC now"));
                items.Add(UI.Text(t.SignedIn != "" ? t.SignedIn : "(a user)", Theme.H2, Theme.Primary, 28));
                items.Add(UI.Para("You will see and control this user's screen. They stay signed in."));
            }
            else items.Add(UI.Para("No one is signed in, so this opens a new Remote Desktop session."));
            items.Add(UI.Gap(10));
            int rows = CardRows(t);
            if (rows > 0)
            {
                // 1.3.20: higit sa isang admin ang PC -> isang card bawat admin; ang pinili ang gagamitin
                items.Add(FieldLabel("Choose the admin account of this PC (" + t.Admins.Count + " admins)"));
                var grid = new TableLayoutPanel { ColumnCount = 2, RowCount = rows, Height = rows * Theme.S(76), BackColor = Color.Transparent, Margin = Padding.Empty, Padding = Padding.Empty };
                grid.ColumnStyles.Add(new ColumnStyle(SizeType.Percent, 50));
                grid.ColumnStyles.Add(new ColumnStyle(SizeType.Percent, 50));
                for (int r = 0; r < rows; r++) grid.RowStyles.Add(new RowStyle(SizeType.Absolute, Theme.S(76)));
                string host = t.Name != "" ? t.Name : "";
                foreach (var a in t.Admins)
                {
                    bool on = t.SignedIn != "" && (t.SignedIn.Equals(a, StringComparison.OrdinalIgnoreCase) || t.SignedIn.EndsWith("\\" + a, StringComparison.OrdinalIgnoreCase));
                    var c = new AdminCard(a, host != "" ? host + "\\" + a : a, on) { Dock = DockStyle.Fill, Margin = Theme.Pad(0, 0, 8, 8) };
                    c.Click += (s, e) =>
                    {
                        if (chosen != null) chosen.Selected = false;
                        chosen = c; c.Selected = true;
                        user.Text = host != "" ? host + "\\" + a : a;
                        pass.Box.Focus();
                    };
                    grid.Controls.Add(c);
                }
                items.Add(grid);
                user.Text = "";
            }
            else
            {
                items.Add(FieldLabel(t.Domain ? "Domain admin account (e.g. KOPPEL\\itadmin)" : "Admin account of this PC"));
                items.Add(user);
            }
            items.Add(UI.Gap(10));
            items.Add(FieldLabel("Password"));
            items.Add(pass);
            UI.Stack(Body, items.ToArray());

            Ok.Click += (s, e) =>
            {
                if (CardRows(t) > 0 && chosen == null) { System.Media.SystemSounds.Beep.Play(); return; }   // pumili muna ng admin
                if (UserName == "" || UserName.EndsWith("\\")) { System.Media.SystemSounds.Beep.Play(); user.Box.Focus(); user.Box.SelectionStart = user.Box.Text.Length; return; }
                if (Password == "") { System.Media.SystemSounds.Beep.Play(); pass.Box.Focus(); return; }
                DialogResult = DialogResult.OK; Close();
            };
            AcceptButton = Ok;
            Shown += (s, e) =>
            {
                Activate();
                if (CardRows(t) > 0) { }
                else if (!askUser) pass.Box.Focus();
                else { user.Box.Focus(); user.Box.SelectionStart = user.Box.Text.Length; }
            };
        }
    }

    /// <summary>1.3.20: card ng isang local admin sa Connect dialog (pindutin para piliin).</summary>
    internal sealed class AdminCard : Control
    {
        private readonly string name, full; private readonly bool signedIn;
        private bool selected, hover;
        public bool Selected { get => selected; set { selected = value; Invalidate(); } }
        public AdminCard(string name, string full, bool signedIn)
        {
            SetStyle(ControlStyles.UserPaint | ControlStyles.AllPaintingInWmPaint | ControlStyles.OptimizedDoubleBuffer | ControlStyles.ResizeRedraw | ControlStyles.SupportsTransparentBackColor | ControlStyles.Selectable, true);
            this.name = name; this.full = full; this.signedIn = signedIn;
            BackColor = Color.Transparent; Cursor = Cursors.Hand; TabStop = true;
            AccessibleName = "Admin " + full; AccessibleRole = AccessibleRole.RadioButton;
        }
        protected override void OnMouseEnter(EventArgs e) { hover = true; Invalidate(); base.OnMouseEnter(e); }
        protected override void OnMouseLeave(EventArgs e) { hover = false; Invalidate(); base.OnMouseLeave(e); }
        protected override void OnGotFocus(EventArgs e) { Invalidate(); base.OnGotFocus(e); }
        protected override void OnLostFocus(EventArgs e) { Invalidate(); base.OnLostFocus(e); }
        protected override void OnKeyDown(KeyEventArgs e)
        {
            if (e.KeyCode == Keys.Space || e.KeyCode == Keys.Enter) { OnClick(EventArgs.Empty); e.Handled = true; }
            base.OnKeyDown(e);
        }
        protected override void OnPaint(PaintEventArgs e)
        {
            var g = e.Graphics;
            g.Clear(Theme.BackOf(Parent));
            Theme.Smooth(g);
            var r = new Rectangle(1, 1, Width - 3, Height - 3);
            Color fill = selected ? Theme.PrimarySoft : hover ? Theme.PrimarySofter : Theme.Sidebar;
            Color line = selected ? Theme.Primary : (hover || Focused) ? Theme.Accent : Theme.Border;
            using (var path = Theme.Round(r, Theme.Px(this, 10)))
            {
                using (var b = new SolidBrush(fill)) g.FillPath(b, path);
                using (var p = new Pen(line, selected ? 2f : 1.2f)) g.DrawPath(p, path);
            }
            int av = Theme.Px(this, 34), pad = Theme.Px(this, 12);
            var ar = new Rectangle(pad, (Height - av) / 2, av, av);
            using (var b = new SolidBrush(selected ? Theme.Primary : Theme.PrimarySoft)) g.FillEllipse(b, ar);
            TextRenderer.DrawText(g, name.Substring(0, 1).ToUpperInvariant(), Theme.BodyBold, ar, selected ? Color.White : Theme.Primary,
                TextFormatFlags.HorizontalCenter | TextFormatFlags.VerticalCenter | TextFormatFlags.NoPrefix);
            int x = ar.Right + Theme.Px(this, 10), w = Width - x - pad;
            var tf = TextFormatFlags.NoPrefix | TextFormatFlags.EndEllipsis | TextFormatFlags.SingleLine;
            int top = Theme.Px(this, signedIn ? 8 : 15);
            TextRenderer.DrawText(g, name, Theme.BodyBold, new Rectangle(x, top, w, Theme.Px(this, 20)), Theme.Text, tf);
            TextRenderer.DrawText(g, full, Theme.Small, new Rectangle(x, top + Theme.Px(this, 19), w, Theme.Px(this, 18)), Theme.Muted, tf);
            if (signedIn)
                TextRenderer.DrawText(g, "Signed in now", Theme.SmallBold, new Rectangle(x, top + Theme.Px(this, 37), w, Theme.Px(this, 18)), Theme.Success, tf);
            if (selected)
            {
                var cr = new Rectangle(Width - pad - Theme.Px(this, 16), Theme.Px(this, 8), Theme.Px(this, 16), Theme.Px(this, 16));
                using (var gf = Theme.Icon(9f)) Theme.Glyph(g, Theme.GCheck, gf, Theme.Primary, cr);
            }
        }
    }
}

// ============================================================================
//  INSTALLER
//  ANO ITO : Install / Update / Repair / Uninstall ng Koppel PC Monitor.
//            Lahat ng hakbang ay nag-uulat ng progress (para sa progress bar).
//  DATA    : Program Files\<napiling folder>\KoppelPCMonitor.exe
//            Service "KoppelPCMonitor" (SYSTEM, auto-start sa boot)
//            HKLM ...\Run  (tray sa pag-login ng bawat user)
//            HKLM ...\Uninstall\KoppelPCMonitor  (Apps & features)
// ============================================================================
using System;
using System.Collections.Generic;
using System.Diagnostics;
using System.IO;
using System.Linq;
using System.Threading;

namespace Koppel.PcMonitor
{
    internal sealed class InstallOptions
    {
        public string InstallDir = AppInfo.DefaultInstallDir;
        public List<string> Tokens = new List<string>();
        public bool TrayAtLogon = true;
        public bool StartMenu = true;
        public bool Desktop;
        public bool TrustCert = true;
        /// <summary>Buksan (at bantayan) ang Remote Desktop para sa IT. false = pinili ng IT na huwag.</summary>
        public bool EnableRdp = true;
        /// <summary>Remote control (shadow, firewall, UAC). false = pinili ng IT na huwag.</summary>
        public bool EnableSupport = true;
    }

    internal sealed class InstalledInfo
    {
        public bool Installed;
        public Version Version;
        public string Dir;
        public string Exe;
        public bool Legacy;      // lumang PowerShell version
    }

    internal sealed class Step
    {
        public readonly int Percent;
        public readonly string Text;
        public Step(int percent, string text) { Percent = percent; Text = text; }
    }

    internal static class Installer
    {
        public static string TrayLink(string dir) => Path.Combine(dir, "KoppelPCMonitor Tray.lnk");

        public static InstalledInfo Detect()
        {
            var i = new InstalledInfo();
            try
            {
                using (var k = Shell.LocalMachine.OpenSubKey(AppInfo.UninstallKey))
                {
                    if (k != null)
                    {
                        i.Dir = k.GetValue("InstallLocation") as string;
                        Version.TryParse(k.GetValue("DisplayVersion") as string ?? "", out i.Version);
                    }
                }
            }
            catch { }
            if (!string.IsNullOrEmpty(i.Dir))
            {
                i.Exe = Path.Combine(i.Dir, AppInfo.ExeName);
                i.Installed = File.Exists(i.Exe);
                if (i.Installed)
                {
                    try { var fv = FileVersionInfo.GetVersionInfo(i.Exe); i.Version = new Version(fv.FileMajorPart, fv.FileMinorPart, fv.FileBuildPart); } catch { }
                }
                else if (File.Exists(Path.Combine(i.Dir, "itsm_agent.ps1"))) i.Legacy = true;
            }
            if (!i.Installed && File.Exists(AppInfo.LegacyConfigFile)) i.Legacy = true;
            return i;
        }

        public static bool SamePath(string a, string b)
        {
            try { return string.Equals(Path.GetFullPath(a).TrimEnd('\\'), Path.GetFullPath(b).TrimEnd('\\'), StringComparison.OrdinalIgnoreCase); }
            catch { return false; }
        }

        public static bool IsInside(string file, string dir)
        {
            if (string.IsNullOrEmpty(file) || string.IsNullOrEmpty(dir)) return false;
            try { return Path.GetFullPath(file).StartsWith(Path.GetFullPath(dir).TrimEnd('\\') + "\\", StringComparison.OrdinalIgnoreCase); }
            catch { return false; }
        }

        // ================================================================ INSTALL
        /// <summary>Install, Update o Repair (pareho ang hakbang; ang token at setting ay hindi nawawala).</summary>
        public static Dictionary<string, SendResult> Install(InstallOptions o, IProgress<Step> p, string verb = "Install")
        {
            var results = new Dictionary<string, SendResult>();
            void S(int pct, string text) { p?.Report(new Step(pct, text)); Log.Write($"{verb}: {text}"); }

            string dir = o.InstallDir.TrimEnd('\\');
            string exe = Path.Combine(dir, AppInfo.ExeName);

            S(3, "Preparing");
            Directory.CreateDirectory(dir);
            Directory.CreateDirectory(AppInfo.DataDir);

            S(8, "Stopping Koppel PC Monitor");
            Shell.StopService();
            // Ang tray / Control Panel ay hindi isinasara: papalitan ang exe sa ilalim nila
            // (rename-swap) at kusang magre-restart ang tray sa bagong version.
            foreach (var f in SafeFiles(dir, "*.old-*")) Shell.TryDelete(f);

            var legacy = File.Exists(AppInfo.LegacyConfigFile) || File.Exists(Path.Combine(dir, "itsm_agent.ps1"));
            if (legacy) S(14, "Replacing the previous PowerShell version");

            S(20, "Copying files");
            var self = AppInfo.ExePath;
            if (!SamePath(self, exe)) CopyWithRetry(self, exe);
            Unblock(exe);

            S(28, "Saving settings");
            var cfg = ConfigStore.Load();
            if (legacy) ConfigStore.MigrateLegacy(cfg);
            foreach (var t in o.Tokens) if (!cfg.Tokens.Contains(t)) cfg.Tokens.Add(t);

            // Itugma ang mga token sa bawat server na wala pang token; walang token = auto-enroll (1.3.19)
            Dictionary<string, object> payload = null;
            var targets = cfg.Servers.Where(s => s.Enabled).ToList();
            for (int n = 0; n < targets.Count; n++)
            {
                var s = targets[n];
                S(32 + 30 * n / Math.Max(1, targets.Count), $"Connecting to {s.Name}");
                if (!string.IsNullOrEmpty(s.Key))
                {
                    if (payload == null) { try { payload = Inventory.Payload(Inventory.Collect()); } catch { payload = new Dictionary<string, object>(); } }
                    results[s.Id] = Reporter.Send(s, payload); continue;
                }
                if (!string.IsNullOrEmpty(s.Token))
                {
                    var r = Reporter.Ping(s, s.Token);
                    if (r.State == "badtoken" && cfg.Tokens.Count > 0)
                    {
                        var t = Engine.MatchToken(s, cfg.Tokens.Where(x => x != s.Token), out var mr);
                        if (t != null) { s.Token = t; r = mr; }
                    }
                    results[s.Id] = r;
                }
                else if (cfg.Tokens.Count > 0)
                {
                    var t = Engine.MatchToken(s, cfg.Tokens, out var mr);
                    if (t != null) s.Token = t;
                    results[s.Id] = mr;
                }
                if (!Reporter.HasAuth(s))
                {
                    // 1.3.19: walang token -> kusang magparehistro (sariling key ng PC)
                    if (payload == null)
                    {
                        S(32 + 30 * n / Math.Max(1, targets.Count), "Reading this PC's details");
                        try { payload = Inventory.Payload(Inventory.Collect()); } catch { payload = new Dictionary<string, object>(); }
                    }
                    bool ch = false;
                    var er = Engine.TryEnroll(s, payload, ref ch);
                    results[s.Id] = er ?? new SendResult { State = "ok", Message = "Connected automatically" };
                }
                else if (!results.ContainsKey(s.Id)) results[s.Id] = new SendResult { State = "pending", Message = "Connecting…" };
            }
            ConfigStore.Save(cfg);
            if (legacy) RemoveLegacy(dir);

            string certAdded = null;
            var cert = Shell.CodeSignCert();
            if (o.TrustCert && cert != null && !Shell.IsTrusted(cert))
            {
                S(66, "Trusting IT Koppel Inc. software on this PC");
                try { Shell.Trust(cert); certAdded = cert.Thumbprint; }
                catch (Exception ex) { Log.Write("Certificate: " + ex.Message); }
            }

            S(72, "Registering the background service");
            Shell.RegisterService(exe);

            S(78, "Starting the background service");
            Shell.StartService();

            // Remote support: tingnan at buksan LAHAT ng kailangan (bawat install / update / repair).
            // Ang service ay paulit-ulit ding nagche-check kada 15 minuto.
            try
            {
                var c2 = ConfigStore.Load();
                c2.RdpOff = !o.EnableRdp; c2.SupportOff = !o.EnableSupport;
                if (o.EnableRdp) c2.RdpApplied = true;
                if (o.EnableSupport) { c2.SupportApplied = true; c2.SupportLevel = RemoteSupport.Level; }
                ConfigStore.Save(c2);
            }
            catch { }
            if (o.EnableRdp || o.EnableSupport)
            {
                S(81, "Opening everything IT needs for remote support");
                var msg = RemoteSupport.Ensure(o.EnableRdp, o.EnableSupport);
                Log.Write("Remote support: " + (msg == "" ? "everything is already open" : msg));
            }

            S(84, "Setting up the tray icon");
            Shell.SetTrayAutostart(o.TrayAtLogon, exe);
            try
            {
                Shell.Shortcut(TrayLink(dir), exe, "--tray", AppInfo.Name + " tray", dir);
                File.SetAttributes(TrayLink(dir), FileAttributes.Hidden);
                Shell.Shortcut(ControlLink(dir), exe, "--control", AppInfo.Name + " - Control Panel", dir);
                File.SetAttributes(ControlLink(dir), FileAttributes.Hidden);
            }
            catch (Exception ex) { Log.Write("Tray shortcut: " + ex.Message); }

            S(88, "Creating shortcuts");
            try
            {
                if (o.StartMenu) Shell.Shortcut(AppInfo.StartMenuShortcut, exe, "--control", AppInfo.Name + " - Control Panel", dir);
                else Shell.TryDelete(AppInfo.StartMenuShortcut);
                if (o.Desktop) Shell.Shortcut(AppInfo.DesktopShortcut, exe, "--control", AppInfo.Name + " - Control Panel", dir);
                else Shell.TryDelete(AppInfo.DesktopShortcut);
            }
            catch (Exception ex) { Log.Write("Shortcuts: " + ex.Message); }

            S(93, "Registering in Apps & features");
            RegisterApp(dir, exe, certAdded);
            RemoteConnect.Register(exe);     // koppel-rdp:// links (Connect RDP sa ITSM)

            S(97, "Sending the first report");
            for (int i = 0; i < 10 && !PipeClient.Send("reload", 1500); i++) Thread.Sleep(500);

            S(100, verb == "Install" ? "Installation complete" : verb + " complete");
            return results;
        }

        private static void CopyWithRetry(string src, string dst)
        {
            for (int i = 0; ; i++)
            {
                try { File.Copy(src, dst, true); return; }
                catch (Exception ex) when ((ex is IOException || ex is UnauthorizedAccessException) && i < 30)
                {
                    // Ginagamit pa (tray / Control Panel): ilipat ang luma sa tabi, saka kopyahin ang bago
                    if (i == 2 && File.Exists(dst))
                    {
                        try { File.Move(dst, dst + ".old-" + DateTime.Now.Ticks); continue; } catch { }
                    }
                    Thread.Sleep(500);
                }
            }
        }

        private static string[] SafeFiles(string dir, string pattern)
        {
            try { return Directory.Exists(dir) ? Directory.GetFiles(dir, pattern) : new string[0]; } catch { return new string[0]; }
        }

        private static void RegisterApp(string dir, string exe, string certAdded)
        {
            using (var k = Shell.LocalMachine.CreateSubKey(AppInfo.UninstallKey))
            {
                long kb = 0;
                try { kb = new DirectoryInfo(dir).GetFiles("*", SearchOption.AllDirectories).Sum(f => f.Length) / 1024; } catch { }
                var v = AppInfo.Version;
                k.SetValue("DisplayName", AppInfo.Name);
                k.SetValue("DisplayVersion", AppInfo.VersionText);
                k.SetValue("Publisher", AppInfo.Publisher);
                k.SetValue("Contact", $"{AppInfo.Developer} ({AppInfo.Publisher})");
                k.SetValue("Comments", $"Official PC monitoring agent of {AppInfo.Publisher}. Developer: {AppInfo.Developer}");
                k.SetValue("DisplayIcon", exe + ",0");
                k.SetValue("InstallLocation", dir);
                k.SetValue("UninstallString", $"\"{exe}\" --uninstall");
                k.SetValue("QuietUninstallString", $"\"{exe}\" --uninstall --quiet");
                k.SetValue("ModifyPath", $"\"{exe}\" --setup");
                k.SetValue("HelpLink", "https://115.88.1.63/Koppel-ITSM/ITSM/");
                k.SetValue("URLInfoAbout", "https://115.88.1.63/Koppel-ITSM/ITSM/");
                k.SetValue("InstallDate", DateTime.Now.ToString("yyyyMMdd"));
                k.SetValue("EstimatedSize", (int)Math.Max(1, kb), Microsoft.Win32.RegistryValueKind.DWord);
                k.SetValue("VersionMajor", v.Major, Microsoft.Win32.RegistryValueKind.DWord);
                k.SetValue("VersionMinor", v.Minor, Microsoft.Win32.RegistryValueKind.DWord);
                k.SetValue("NoModify", 0, Microsoft.Win32.RegistryValueKind.DWord);
                k.SetValue("NoRepair", 1, Microsoft.Win32.RegistryValueKind.DWord);
                if (certAdded != null) k.SetValue("KoppelCertThumbprint", certAdded);
            }
        }

        /// <summary>Tanggalin ang lumang PowerShell version (task + script + plain-text config).</summary>
        private static void RemoveLegacy(string dir)
        {
            Shell.Run(Shell.Sys("schtasks.exe"), $"/Delete /TN \"{AppInfo.LegacyTask}\" /F", 20000);
            foreach (var f in new[] { "itsm_agent.ps1", "Setup-KoppelAgent.ps1", "KoppelPCMonitor-Setup.exe", "Koppel.ico", "Koppel.png" })
                Shell.TryDelete(Path.Combine(dir, f));
            Shell.TryDelete(AppInfo.LegacyConfigFile);       // may plain-text token ito
            Log.Write("Removed the previous PowerShell version.");
        }

        // ============================================================== UNINSTALL
        public static void Uninstall(IProgress<Step> p, bool removeData)
        {
            void S(int pct, string text) { p?.Report(new Step(pct, text)); Log.Write("Uninstall: " + text); }
            var info = Detect();
            string dir = string.IsNullOrEmpty(info.Dir) ? AppInfo.DefaultInstallDir : info.Dir;

            S(5, "Stopping the background service");
            Shell.DeleteService();

            S(22, "Closing the tray icon");
            Shell.KillOtherInstances();

            S(36, "Removing shortcuts and auto-start");
            try { Shell.SetTrayAutostart(false, ""); } catch { }
            Shell.TryDelete(AppInfo.StartMenuShortcut);
            Shell.TryDelete(AppInfo.DesktopShortcut);

            string thumb = null;
            try { using (var k = Shell.LocalMachine.OpenSubKey(AppInfo.UninstallKey)) thumb = k?.GetValue("KoppelCertThumbprint") as string; } catch { }
            if (!string.IsNullOrEmpty(thumb)) { S(48, "Removing the IT Koppel Inc. certificate added by setup"); Shell.Untrust(thumb); }

            S(58, "Removing from Apps & features");
            try { Shell.LocalMachine.DeleteSubKeyTree(AppInfo.UninstallKey, false); } catch { }
            RemoteConnect.Unregister();
            RemoteSupport.RemoveFirewall();
            RemoveLegacy(dir);

            S(70, "Removing program files");
            if (IsInside(AppInfo.ExePath, dir)) DeleteLater(dir, true);
            else
            {
                for (int i = 0; i < 10 && Directory.Exists(dir); i++)
                {
                    try { Directory.Delete(dir, true); } catch { Thread.Sleep(500); }
                }
                if (Directory.Exists(dir)) DeleteLater(dir, true);
            }

            if (removeData)
            {
                // Huling hakbang at walang Log.Write pagkatapos (para hindi magawa ulit ang folder)
                S(90, "Removing saved tokens, settings and log");
                p?.Report(new Step(100, "Uninstalled"));
                try { if (Directory.Exists(AppInfo.DataDir)) Directory.Delete(AppInfo.DataDir, true); } catch { }
                return;
            }
            S(100, "Uninstalled");
        }

        [System.Runtime.InteropServices.DllImport("kernel32.dll", CharSet = System.Runtime.InteropServices.CharSet.Unicode, SetLastError = true)]
        private static extern bool MoveFileEx(string from, string to, int flags);
        [System.Runtime.InteropServices.DllImport("kernel32.dll", CharSet = System.Runtime.InteropServices.CharSet.Unicode, SetLastError = true)]
        private static extern bool DeleteFile(string path);

        /// <summary>Hindi mabura ngayon (ginagamit pa): ipabura sa Windows sa susunod na restart.</summary>
        public static void DeleteLater(string path, bool isDir)
        {
            const int DelayUntilReboot = 4;
            try
            {
                if (isDir && Directory.Exists(path))
                {
                    foreach (var f in Directory.GetFiles(path, "*", SearchOption.AllDirectories))
                    {
                        try { File.Delete(f); } catch { MoveFileEx(f, null, DelayUntilReboot); }
                    }
                    foreach (var d in Directory.GetDirectories(path, "*", SearchOption.AllDirectories).OrderByDescending(x => x.Length))
                    {
                        try { Directory.Delete(d); } catch { MoveFileEx(d, null, DelayUntilReboot); }
                    }
                    try { Directory.Delete(path); } catch { MoveFileEx(path, null, DelayUntilReboot); }
                }
                else if (File.Exists(path)) MoveFileEx(path, null, DelayUntilReboot);
            }
            catch { }
        }

        /// <summary>Tanggalin ang "galing sa internet" na marka (Zone.Identifier) ng kinopyang exe.</summary>
        private static void Unblock(string file)
        {
            try { DeleteFile(file + ":Zone.Identifier"); } catch { }
        }

        public static string ControlLink(string dir) => Path.Combine(dir, "KoppelPCMonitor Control Panel.lnk");
    }
}

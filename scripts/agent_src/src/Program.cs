// ============================================================================
//  KOPPEL PC MONITOR - PROGRAM
//  ANO ITO : Iisang exe, maraming mode:
//    (walang argumento)        Setup wizard  (o Control Panel kung naka-install
//                              na at ito mismo ang naka-install na kopya)
//    --setup                   Setup wizard / maintenance (Apps & features > Modify)
//    --control [page]          Control Panel (overview|servers|settings|activity|about)
//    --tray                    Tray icon (tumatakbo sa pag-login ng user)
//    --service                 Windows service (sc.exe ang tumatawag)
//    --uninstall [--quiet] [--keep-data]
//    --install --token T [--token T2] [--dir D] [--no-tray] [--no-rdp] [--no-support] [--quiet]   (GPO / silent)
//    --report                  Isang beses na pag-uulat (para sa troubleshooting)
//    --connect "koppel-rdp://..." Connect RDP mula sa ITSM (local admin + password,
//                              shadow kapag may naka-login na user)  (v1.3.5)
// ============================================================================
using System;
using System.Collections.Generic;
using System.IO;
using System.Linq;
using System.ServiceProcess;
using System.Windows.Forms;

namespace Koppel.PcMonitor
{
    internal sealed class Args
    {
        private readonly List<string> a;
        public Args(string[] args) { a = args.ToList(); }
        public bool Has(string flag) => a.Any(x => x.Equals(flag, StringComparison.OrdinalIgnoreCase));
        public string Value(string flag)
        {
            int i = a.FindIndex(x => x.Equals(flag, StringComparison.OrdinalIgnoreCase));
            return i >= 0 && i + 1 < a.Count && !a[i + 1].StartsWith("--") ? a[i + 1] : null;
        }
        public List<string> Values(string flag)
        {
            var r = new List<string>();
            for (int i = 0; i < a.Count - 1; i++)
                if (a[i].Equals(flag, StringComparison.OrdinalIgnoreCase) && !a[i + 1].StartsWith("--")) r.Add(a[i + 1]);
            return r;
        }
        public string Join(params string[] extra) =>
            string.Join(" ", a.Concat(extra).Select(x => x.Contains(" ") || x == "" ? "\"" + x + "\"" : x));
    }

    internal static class Program
    {
        [STAThread]
        private static int Main(string[] argv)
        {
            var args = new Args(argv);

            if (args.Has("--service"))
            {
                ServiceBase.Run(new AgentService());
                return 0;
            }

            Application.EnableVisualStyles();
            Application.SetCompatibleTextRenderingDefault(false);
            Application.SetUnhandledExceptionMode(UnhandledExceptionMode.CatchException);
            Application.ThreadException += (s, e) =>
            {
                Log.Write("UI error: " + e.Exception);
                MessageBox.Show(e.Exception.Message, AppInfo.Name, MessageBoxButtons.OK, MessageBoxIcon.Error);
            };

            try
            {
                if (args.Has("--connect")) return RemoteConnect.Run(args.Value("--connect"));
                if (args.Has("--ask-remote")) return RemoteAsk.Run(args.Value("--ask-remote"));
                if (args.Has("--click-yes")) return RemoteAsk.RunClickYes(args.Value("--click-yes"));
                if (args.Has("--tray")) return TrayApp.Run(args.Has("--restarted"));
                if (args.Has("--control"))
                {
                    // Para sa admin lang (local admin password sa UAC); ang user ay hindi makakapasok
                    if (!Shell.IsAdmin)
                    {
                        if (ControlPanelForm.ActivateExisting()) return 0;
                        Shell.RelaunchElevated(args.Join());
                        return 0;
                    }
                    return ControlPanelForm.Run(args.Value("--control"));
                }
                if (args.Has("--report")) return ReportOnce();
                if (args.Has("--uninstall")) return Uninstall(args);
                if (args.Has("--install")) return SilentInstall(args);

                var info = Installer.Detect();
                bool isInstalledCopy = info.Installed && Installer.SamePath(AppInfo.ExePath, info.Exe);
                if (isInstalledCopy && !args.Has("--setup")) return ControlPanelForm.Run(null);

                if (!Shell.IsAdmin)
                {
                    if (!Shell.RelaunchElevated(args.Join()))
                        MessageBox.Show("Administrator rights are needed to install or change Koppel PC Monitor.",
                            AppInfo.Name, MessageBoxButtons.OK, MessageBoxIcon.Information);
                    return 0;
                }
                Application.Run(new SetupForm(info, SetupStart.Auto, false, !args.Has("--no-fetch"), args.Has("--setup") ? "--setup" : ""));
                return 0;
            }
            catch (Exception ex)
            {
                Log.Write("Fatal: " + ex);
                if (!args.Has("--quiet")) MessageBox.Show(ex.Message, AppInfo.Name, MessageBoxButtons.OK, MessageBoxIcon.Error);
                return 1;
            }
        }

        // ------------------------------------------------------------- uninstall
        private static int Uninstall(Args args)
        {
            var info = Installer.Detect();
            bool quiet = args.Has("--quiet");

            // Hindi mabubura ang Program Files folder habang dito tumatakbo: kopyahin sa TEMP
            if (!args.Has("--from-temp") && Installer.IsInside(AppInfo.ExePath, info.Dir))
            {
                var tmp = Path.Combine(Path.GetTempPath(), "KoppelPCMonitor-uninstall-" + Guid.NewGuid().ToString("N").Substring(0, 8) + ".exe");
                File.Copy(AppInfo.ExePath, tmp, true);
                var next = args.Join("--from-temp");
                if (Shell.IsAdmin) System.Diagnostics.Process.Start(tmp, next);
                else if (!Shell.RelaunchElevated(next, tmp)) { File.Delete(tmp); return 1; }
                return 0;
            }
            if (!Shell.IsAdmin)
            {
                if (!Shell.RelaunchElevated(args.Join())) return 1;
                return 0;
            }

            if (quiet) Installer.Uninstall(null, !args.Has("--keep-data"));
            else Application.Run(new SetupForm(info, args.Has("--confirmed") ? SetupStart.UninstallNow : SetupStart.Uninstall, args.Has("--keep-data")));

            if (args.Has("--from-temp")) Installer.DeleteLater(AppInfo.ExePath, false);
            return 0;
        }

        // ------------------------------------------------------- silent install
        private static int SilentInstall(Args args)
        {
            if (!Shell.IsAdmin)
            {
                if (args.Has("--quiet")) return 5;
                return Shell.RelaunchElevated(args.Join()) ? 0 : 1;
            }
            var info = Installer.Detect();
            var wanted = args.Values("--token").SelectMany(ConfigStore.ParseTokens).Distinct().ToList();

            // GPO startup script: tumatakbo sa bawat boot - walang gagawin kung ayos na
            if (info.Installed && info.Version != null && info.Version >= new Version(AppInfo.Version.Major, AppInfo.Version.Minor, AppInfo.Version.Build)
                && Shell.ServiceState() != "Not installed" && args.Value("--dir") == null)
            {
                try
                {
                    var cur = ConfigStore.Load();
                    if (wanted.All(t => cur.Tokens.Contains(t))) return 0;
                }
                catch { }
            }
            var o = new InstallOptions
            {
                InstallDir = args.Value("--dir") ?? (info.Installed ? info.Dir : AppInfo.DefaultInstallDir),
                Tokens = wanted,
                TrayAtLogon = args.Has("--from-update") ? Shell.TrayAutostart : !args.Has("--no-tray"),
                StartMenu = args.Has("--from-update") ? File.Exists(AppInfo.StartMenuShortcut) : !args.Has("--no-shortcut"),
                Desktop = args.Has("--from-update") && File.Exists(AppInfo.DesktopShortcut),
                TrustCert = !args.Has("--no-cert"),
                // Update: isang beses lang (kung hindi pa nagagawa). --no-rdp = huwag galawin.
                // Update: panatilihin ang dating pinili; bago: bukas maliban kung --no-rdp / --no-support
                EnableRdp = args.Has("--from-update") ? !CfgRdpOff() : !args.Has("--no-rdp"),
                EnableSupport = args.Has("--from-update") ? !CfgSupportOff() : !args.Has("--no-rdp") && !args.Has("--no-support"),
            };
            try
            {
                Installer.Install(o, null, info.Installed ? "Update" : "Install");
                if (args.Has("--from-update")) Log.Write($"Updated to {AppInfo.VersionText}");
                if (!args.Has("--quiet"))
                    MessageBox.Show($"{AppInfo.Name} {AppInfo.VersionText} is installed.", AppInfo.Name, MessageBoxButtons.OK, MessageBoxIcon.Information);
                return 0;
            }
            catch (Exception ex)
            {
                Log.Write("Silent install failed: " + ex);
                if (!args.Has("--quiet")) MessageBox.Show(ex.Message, AppInfo.Name, MessageBoxButtons.OK, MessageBoxIcon.Error);
                return 1;
            }
        }

        private static int ReportOnce()
        {
            if (!Shell.IsAdmin) return Shell.RelaunchElevated("--report") ? 0 : 1;
            var cfg = ConfigStore.Load();
            Engine.RunCycle(cfg, true, DateTime.Now.AddMinutes(cfg.IntervalMinutes), "");
            return 0;
        }

        private static bool CfgRdpOff() { try { return ConfigStore.Exists && ConfigStore.Load().RdpOff; } catch { return false; } }
        private static bool CfgSupportOff() { try { return ConfigStore.Exists && ConfigStore.Load().SupportOff; } catch { return false; } }

        private static bool SupportDone()
        {
            try { return ConfigStore.Load().SupportLevel >= RemoteSupport.Level; } catch { return false; }
        }

        private static bool RdpDone()
        {
            try { return ConfigStore.Load().RdpApplied; } catch { return false; }
        }
    }
}

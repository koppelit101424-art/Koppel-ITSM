// ============================================================================
//  APP INFO
//  ANO ITO : Mga pangalan, path at naka-bake na server ng Koppel PC Monitor.
//            Isang lugar lang ito para madaling palitan (hal. bagong server).
// ============================================================================
using System;
using System.Diagnostics;
using System.IO;
using System.Reflection;

namespace Koppel.PcMonitor
{
    internal sealed class ServerDef
    {
        public readonly string Id, Name, Url;
        public ServerDef(string id, string name, string url) { Id = id; Name = name; Url = url; }
    }

    internal static class AppInfo
    {
        public const string Name        = "Koppel PC Monitor";
        public const string Publisher   = "IT Koppel Inc.";
        public const string Developer   = "Reynier Apurillo";
        public const string ServiceName = "KoppelPCMonitor";
        public const string ExeName     = "KoppelPCMonitor.exe";
        public const string RunValue    = "KoppelPCMonitor";
        public const string PipeName    = "KoppelPCMonitor.Control";
        public const string UninstallKey = @"SOFTWARE\Microsoft\Windows\CurrentVersion\Uninstall\KoppelPCMonitor";
        public const string AgentPath   = "/ITSM/pcinv_agent.php";
        public const string LegacyTask  = "KoppelITSM-PCMonitor";      // lumang PowerShell version

        // Naka-bake na mga server. Prod 1 at Prod 2 = iisang production database.
        public static readonly ServerDef[] Catalog =
        {
            new ServerDef("staging", "Staging",      "https://115.88.1.63/Koppel-ITSM-staging"),
            new ServerDef("prod1",   "Production 1", "https://115.88.1.63/Koppel-ITSM-1"),
            new ServerDef("prod2",   "Production 2", "https://115.88.1.63/Koppel-ITSM-2"),
        };

        public static Version Version => Assembly.GetExecutingAssembly().GetName().Version;
        public static string VersionText => $"{Version.Major}.{Version.Minor}.{Version.Build}";

        public static string ExePath
        {
            get
            {
                try { return Process.GetCurrentProcess().MainModule.FileName; }
                catch { return Assembly.GetExecutingAssembly().Location; }
            }
        }

        public static string DataDir => Path.Combine(
            Environment.GetFolderPath(Environment.SpecialFolder.CommonApplicationData), "KoppelITSM");
        public static string ConfigFile => Path.Combine(DataDir, "monitor.config.json");
        public static string StatusFile => Path.Combine(DataDir, "monitor.status.json");
        public static string LogFile    => Path.Combine(DataDir, "monitor.log");
        public static string LegacyConfigFile => Path.Combine(DataDir, "agent.config.json");

        public static string DefaultInstallDir => Path.Combine(
            Environment.GetFolderPath(Environment.SpecialFolder.ProgramFiles), "Koppel PC Monitor");

        public static string StartMenuShortcut => Path.Combine(
            Environment.GetFolderPath(Environment.SpecialFolder.CommonPrograms), Name + ".lnk");
        public static string DesktopShortcut => Path.Combine(
            Environment.GetFolderPath(Environment.SpecialFolder.CommonDesktopDirectory), Name + ".lnk");

        /// <summary>Buong URL ng endpoint mula sa base URL (o buong .php URL).</summary>
        public static string Endpoint(string url)
        {
            url = (url ?? "").Trim();
            if (url.EndsWith(".php", StringComparison.OrdinalIgnoreCase)) return url;
            return url.TrimEnd('/') + AgentPath;
        }

        /// <summary>Web address ng ITSM (para sa "Open ITSM").</summary>
        public static string WebUrl(string url)
        {
            url = (url ?? "").Trim();
            int i = url.IndexOf(AgentPath, StringComparison.OrdinalIgnoreCase);
            if (i > 0) url = url.Substring(0, i);
            return url.TrimEnd('/') + "/ITSM/";
        }
    }
}

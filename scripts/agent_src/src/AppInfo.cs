// ============================================================================
//  APP INFO
//  ANO ITO : Mga pangalan, path at naka-bake na server ng Koppel PC Monitor.
//            Isang lugar lang ito para madaling palitan (hal. bagong server).
// ============================================================================
using System;
using System.Linq;
using System.Diagnostics;
using System.IO;
using System.Reflection;

namespace Koppel.PcMonitor
{
    internal sealed class ServerDef
    {
        public readonly string Id, Name, Url;
        /// <summary>1.3.11: kapalit na address kapag hindi maabot ang Url (hal. PC na wala sa AD -> IP).</summary>
        public readonly string Alt;
        /// <summary>1.3.11: false = huwag gamitin (hal. lumang Production 2 entry). null = hindi binabago.</summary>
        public readonly bool? Enabled;
        public ServerDef(string id, string name, string url, string alt = "", bool? enabled = null) { Id = id; Name = name; Url = url; Alt = alt ?? ""; Enabled = enabled; }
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

        // Naka-bake na mga server.
        // 1.3.11: ang Production ay dumadaan sa /Koppel-ITSM (router: kung alin ang live sa
        // Production 1 / 2). AD name muna; IP kapag hindi ito makilala ng PC (wala sa AD).
        // Ang "prod2" ay naka-off na (iisang address na ang Production) - iniwan lang para
        // hindi mabura ang token na naka-save dito.
        public static readonly ServerDef[] Catalog =
        {
            new ServerDef("staging", "Staging",    "https://115.88.1.63/Koppel-ITSM-staging"),
            new ServerDef("prod1",   "Production", "https://itsm.koppel.local/Koppel-ITSM", "https://115.88.1.63/Koppel-ITSM"),
            new ServerDef("prod2",   "Production 2 (not used)", "https://115.88.1.63/Koppel-ITSM-2", "", false),
        };
        /// <summary>Mga server na ginagamit (hindi naka-off).</summary>
        public static ServerDef[] ActiveCatalog => Catalog.Where(d => d.Enabled != false).ToArray();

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

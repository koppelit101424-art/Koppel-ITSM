// ============================================================================
//  CONFIG
//  ANO ITO : Mga server, token at setting ng monitor.
//  DATA    : %ProgramData%\KoppelITSM\monitor.config.json
//              - SYSTEM + Administrators lang ang may access (ACL)
//              - ang mga token ay naka-encrypt pa (DPAPI, LocalMachine)
//  GAMIT   : var c = ConfigStore.Load();  ...  ConfigStore.Save(c);
//            (Load = decrypted ang token sa memory; Save = ini-encrypt ulit)
// ============================================================================
using System;
using System.Collections.Generic;
using System.IO;
using System.Linq;
using System.Security.AccessControl;
using System.Security.Cryptography;
using System.Security.Principal;
using System.Text;
using System.Web.Script.Serialization;

namespace Koppel.PcMonitor
{
    public sealed class ServerEntry
    {
        public string Id { get; set; }
        public string Name { get; set; }
        public string Url { get; set; }
        public string Token { get; set; } = "";
        /// <summary>1.3.19: sariling key ng PC na ito para sa server (galing sa auto-enroll; naka-DPAPI).</summary>
        public string Key { get; set; } = "";
        public bool Enabled { get; set; } = true;
        public bool Insecure { get; set; } = true;   // payagan ang self-signed HTTPS
        public bool BuiltIn { get; set; }
        public bool UrlCustom { get; set; }           // binago ng admin -> hindi papalitan ng server config
        /// <summary>1.3.11: kapalit na address (ginagamit kapag hindi maabot ang Url).</summary>
        public string Alt { get; set; } = "";
    }

    public sealed class MonitorConfig
    {
        public List<ServerEntry> Servers { get; set; } = new List<ServerEntry>();
        /// <summary>Lahat ng token na inilagay; dito kumukuha ang server na wala pang token.</summary>
        public List<string> Tokens { get; set; } = new List<string>();
        public int IntervalMinutes { get; set; } = 1;
        public bool Notify { get; set; } = true;
        public bool InsecureDefault { get; set; } = true;
        public string UpdateChannel { get; set; } = "production";   // production | staging
        /// <summary>Bersyon ng config file (para sa isang beses na pagbabago ng default).</summary>
        public int Schema { get; set; }
        /// <summary>Nabuksan na ng setup ang Remote Desktop (isang beses lang, kahit sa update).</summary>
        public bool RdpApplied { get; set; }
        /// <summary>Naihanda na ang remote control (shadow + UAC), 1.3.3. Isang beses lang.</summary>
        public bool SupportApplied { get; set; }
        /// <summary>Antas ng remote control na naihanda na (RemoteSupport.Level). 1.3.7: 2 = + AllowRemoteRPC.</summary>
        public int SupportLevel { get; set; }
        /// <summary>1.3.9: pinili ng IT na HUWAG buksan (--no-rdp / --no-support / setup toggle).
        /// Kapag false, kusang binubuksan at binabantayan ng service ang lahat ng kailangan.</summary>
        public bool RdpOff { get; set; }
        public bool SupportOff { get; set; }
    }

    internal static class ConfigStore
    {
        private static readonly byte[] Entropy = Encoding.UTF8.GetBytes("Koppel.PcMonitor.v1");
        private const string Prefix = "dpapi:";

        public static bool Exists => File.Exists(AppInfo.ConfigFile);

        public static MonitorConfig Load()
        {
            MonitorConfig c = null;
            try
            {
                if (File.Exists(AppInfo.ConfigFile))
                    c = new JavaScriptSerializer().Deserialize<MonitorConfig>(File.ReadAllText(AppInfo.ConfigFile, Encoding.UTF8));
            }
            catch (Exception ex) { Log.Write("Config: cannot read (" + ex.Message + ")"); }
            c = c ?? new MonitorConfig();
            c.Servers = c.Servers ?? new List<ServerEntry>();
            c.Tokens = (c.Tokens ?? new List<string>()).Select(Unprotect).Where(t => t != "").Distinct().ToList();
            foreach (var s in c.Servers) { s.Token = Unprotect(s.Token); s.Key = Unprotect(s.Key ?? ""); }
            if (c.IntervalMinutes < 1 || c.IntervalMinutes > 1440) c.IntervalMinutes = 1;
            // v1.3.2: 1 minuto na ang default. Ang dating default (5) lang ang pinapalitan, isang beses.
            if (c.Schema < 2) { if (c.IntervalMinutes == 5) c.IntervalMinutes = 1; c.Schema = 2; }
            EnsureCatalog(c);
            return c;
        }

        /// <summary>Siguraduhing nandiyan ang mga naka-bake na server (Staging / Prod 1 / Prod 2).</summary>
        public static void EnsureCatalog(MonitorConfig c)
        {
            foreach (var d in AppInfo.Catalog)
            {
                var s = c.Servers.FirstOrDefault(x => x.Id == d.Id);
                if (s == null) c.Servers.Add(new ServerEntry { Id = d.Id, Name = d.Name, Url = d.Url, Alt = d.Alt, BuiltIn = true, Insecure = true, Enabled = d.Enabled ?? true });
                else s.BuiltIn = true;
            }
            // Ayusin ang pagkakasunod: built-in muna ayon sa catalog, saka ang custom
            var order = AppInfo.Catalog.Select(x => x.Id).ToList();
            c.Servers = c.Servers
                .OrderBy(s => { int i = order.IndexOf(s.Id); return i < 0 ? 99 : i; })
                .ToList();
        }

        private static readonly object saveLock = new object();

        public static void Save(MonitorConfig c)
        {
            lock (saveLock) SaveCore(c);
        }

        private static void SaveCore(MonitorConfig c)
        {
            Directory.CreateDirectory(AppInfo.DataDir);
            var copy = new MonitorConfig
            {
                IntervalMinutes = c.IntervalMinutes,
                Notify = c.Notify,
                InsecureDefault = c.InsecureDefault,
                UpdateChannel = c.UpdateChannel == "staging" ? "staging" : "production",
                Schema = Math.Max(2, c.Schema),
                RdpApplied = c.RdpApplied,
                SupportApplied = c.SupportApplied,
                SupportLevel = c.SupportLevel,
                RdpOff = c.RdpOff,
                SupportOff = c.SupportOff,
                Tokens = c.Tokens.Where(t => !string.IsNullOrWhiteSpace(t)).Distinct().Select(Protect).ToList(),
                Servers = c.Servers.Select(s => new ServerEntry
                {
                    Id = s.Id, Name = s.Name, Url = s.Url, Enabled = s.Enabled,
                    Insecure = s.Insecure, BuiltIn = s.BuiltIn, UrlCustom = s.UrlCustom, Token = Protect(s.Token), Key = Protect(s.Key ?? ""), Alt = s.Alt ?? "",
                }).ToList(),
            };
            var json = new JavaScriptSerializer().Serialize(copy);
            var tmp = AppInfo.ConfigFile + ".tmp";
            File.WriteAllText(tmp, json, new UTF8Encoding(false));
            Lock(tmp);
            if (File.Exists(AppInfo.ConfigFile)) File.Replace(tmp, AppInfo.ConfigFile, null);
            else File.Move(tmp, AppInfo.ConfigFile);
            Lock(AppInfo.ConfigFile);
        }

        /// <summary>SYSTEM + Administrators lang (hindi mabasa ng ordinaryong user ang token).</summary>
        private static void Lock(string path)
        {
            try
            {
                var fs = new FileSecurity();
                fs.SetAccessRuleProtection(true, false);
                fs.AddAccessRule(new FileSystemAccessRule(new SecurityIdentifier(WellKnownSidType.LocalSystemSid, null), FileSystemRights.FullControl, AccessControlType.Allow));
                fs.AddAccessRule(new FileSystemAccessRule(new SecurityIdentifier(WellKnownSidType.BuiltinAdministratorsSid, null), FileSystemRights.FullControl, AccessControlType.Allow));
                File.SetAccessControl(path, fs);
            }
            catch (Exception ex) { Log.Write("Config: cannot set file permissions (" + ex.Message + ")"); }
        }

        public static string Protect(string token)
        {
            if (string.IsNullOrEmpty(token)) return "";
            var b = ProtectedData.Protect(Encoding.UTF8.GetBytes(token), Entropy, DataProtectionScope.LocalMachine);
            return Prefix + Convert.ToBase64String(b);
        }

        public static string Unprotect(string value)
        {
            if (string.IsNullOrEmpty(value)) return "";
            if (!value.StartsWith(Prefix, StringComparison.Ordinal)) return value.Trim();
            try
            {
                var b = ProtectedData.Unprotect(Convert.FromBase64String(value.Substring(Prefix.Length)), Entropy, DataProtectionScope.LocalMachine);
                return Encoding.UTF8.GetString(b);
            }
            catch { return ""; }
        }

        /// <summary>Ipinapakita lang ang huling 4 na character ng token.</summary>
        public static string Hint(string token) =>
            string.IsNullOrEmpty(token) ? "" : "••••••" + (token.Length > 4 ? token.Substring(token.Length - 4) : token);

        /// <summary>Hatiin ang na-paste na text sa mga token (isa bawat linya / espasyo / kuwit).</summary>
        public static List<string> ParseTokens(string text) =>
            (text ?? "").Split(new[] { '\r', '\n', ' ', '\t', ',', ';' }, StringSplitOptions.RemoveEmptyEntries)
                .Select(t => t.Trim()).Where(t => t.Length >= 16 && t.Length <= 64 && t.All(char.IsLetterOrDigit))
                .Distinct().ToList();

        /// <summary>Kunin ang server/token ng lumang PowerShell version (kung meron).</summary>
        public static void MigrateLegacy(MonitorConfig c)
        {
            try
            {
                if (!File.Exists(AppInfo.LegacyConfigFile)) return;
                var d = new JavaScriptSerializer().Deserialize<Dictionary<string, object>>(File.ReadAllText(AppInfo.LegacyConfigFile));
                string server = d.ContainsKey("server") ? Convert.ToString(d["server"]) : "";
                string token = d.ContainsKey("token") ? Convert.ToString(d["token"]) : "";
                if (token == "") return;
                if (!c.Tokens.Contains(token)) c.Tokens.Add(token);
                var match = c.Servers.FirstOrDefault(s => string.Equals(s.Url.TrimEnd('/'), server.TrimEnd('/'), StringComparison.OrdinalIgnoreCase));
                if (match != null && string.IsNullOrEmpty(match.Token)) match.Token = token;
                Log.Write("Imported the token from the previous PowerShell version.");
            }
            catch (Exception ex) { Log.Write("Legacy import skipped (" + ex.Message + ")"); }
        }
    }
}

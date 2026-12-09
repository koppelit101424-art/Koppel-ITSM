// ============================================================================
//  REMOTE DESKTOP
//  ANO ITO : Binubuksan ang Remote Desktop ng PC habang nagse-setup (para
//            makapag-RDP ang IT mula sa ITSM), at sinasabi ang estado nito
//            sa bawat ulat.
//  GAMIT   : RemoteDesktop.Enable()  - Installer (admin / SYSTEM)
//            RemoteDesktop.State()   - Inventory (on | off | policy_on |
//                                      policy_off | home)
//  TANDA   : - Network Level Authentication (NLA) ay laging naka-on.
//            - Firewall: "Remote Desktop" rule group sa Domain at Private
//              lang - HINDI sa Public (hal. laptop sa labas na Wi-Fi).
//            - Windows Home: walang Remote Desktop host -> "home".
//            - Kapag may GPO (Policies\...\Terminal Services), iyon ang
//              nasusunod; hindi ito binabago ng app.
// ============================================================================
using System;
using Microsoft.Win32;

namespace Koppel.PcMonitor
{
    internal static class RemoteDesktop
    {
        private const string TsKey = @"SYSTEM\CurrentControlSet\Control\Terminal Server";
        private const string RdpTcp = @"SYSTEM\CurrentControlSet\Control\Terminal Server\WinStations\RDP-Tcp";
        private const string PolicyKey = @"SOFTWARE\Policies\Microsoft\Windows NT\Terminal Services";
        // Resource name ng "Remote Desktop" firewall group (pareho sa lahat ng wika ng Windows)
        private const string FwGroup = "@FirewallAPI.dll,-28752";
        private const int FwDomain = 1, FwPrivate = 2;

        public static bool IsHome
        {
            get
            {
                try
                {
                    using (var k = Shell.LocalMachine.OpenSubKey(@"SOFTWARE\Microsoft\Windows NT\CurrentVersion"))
                        return Convert.ToString(k?.GetValue("EditionID") ?? "").StartsWith("Core", StringComparison.OrdinalIgnoreCase);
                }
                catch { return false; }
            }
        }

        /// <summary>Ang estadong talagang umiiral (GPO muna, saka ang setting ng PC).</summary>
        public static string State()
        {
            try
            {
                if (IsHome) return "home";
                using (var p = Shell.LocalMachine.OpenSubKey(PolicyKey))
                {
                    var pv = p?.GetValue("fDenyTSConnections");
                    if (pv is int pi) return pi == 0 ? "policy_on" : "policy_off";
                }
                using (var k = Shell.LocalMachine.OpenSubKey(TsKey))
                    return k?.GetValue("fDenyTSConnections") is int v && v == 0 ? "on" : "off";
            }
            catch { return ""; }
        }

        /// <summary>Buksan ang Remote Desktop. Ibinabalik ang mensahe para sa log.</summary>
        public static string Enable()
        {
            if (IsHome) return "Windows Home edition has no Remote Desktop host - skipped";
            var before = State();
            if (before == "policy_off") return "Remote Desktop is turned off by Group Policy - left as is";
            try
            {
                using (var k = Shell.LocalMachine.CreateSubKey(TsKey)) k.SetValue("fDenyTSConnections", 0, RegistryValueKind.DWord);
                using (var k = Shell.LocalMachine.CreateSubKey(RdpTcp)) k.SetValue("UserAuthentication", 1, RegistryValueKind.DWord);
            }
            catch (Exception ex) { return "Could not turn on Remote Desktop: " + ex.Message; }

            string fw;
            try
            {
                var t = Type.GetTypeFromProgID("HNetCfg.FwPolicy2", true);
                dynamic pol = Activator.CreateInstance(t);
                pol.EnableRuleGroup(FwDomain | FwPrivate, FwGroup, true);
                fw = "firewall opened for Domain and Private networks";
            }
            catch (Exception ex) { fw = "firewall rule not changed (" + ex.Message + ")"; }
            return (before == "on" || before == "policy_on" ? "Remote Desktop was already on; " : "Remote Desktop turned on (NLA required); ") + fw;
        }
    }
}

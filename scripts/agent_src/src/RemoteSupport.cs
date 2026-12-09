// ============================================================================
//  REMOTE SUPPORT  (v1.3.3)
//  ANO ITO : Inihahanda ang PC para sa "Remote control" ng ITSM: makikita at
//            makokontrol ng IT ang MISMONG session ng user (mstsc /shadow)
//            nang hindi nadi-disconnect ang user, at ang UAC ay laging
//            humihingi ng admin username + password na kayang i-type ng IT.
//  GAMIT   : RemoteSupport.Ensure(rdp, support) - Installer + service (kada 15 min):
//                                      tinitingnan lahat at inaayos ang kulang (1.3.9)
//            RemoteSupport.Apply()  - Installer (admin / SYSTEM)
//            RemoteSupport.State()  - Inventory (ready | partial | off | home)
//            RemoteSupport.ActiveSession(user) - session id para sa /shadow
//            RemoteSupport.LocalAdmins(user)   - (v1.3.4) mga LOCAL admin ng
//                                      PC na ito; ang una ang gagamitin ng ITSM
//                                      bilang username sa RDP / Remote control
//  BINABAGO:
//    - Policies\...\Terminal Services  Shadow = 1
//        (full control, MAY pahintulot ng user - lalabas ang "Allow?" sa kanya)
//        Mga value: 0 wala, 1 control + tanong, 2 control walang tanong,
//                   3 view + tanong, 4 view walang tanong.
//        (1.3.17: dati 2 ang inilalagay = walang tanong - mali; pagka-Allow ay 4 = view lang)
//    - Policies\System  PromptOnSecureDesktop = 0
//        (lumalabas ang UAC sa normal na desktop -> nakikita/natatype ng IT sa
//         shadow; sa secure desktop, itim lang ang nakikita ng IT)
//    - Policies\System  ConsentPromptBehaviorAdmin = 3, ConsentPromptBehaviorUser = 3
//        (laging username + password ang UAC, kahit admin ang user - kaya
//         local admin ng IT ang tina-type, hindi kailangan ang password ng user)
//    - Policies\System  LocalAccountTokenFilterPolicy = 1
//        (para gumana ang shadow gamit ang LOCAL admin account sa network)
//    - Terminal Server  AllowRemoteRPC = 1  (1.3.7)
//        (kailangan ng mstsc /shadow mula sa ibang PC; kung wala ito:
//         "The computer name is invalid")
//    - Firewall: "Koppel PC Monitor - Remote control (RPC)" TCP 445
//        (dito dumadaan ang RPC ng shadow). 1.3.8: lahat ng network type
//        (kasama ang Public - karaniwan sa WORKGROUP na PC) PERO ang puwede
//        lang kumonekta ay ang local subnet, private na address (10/172.16/
//        192.168) at ang /16 ng PC mismo (hal. 115.88.0.0/16) - hindi internet.
//  TANDA   : Ang firewall rule na "Remote Desktop - Shadow" ay kasama na sa
//            "Remote Desktop" group na binubuksan ng RemoteDesktop.Enable().
// ============================================================================
using System;
using System.Collections.Generic;
using System.Linq;
using System.Management;
using System.Runtime.InteropServices;
using System.Security.Principal;
using Microsoft.Win32;

namespace Koppel.PcMonitor
{
    internal static class RemoteSupport
    {
        private const string TsPolicy = @"SOFTWARE\Policies\Microsoft\Windows NT\Terminal Services";
        private const string UacKey = @"SOFTWARE\Microsoft\Windows\CurrentVersion\Policies\System";
        private const string TsKey = @"SYSTEM\CurrentControlSet\Control\Terminal Server";
        private const string CredUiKey = @"SOFTWARE\Microsoft\Windows\CurrentVersion\Policies\CredUI";

        private static bool? joined;
        /// <summary>Naka-join ba sa domain (AD)? Isang beses lang tinitingnan bawat takbo.</summary>
        public static bool IsDomainJoined
        {
            get
            {
                if (joined.HasValue) return joined.Value;
                bool j = false;
                try
                {
                    using (var s = new ManagementObjectSearcher("SELECT PartOfDomain FROM Win32_ComputerSystem"))
                        foreach (ManagementObject o in s.Get()) j = o["PartOfDomain"] is bool b && b;
                    joined = j;
                }
                catch { }
                return j;
            }
        }
        private const string FwRule = "Koppel PC Monitor - Remote control (RPC)";
        /// <summary>Itaas kapag may bagong setting -> muling ia-apply sa susunod na update.</summary>
        public const int Level = 3;   // 3 (1.3.8): firewall sa lahat ng network type, pang-opisina lang na address

        // ================================================================ CHECK + AYOS
        //  Bawat item: Ok() = tama na ba? ; Fix() = ayusin. Ginagamit ng Installer (install /
        //  update / repair) at ng service (kada 15 minuto) - kaya kusang bumabalik kapag
        //  may nagbago (hal. in-off ang Remote Desktop, binura ang firewall rule, update ng Windows).
        private sealed class Item
        {
            public string Name; public Func<bool> Ok; public Action Fix;
            public Item(string n, Func<bool> ok, Action fix) { Name = n; Ok = ok; Fix = fix; }
        }

        private static List<Item> Items(bool rdp, bool support)
        {
            var list = new List<Item>();
            if (RemoteDesktop.IsHome) return list;
            bool gpoOff = RemoteDesktop.State() == "policy_off";
            if ((rdp || support) && !gpoOff)
            {
                list.Add(new Item("Remote Desktop", () => { var st = RemoteDesktop.State(); return st == "on" || st == "policy_on"; },
                                  () => Log.Write("Remote Desktop: " + RemoteDesktop.Enable())));
                list.Add(new Item("Remote Desktop service", () => ServiceOk("TermService", 3), () => ServiceFix("TermService", 3)));
            }
            if (support && !gpoOff)
            {
                list.Add(new Item("Screen sharing (user must Allow)", () => Allowing || RegIs(TsPolicy, "Shadow", ShadowAsk), () => RegSet(TsPolicy, "Shadow", ShadowAsk)));
                list.Add(new Item("Remote session access (RPC)", () => RegIs(TsKey, "AllowRemoteRPC", 1), () => RegSet(TsKey, "AllowRemoteRPC", 1)));
                list.Add(new Item("Local admin over the network", () => RegIs(UacKey, "LocalAccountTokenFilterPolicy", 1), () => RegSet(UacKey, "LocalAccountTokenFilterPolicy", 1)));
                list.Add(new Item("Admin prompts visible to IT", () => RegIs(UacKey, "PromptOnSecureDesktop", 0), () => RegSet(UacKey, "PromptOnSecureDesktop", 0)));
                list.Add(new Item("Admin prompts ask for a password", () => RegIs(UacKey, "ConsentPromptBehaviorAdmin", 3) && RegIs(UacKey, "ConsentPromptBehaviorUser", 3),
                                  () => { RegSet(UacKey, "ConsentPromptBehaviorAdmin", 3); RegSet(UacKey, "ConsentPromptBehaviorUser", 3); }));
                // 1.3.15: PC na naka-AD -> blangkong username/password sa UAC (hindi listahan ng local admin),
                // para ma-type ng IT ang domain admin account niya (hal. KOPPEL\itadmin)
                if (IsDomainJoined)
                    list.Add(new Item("Admin prompts ask for a domain account", () => RegIs(CredUiKey, "EnumerateAdministrators", 0), () => RegSet(CredUiKey, "EnumerateAdministrators", 0)));
                list.Add(new Item("Server service (port 445)", () => ServiceOk("LanmanServer", 2), () => ServiceFix("LanmanServer", 2)));
                list.Add(new Item("Firewall (TCP 445 + 3389, office addresses)", FirewallOk, () => Log.Write("Firewall: " + OpenFirewall())));
            }
            return list;
        }

        /// <summary>
        /// Tingnan lahat at ayusin ang kulang. Ibinabalik ang buod para sa log
        /// ("" kapag ayos na ang lahat at walang binago).
        /// </summary>
        public static string Ensure(bool rdp, bool support)
        {
            if (RemoteDesktop.IsHome) return "";
            var fixedList = new List<string>(); var failed = new List<string>();
            foreach (var it in Items(rdp, support))
            {
                bool ok;
                try { ok = it.Ok(); } catch { ok = false; }
                if (ok) continue;
                try { it.Fix(); } catch (Exception ex) { Log.Write("Remote setup: " + it.Name + " - " + ex.Message); }
                bool now;
                try { now = it.Ok(); } catch { now = false; }
                (now ? fixedList : failed).Add(it.Name);
            }
            if (RemoteDesktop.State() == "policy_off") failed.Add("Remote Desktop is turned off by Group Policy");
            if (fixedList.Count == 0 && failed.Count == 0) return "";
            return (fixedList.Count > 0 ? "opened: " + string.Join(", ", fixedList) : "")
                 + (failed.Count > 0 ? (fixedList.Count > 0 ? "; " : "") + "could not open: " + string.Join(", ", failed) : "");
        }

        /// <summary>Para sa Installer: lahat ng hakbang, laging may mensahe.</summary>
        public static string Apply()
        {
            if (RemoteDesktop.IsHome) return "Windows Home edition has no Remote Desktop host - skipped";
            var r = Ensure(true, true);
            return r == "" ? "everything IT needs is already open" : r;
        }

        /// <summary>ready = lahat ayos; partial = may kulang; off = wala; home = Windows Home.</summary>
        public static string State()
        {
            try
            {
                if (RemoteDesktop.IsHome) return "home";
                var items = Items(true, true);
                if (items.Count == 0) return "partial";            // GPO ang nagpapasya
                int ok = items.Count(i => { try { return i.Ok(); } catch { return false; } });
                return ok == items.Count ? "ready" : ok == 0 ? "off" : "partial";
            }
            catch { return ""; }
        }

        // ================================================================ PAGKA-ALLOW SA KOPPEL POP-UP (1.3.12)
        //  Shadow = 2 (full control nang walang Windows Yes/No) nang ilang minuto lang, saka
        //  ibabalik sa 1 (may tanong). Si user na ang pumayag sa Koppel pop-up (may pangalan ng IT).
        private const int ShadowAsk = 1, ShadowNoAsk = 2;
        private static readonly object allowLock = new object();
        private static DateTime allowUntil = DateTime.MinValue;
        public static bool Allowing { get { lock (allowLock) return DateTime.Now < allowUntil; } }

        public static void AllowControl(int seconds)
        {
            lock (allowLock)
            {
                RegSet(TsPolicy, "Shadow", ShadowNoAsk);
                allowUntil = DateTime.Now.AddSeconds(seconds);
            }
            new System.Threading.Thread(() => { System.Threading.Thread.Sleep(seconds * 1000 + 1000); EndAllow(false); })
            { IsBackground = true, Name = "allow" }.Start();
        }

        /// <summary>
        /// Ibalik sa 1 (may tanong). force = pagka-start ng service: inaayos din ang naiwang
        /// 2 (lumang setting o naputol na Allow) at 4 (bug ng 1.3.12-1.3.16 = view lang).
        /// </summary>
        public static void EndAllow(bool force)
        {
            lock (allowLock)
            {
                if (!force && DateTime.Now < allowUntil) return;
                allowUntil = DateTime.MinValue;
                try
                {
                    if (RegIs(TsPolicy, "Shadow", ShadowNoAsk, 4)) RegSet(TsPolicy, "Shadow", ShadowAsk);
                }
                catch (Exception ex) { Log.Write("Remote request: cannot restore screen sharing setting (" + ex.Message + ")"); }
            }
        }

        // ---------------------------------------------------------------- mga helper
        private static bool RegIs(string key, string name, params int[] wanted)
        {
            using (var k = Shell.LocalMachine.OpenSubKey(key))
                return k?.GetValue(name) is int v && wanted.Contains(v);
        }
        private static void RegSet(string key, string name, int value)
        {
            using (var k = Shell.LocalMachine.CreateSubKey(key)) k.SetValue(name, value, RegistryValueKind.DWord);
        }

        /// <summary>Hindi disabled at tumatakbo (startType: 2 = Automatic, 3 = Manual).</summary>
        private static bool ServiceOk(string name, int startType)
        {
            using (var k = Shell.LocalMachine.OpenSubKey(@"SYSTEM\CurrentControlSet\Services\" + name))
            {
                if (k == null) return true;                          // wala sa edition na ito
                if (k.GetValue("Start") is int st && st == 4) return false;
                if (startType == 2 && k.GetValue("Start") is int st2 && st2 != 2) return false;
            }
            if (startType == 3) return true;                         // on-demand (hal. TermService)
            using (var sc = new System.ServiceProcess.ServiceController(name))
                return sc.Status == System.ServiceProcess.ServiceControllerStatus.Running;
        }
        private static void ServiceFix(string name, int startType)
        {
            using (var k = Shell.LocalMachine.OpenSubKey(@"SYSTEM\CurrentControlSet\Services\" + name, true))
                if (k != null && (!(k.GetValue("Start") is int st) || st == 4 || (startType == 2 && st != 2))) k.SetValue("Start", startType, RegistryValueKind.DWord);
            using (var sc = new System.ServiceProcess.ServiceController(name))
            {
                if (sc.Status == System.ServiceProcess.ServiceControllerStatus.Stopped && startType == 2)
                {
                    sc.Start();
                    sc.WaitForStatus(System.ServiceProcess.ServiceControllerStatus.Running, TimeSpan.FromSeconds(30));
                }
            }
        }

        private static bool FirewallOk()
        {
            dynamic pol = Activator.CreateInstance(Type.GetTypeFromProgID("HNetCfg.FwPolicy2", true));
            dynamic r;
            try { r = pol.Rules.Item(FwRule); } catch { return false; }
            string ports = Convert.ToString(r.LocalPorts) ?? "", addr = Convert.ToString(r.RemoteAddresses) ?? "";
            int prof = Convert.ToInt32(r.Profiles);
            return Convert.ToBoolean(r.Enabled) && Convert.ToInt32(r.Direction) == 1 && Convert.ToInt32(r.Action) == 1
                && (prof & 7) == 7 && ports.Contains("445") && ports.Contains("3389")
                && addr.IndexOf("LocalSubnet", StringComparison.OrdinalIgnoreCase) >= 0;
        }

        /// <summary>Uninstall: alisin ang firewall rule na idinagdag ng app.</summary>
        public static void RemoveFirewall()
        {
            try { dynamic pol = Activator.CreateInstance(Type.GetTypeFromProgID("HNetCfg.FwPolicy2", true)); pol.Rules.Remove(FwRule); } catch { }
        }

        /// <summary>Mga address na puwedeng kumonekta: local subnet + private ranges + /16 ng PC.</summary>
        private static string OfficeAddresses()
        {
            var list = new List<string> { "LocalSubnet", "10.0.0.0/255.0.0.0", "172.16.0.0/255.240.0.0", "192.168.0.0/255.255.0.0" };
            try
            {
                foreach (var ni in System.Net.NetworkInformation.NetworkInterface.GetAllNetworkInterfaces())
                {
                    if (ni.OperationalStatus != System.Net.NetworkInformation.OperationalStatus.Up) continue;
                    foreach (var ua in ni.GetIPProperties().UnicastAddresses)
                    {
                        if (ua.Address.AddressFamily != System.Net.Sockets.AddressFamily.InterNetwork) continue;
                        var b = ua.Address.GetAddressBytes();
                        if (b[0] == 127 || (b[0] == 169 && b[1] == 254)) continue;
                        var net = b[0] + "." + b[1] + ".0.0/255.255.0.0";
                        if (!list.Contains(net)) list.Add(net);
                    }
                }
            }
            catch { }
            return string.Join(",", list);
        }

        /// <summary>Shadow (RPC 445) + RDP (3389): lahat ng network type, pang-opisina lang na address.</summary>
        private static string OpenFirewall()
        {
            try
            {
                dynamic pol = Activator.CreateInstance(Type.GetTypeFromProgID("HNetCfg.FwPolicy2", true));
                try { pol.Rules.Remove(FwRule); } catch { }
                dynamic r = Activator.CreateInstance(Type.GetTypeFromProgID("HNetCfg.FWRule", true));
                r.Name = FwRule;
                r.Description = "Lets IT join the signed-in user's screen from Koppel ITSM (mstsc /shadow).";
                r.Protocol = 6;               // TCP
                r.LocalPorts = "445,3389";
                r.Direction = 1;              // inbound
                r.Action = 1;                 // allow
                r.Profiles = 0x7FFFFFFF;      // lahat (Domain, Private, Public)
                r.RemoteAddresses = OfficeAddresses();
                r.Grouping = "Koppel PC Monitor";
                r.Enabled = true;
                pol.Rules.Add(r);
                return "firewall opened for remote control (TCP 445 + 3389, office addresses only: " + r.RemoteAddresses + ")";
            }
            catch (Exception ex) { return "firewall rule not added (" + ex.Message + ")"; }
        }


        /// <summary>Session id ng naka-login na user (explorer.exe niya). -1 kung wala.</summary>
        public static int ActiveSession(string user)
        {
            int first = -1;
            try
            {
                using (var s = new ManagementObjectSearcher("SELECT Handle, SessionId FROM Win32_Process WHERE Name='explorer.exe'"))
                    foreach (ManagementObject p in s.Get())
                    {
                        int sid = Convert.ToInt32(p["SessionId"]);
                        if (sid <= 0) continue;
                        if (first < 0) first = sid;
                        if (string.IsNullOrEmpty(user)) break;
                        try
                        {
                            var o = p.InvokeMethod("GetOwner", null, null);
                            if (string.Equals(Convert.ToString(o?["User"]), user, StringComparison.OrdinalIgnoreCase)) return sid;
                        }
                        catch { }
                    }
            }
            catch { }
            return first;
        }
            // ------------------------------------------------------------ LOCAL ADMINS (v1.3.4)
        internal sealed class LocalAdmin
        {
            public string Name = "";
            public bool Enabled, Builtin, SignedIn;
        }

        /// <summary>1.3.15: domain account / group sa Administrators (hal. KOPPEL\Domain Admins).</summary>
        internal sealed class DomainAdmin
        {
            public string Name = "";
            public bool Group;
        }
        private static List<DomainAdmin> domainCache = new List<DomainAdmin>();
        /// <summary>Galing sa huling LocalAdmins() (parehong listahan ng Windows).</summary>
        public static List<DomainAdmin> DomainAdmins() => domainCache;

        [DllImport("netapi32.dll", CharSet = CharSet.Unicode)]
        private static extern int NetLocalGroupGetMembers(string server, string group, int level, out IntPtr buf, int prefmax, out int read, out int total, IntPtr resume);
        [DllImport("netapi32.dll")]
        private static extern int NetApiBufferFree(IntPtr buf);
        [StructLayout(LayoutKind.Sequential, CharSet = CharSet.Unicode)]
        private struct LOCALGROUP_MEMBERS_INFO_2 { public IntPtr Sid; public int SidUsage; public string DomainAndName; }

        private static List<LocalAdmin> adminCache;
        private static DateTime adminAt = DateTime.MinValue;

        /// <summary>
        /// Mga LOCAL account (hindi domain) na kasapi ng Administrators ng PC na ito.
        /// Naka-ayos: ang pinaka-angkop para sa IT ang una - naka-enable, hindi
        /// ang naka-login na user, dedicated na account bago ang built-in na Administrator.
        /// Naka-cache 15 minuto (bawat 1 minuto ang ulat).
        /// </summary>
        public static List<LocalAdmin> LocalAdmins(string signedInUser)
        {
            if (adminCache != null && (DateTime.UtcNow - adminAt).TotalMinutes < 15) return Mark(adminCache, signedInUser);
            var list = new List<LocalAdmin>();
            var dom = new List<DomainAdmin>();
            var host = Environment.MachineName;
            // Pangalan ng Administrators group (iba-iba depende sa wika ng Windows)
            var grp = new SecurityIdentifier(WellKnownSidType.BuiltinAdministratorsSid, null).Translate(typeof(NTAccount)).Value;
            grp = grp.Substring(grp.IndexOf('\\') + 1);

            // Naka-disable ba? (lokal na accounts lang)
            var disabled = new Dictionary<string, bool>(StringComparer.OrdinalIgnoreCase);
            try
            {
                using (var s = new ManagementObjectSearcher("SELECT Name, Disabled FROM Win32_UserAccount WHERE LocalAccount=TRUE"))
                    foreach (ManagementObject u in s.Get())
                        disabled[Convert.ToString(u["Name"])] = u["Disabled"] is bool b && b;
            }
            catch { }

            IntPtr buf = IntPtr.Zero;
            try
            {
                if (NetLocalGroupGetMembers(null, grp, 2, out buf, -1, out var read, out _, IntPtr.Zero) != 0) return list;
                int size = Marshal.SizeOf(typeof(LOCALGROUP_MEMBERS_INFO_2));
                for (int n = 0; n < read; n++)
                {
                    var m = (LOCALGROUP_MEMBERS_INFO_2) Marshal.PtrToStructure(new IntPtr(buf.ToInt64() + n * size), typeof(LOCALGROUP_MEMBERS_INFO_2));
                    if (string.IsNullOrEmpty(m.DomainAndName)) continue;
                    int cut = m.DomainAndName.IndexOf('\\');
                    if (cut < 0) continue;
                    var pre = m.DomainAndName.Substring(0, cut);
                    if (!string.Equals(pre, host, StringComparison.OrdinalIgnoreCase))
                    {
                        // Domain account (1 = user) o group (2) - hal. KOPPEL\Domain Admins
                        if ((m.SidUsage == 1 || m.SidUsage == 2) && !pre.Equals("NT AUTHORITY", StringComparison.OrdinalIgnoreCase) && !pre.Equals("BUILTIN", StringComparison.OrdinalIgnoreCase))
                            dom.Add(new DomainAdmin { Name = m.DomainAndName, Group = m.SidUsage == 2 });
                        continue;
                    }
                    if (m.SidUsage != 1) continue;   // 1 = user (hindi group)
                    var name = m.DomainAndName.Substring(cut + 1);
                    string sid = "";
                    try { sid = new SecurityIdentifier(m.Sid).Value; } catch { }
                    list.Add(new LocalAdmin
                    {
                        Name = name,
                        Enabled = !(disabled.TryGetValue(name, out var dis) && dis),
                        Builtin = sid.EndsWith("-500"),
                    });
                }
            }
            catch (Exception ex) { Log.Write("Inventory: local admins failed (" + ex.Message + ")"); }
            finally { if (buf != IntPtr.Zero) NetApiBufferFree(buf); }

            adminCache = list; adminAt = DateTime.UtcNow;
            domainCache = dom.OrderBy(d => d.Group ? 0 : 1).ThenBy(d => d.Name, StringComparer.OrdinalIgnoreCase).ToList();
            return Mark(list, signedInUser);
        }

        private static List<LocalAdmin> Mark(List<LocalAdmin> list, string signedInUser)
        {
            // Ang naka-login na user (kahit admin siya) ay HINDI ang gagamitin ng IT
            var me = signedInUser ?? "";
            int cut = me.IndexOf('\\');
            bool localUser = cut < 0 || string.Equals(me.Substring(0, cut), Environment.MachineName, StringComparison.OrdinalIgnoreCase);
            var bare = cut < 0 ? me : me.Substring(cut + 1);
            foreach (var a in list) a.SignedIn = localUser && bare != "" && string.Equals(a.Name, bare, StringComparison.OrdinalIgnoreCase);
            return list.OrderBy(a => a.Enabled ? 0 : 1).ThenBy(a => a.SignedIn ? 1 : 0).ThenBy(a => a.Builtin ? 1 : 0).ThenBy(a => a.Name, StringComparer.OrdinalIgnoreCase).ToList();
        }
    }
}

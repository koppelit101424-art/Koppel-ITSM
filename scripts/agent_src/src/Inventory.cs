// ============================================================================
//  INVENTORY
//  ANO ITO : Kinokolekta ang info ng PC (WMI + network). Pareho ang fields sa
//            lumang PowerShell agent, kaya walang kailangang baguhin sa ITSM.
//            Gumagana sa AD-joined at workgroup na PC. WALANG password dito.
//            v1.3.2: GPU (pangalan, VRAM, usage), temperatura kung kaya ng PC
//            (storage = SMART/reliability, GPU = nvidia-smi, board = ACPI),
//            USB / flash drive, at estado ng Remote Desktop.
//            Walang kernel driver (hal. WinRing0) - kaya walang RAM temperature
//            at kadalasan walang totoong CPU temperature.
// ============================================================================
using System;
using System.Collections.Generic;
using System.Diagnostics;
using System.Text.RegularExpressions;
using System.Linq;
using System.Management;
using System.Net.NetworkInformation;
using System.Net.Sockets;

namespace Koppel.PcMonitor
{
    internal sealed class PcInfo
    {
        public string Hostname = "", User = "", Domain = "", Ip = "", Mac = "", Os = "", Cpu = "",
                      Ram = "", Disk = "", Serial = "", Model = "", Manufacturer = "", DType = "pc";
        public bool PartOfDomain;
        // Resources (v1.3)
        public int? CpuPct, RamTotalMb, RamUsedMb, InternetMs;
        public bool? Internet;
        public List<DiskInfo> Disks = new List<DiskInfo>();
        // v1.3.2
        public int? GpuPct, BoardTemp;
        public List<GpuInfo> Gpus = new List<GpuInfo>();
        public string Rdp = "";
        // v1.3.3: remote control
        public string Support = "";
        public int Session = -1;
        // v1.3.4: local admins ng PC (para sa username ng RDP / Remote control)
        public List<RemoteSupport.LocalAdmin> Admins = new List<RemoteSupport.LocalAdmin>();
        public List<RemoteSupport.DomainAdmin> DomainAdmins = new List<RemoteSupport.DomainAdmin>();
    }

    internal sealed class GpuInfo
    {
        public string Name = "", Driver = "";
        public long VramMb;
        public int? Temp, Pct;
    }

    internal sealed class DiskInfo
    {
        public string Drive = "", Label = "", Fs = "", Media = "", Bus = "", Model = "", Health = "";
        public double Size, Free, Avail;      // bytes
        public bool Removable;                // USB / flash drive / SD card
        public int? Temp, TempMax, Wear;      // °C, °C, % na nagamit na ng SSD
    }

    internal sealed class DiskMeta
    {
        public string Media = "", Bus = "", Model = "", Health = "";
        public int? Temp, TempMax, Wear;
    }

    internal static class Inventory
    {
        public static PcInfo Collect()
        {
            var i = new PcInfo { Hostname = Environment.MachineName };

            foreach (var cs in Query("SELECT UserName, Domain, PartOfDomain, Workgroup, Model, Manufacturer, TotalPhysicalMemory FROM Win32_ComputerSystem"))
            {
                i.User = Str(cs["UserName"]);
                i.PartOfDomain = cs["PartOfDomain"] is bool b && b;
                i.Domain = i.PartOfDomain ? Str(cs["Domain"]) : (Str(cs["Workgroup"]) is var wg && wg != "" ? wg + " (workgroup)" : "WORKGROUP (workgroup)");
                i.Model = Str(cs["Model"]);
                i.Manufacturer = Str(cs["Manufacturer"]);
                if (ulong.TryParse(Str(cs["TotalPhysicalMemory"]), out var mem)) i.Ram = Math.Round(mem / 1073741824.0) + " GB";
            }

            // Naka-RDP / fast user switching: walang UserName -> may-ari ng explorer.exe
            if (i.User == "") i.User = ExplorerOwner();
            if (i.User.Contains("\\")) i.User = i.User.Substring(i.User.IndexOf('\\') + 1);

            foreach (var os in Query("SELECT Caption, Version, ProductType FROM Win32_OperatingSystem"))
            {
                i.Os = (Str(os["Caption"]).Replace("Microsoft ", "") + " " + Str(os["Version"])).Trim();
                if (Str(os["ProductType"]) == "3") i.DType = "server";
            }
            foreach (var bio in Query("SELECT SerialNumber FROM Win32_BIOS")) i.Serial = Str(bio["SerialNumber"]);
            foreach (var cpu in Query("SELECT Name FROM Win32_Processor")) { i.Cpu = Str(cpu["Name"]); break; }

            ulong disk = 0;
            foreach (var d in Query("SELECT Size, MediaType, InterfaceType FROM Win32_DiskDrive"))
            {
                var media = Str(d["MediaType"]);
                if (Str(d["InterfaceType"]) == "USB" || media.IndexOf("Removable", StringComparison.OrdinalIgnoreCase) >= 0) continue;
                if (ulong.TryParse(Str(d["Size"]), out var sz)) disk += sz;
            }
            if (disk > 0) i.Disk = Math.Round(disk / 1073741824.0) + " GB";

            if (i.DType != "server")
            {
                int[] laptop = { 8, 9, 10, 11, 12, 14, 18, 21, 30, 31, 32 };
                foreach (var e in Query("SELECT ChassisTypes FROM Win32_SystemEnclosure"))
                    if (e["ChassisTypes"] is ushort[] types && types.Any(t => laptop.Contains(t))) i.DType = "laptop";
            }

            Network(i);
            Resources(i);
            // Bago (1.3.2): kahit pumalya ang isa, tuloy pa rin ang ulat
            try { Graphics(i); } catch (Exception ex) { Log.Write("Inventory: GPU info failed (" + ex.Message + ")"); }
            try { i.BoardTemp = BoardTemp(); } catch { }
            i.Rdp = RemoteDesktop.State();
            i.Support = RemoteSupport.State();
            try { i.Session = RemoteSupport.ActiveSession(i.User); } catch { }
            try { i.Admins = RemoteSupport.LocalAdmins(i.User); i.DomainAdmins = RemoteSupport.DomainAdmins(); } catch (Exception ex) { Log.Write("Inventory: local admins failed (" + ex.Message + ")"); }
            Connectivity(i);
            return i;
        }

        // CPU / RAM / mga drive (C:, D:, ...)
        private static void Resources(PcInfo i)
        {
            var loads = Query("SELECT LoadPercentage FROM Win32_Processor")
                .Select(c => int.TryParse(Str(c["LoadPercentage"]), out var v) ? v : -1).Where(v => v >= 0).ToList();
            if (loads.Count > 0) i.CpuPct = (int)Math.Round(loads.Average());

            foreach (var os in Query("SELECT TotalVisibleMemorySize, FreePhysicalMemory FROM Win32_OperatingSystem"))
            {
                if (ulong.TryParse(Str(os["TotalVisibleMemorySize"]), out var tot) && ulong.TryParse(Str(os["FreePhysicalMemory"]), out var free) && tot > 0)
                {
                    i.RamTotalMb = (int)(tot / 1024);
                    i.RamUsedMb = (int)((tot - Math.Min(free, tot)) / 1024);
                }
            }

            // Lokal na drive (3) at removable / flash drive (2); hindi network / CD
            var logical = Query("SELECT DeviceID, VolumeName, FileSystem, Size, FreeSpace, DriveType FROM Win32_LogicalDisk WHERE DriveType = 2 OR DriveType = 3");
            var letters = logical.Select(d => Str(d["DeviceID"])).Where(x => x.Length > 0).Select(x => char.ToUpperInvariant(x[0]));
            var media = DriveMedia(letters);
            foreach (var d in logical)
            {
                if (!double.TryParse(Str(d["Size"]), out var size) || size <= 0) continue;   // card reader na walang laman
                double.TryParse(Str(d["FreeSpace"]), out var free);
                var k = new DiskInfo { Drive = Str(d["DeviceID"]), Label = Str(d["VolumeName"]), Fs = Str(d["FileSystem"]), Size = size, Free = free, Avail = free };
                try { k.Avail = new System.IO.DriveInfo(k.Drive).AvailableFreeSpace; } catch { }
                if (k.Drive.Length > 0 && media.TryGetValue(char.ToUpperInvariant(k.Drive[0]), out var m))
                { k.Media = m.Media; k.Bus = m.Bus; k.Model = m.Model; k.Health = m.Health; k.Temp = m.Temp; k.TempMax = m.TempMax; k.Wear = m.Wear; }
                k.Removable = Str(d["DriveType"]) == "2" || k.Bus == "USB" || k.Bus == "SD";
                i.Disks.Add(k);
            }
        }

        /// <summary>
        /// Drive letter -> SSD / HDD, bus (NVMe, SATA, USB...), model, health, temperatura, wear.
        /// MSFT_Partition (DriveLetter, DiskNumber) -> MSFT_PhysicalDisk (DeviceId = disk number)
        /// -> MSFT_StorageReliabilityCounter (SMART). Naka-cache nang 10 minuto (mabagal ang SMART);
        /// binabasa ulit agad kapag may bagong drive letter (hal. kasasaksak na flash drive).
        /// </summary>
        private static Dictionary<char, DiskMeta> mediaCache;
        private static DateTime mediaAt = DateTime.MinValue;

        private static Dictionary<char, DiskMeta> DriveMedia(IEnumerable<char> letters)
        {
            if (mediaCache != null && (DateTime.Now - mediaAt).TotalMinutes < 10 && letters.All(mediaCache.ContainsKey)) return mediaCache;
            var map = new Dictionary<char, DiskMeta>();
            try
            {
                var scope = new ManagementScope(@"\\.\root\Microsoft\Windows\Storage");
                var disks = new Dictionary<string, DiskMeta>();
                using (var s = new ManagementObjectSearcher(scope, new ObjectQuery("SELECT ObjectId, DeviceId, MediaType, BusType, FriendlyName, HealthStatus FROM MSFT_PhysicalDisk"), Opts()))
                    foreach (ManagementObject d in s.Get())
                    {
                        int mt = int.TryParse(Str(d["MediaType"]), out var a) ? a : 0;
                        int bt = int.TryParse(Str(d["BusType"]), out var b) ? b : 0;
                        int hs = int.TryParse(Str(d["HealthStatus"]), out var h) ? h : -1;
                        var m = new DiskMeta
                        {
                            Bus = bt == 17 ? "NVMe" : bt == 11 ? "SATA" : bt == 7 ? "USB" : bt == 8 ? "RAID" : bt == 10 ? "SAS" : bt == 3 ? "ATA" : bt == 12 ? "SD" : "",
                            Media = mt == 4 ? "SSD" : mt == 3 ? "HDD" : mt == 5 ? "SCM" : bt == 17 ? "SSD" : "",
                            Model = Str(d["FriendlyName"]),
                            Health = hs == 0 ? "Healthy" : hs == 1 ? "Warning" : hs == 2 ? "Unhealthy" : "",
                        };
                        try
                        {
                            foreach (ManagementObject rc in d.GetRelated("MSFT_StorageReliabilityCounter"))
                            {
                                m.Temp = Range(rc["Temperature"], 1, 120);
                                m.TempMax = Range(rc["TemperatureMax"], 1, 150);
                                m.Wear = Range(rc["Wear"], 0, 100);
                                if (m.Wear == 0 && m.Media != "SSD") m.Wear = null;
                                break;
                            }
                        }
                        catch { }   // hindi lahat ng disk (USB) may SMART
                        disks[Str(d["DeviceId"])] = m;
                    }
                using (var s = new ManagementObjectSearcher(scope, new ObjectQuery("SELECT DriveLetter, DiskNumber FROM MSFT_Partition"), Opts()))
                    foreach (var p in s.Get())
                    {
                        var dl = p["DriveLetter"];
                        if (dl == null) continue;
                        char c = Convert.ToChar(dl);
                        if (c == '\0' || !char.IsLetter(c)) continue;
                        if (disks.TryGetValue(Str(p["DiskNumber"]), out var info)) map[char.ToUpperInvariant(c)] = info;
                    }
            }
            catch (Exception ex) { Log.Write("Inventory: disk type unknown (" + ex.Message + ")"); }
            // Ilagay din ang mga letter na walang nakita, para hindi magbasa ulit bawat ulat
            foreach (var l in letters) if (!map.ContainsKey(l)) map[l] = new DiskMeta();
            mediaCache = map; mediaAt = DateTime.Now;
            return map;
        }

        private static int? Range(object o, int min, int max) =>
            int.TryParse(Str(o), out var v) && v >= min && v <= max ? v : (int?)null;

        // ------------------------------------------------------------ GPU
        private static List<GpuInfo> gpuCache;
        private static DateTime gpuAt = DateTime.MinValue;

        private static void Graphics(PcInfo i)
        {
            // Pangalan / VRAM / driver: hindi nagbabago -> cache 15 minuto
            if (gpuCache == null || (DateTime.Now - gpuAt).TotalMinutes >= 15)
            {
                var list = new List<GpuInfo>();
                var vram = VramByName();
                foreach (var v in Query("SELECT Name, AdapterRAM, DriverVersion, PNPDeviceID FROM Win32_VideoController"))
                {
                    var pnp = Str(v["PNPDeviceID"]);
                    if (!pnp.StartsWith("PCI\\", StringComparison.OrdinalIgnoreCase)) continue;   // hal. Microsoft Basic / Remote Display
                    var g = new GpuInfo { Name = Str(v["Name"]), Driver = Str(v["DriverVersion"]) };
                    if (vram.TryGetValue(g.Name, out var bytes) && bytes > 0) g.VramMb = bytes / 1048576;
                    else if (long.TryParse(Str(v["AdapterRAM"]), out var ar) && ar > 0) g.VramMb = ar / 1048576;   // hanggang 4 GB lang
                    if (g.Name != "" && list.Count < 6) list.Add(g);
                }
                gpuCache = list; gpuAt = DateTime.Now;
            }
            i.Gpus = gpuCache.Select(g => new GpuInfo { Name = g.Name, Driver = g.Driver, VramMb = g.VramMb }).ToList();
            i.GpuPct = GpuUsage();
            NvidiaSmi(i.Gpus);
        }

        /// <summary>Totoong VRAM mula sa registry (ang AdapterRAM ng WMI ay hanggang 4 GB lang).</summary>
        private static Dictionary<string, long> VramByName()
        {
            var map = new Dictionary<string, long>(StringComparer.OrdinalIgnoreCase);
            try
            {
                using (var cls = Shell.LocalMachine.OpenSubKey(@"SYSTEM\CurrentControlSet\Control\Class\{4d36e968-e325-11ce-bfc1-08002be10318}"))
                {
                    if (cls == null) return map;
                    foreach (var sub in cls.GetSubKeyNames())
                    {
                        if (!Regex.IsMatch(sub, @"^\d{4}$")) continue;
                        try
                        {
                            using (var k = cls.OpenSubKey(sub))
                            {
                                var name = Convert.ToString(k?.GetValue("DriverDesc") ?? "");
                                if (name == "") continue;
                                long bytes = 0;
                                var q = k.GetValue("HardwareInformation.qwMemorySize");
                                if (q is long ql) bytes = ql;
                                else if (q is byte[] qb && qb.Length >= 8) bytes = BitConverter.ToInt64(qb, 0);
                                if (bytes <= 0)
                                {
                                    var m = k.GetValue("HardwareInformation.MemorySize");
                                    if (m is int mi) bytes = (uint)mi;
                                    else if (m is byte[] mb && mb.Length >= 4) bytes = BitConverter.ToUInt32(mb, 0);
                                }
                                if (bytes > 0 && (!map.ContainsKey(name) || map[name] < bytes)) map[name] = bytes;
                            }
                        }
                        catch { }
                    }
                }
            }
            catch { }
            return map;
        }

        /// <summary>
        /// GPU usage gaya ng Task Manager: "GPU Engine" counters, sum kada engine
        /// (luid + phys + eng), saka ang pinakamataas na engine. Dalawang sample, 1 segundo.
        /// </summary>
        private static int? GpuUsage()
        {
            try
            {
                if (!PerformanceCounterCategory.Exists("GPU Engine")) return null;
                // Dalawang buong snapshot (isang basa bawat isa) - mura kahit libo-libo ang instance
                var cat = new PerformanceCounterCategory("GPU Engine");
                var a = cat.ReadCategory()["Utilization Percentage"];
                System.Threading.Thread.Sleep(1000);
                var b = cat.ReadCategory()["Utilization Percentage"];
                if (a == null || b == null) return null;
                var rx = new Regex(@"luid_(0x[0-9a-f]+_0x[0-9a-f]+)_phys_(\d+)_eng_(\d+)", RegexOptions.IgnoreCase);
                var sums = new Dictionary<string, double>();
                foreach (InstanceData s1 in b.Values)
                {
                    var m = rx.Match(s1.InstanceName);
                    if (!m.Success || !a.Contains(s1.InstanceName)) continue;   // bagong process: walang naunang sample
                    double v;
                    try { v = CounterSample.Calculate(a[s1.InstanceName].Sample, s1.Sample); } catch { continue; }
                    var key = m.Groups[1].Value + "/" + m.Groups[2].Value + "/" + m.Groups[3].Value;
                    sums[key] = (sums.TryGetValue(key, out var t) ? t : 0) + v;
                }
                if (sums.Count == 0) return 0;
                return (int)Math.Round(Math.Max(0, Math.Min(100, sums.Values.Max())));
            }
            catch (Exception ex) { Log.Write("Inventory: GPU usage unavailable (" + ex.Message + ")"); return null; }
        }

        /// <summary>NVIDIA lang: temperatura at usage galing sa nvidia-smi (kasama ng driver).</summary>
        private static void NvidiaSmi(List<GpuInfo> gpus)
        {
            if (!gpus.Any(g => g.Name.IndexOf("NVIDIA", StringComparison.OrdinalIgnoreCase) >= 0)) return;
            var exe = new[]
            {
                Environment.ExpandEnvironmentVariables(@"%SystemRoot%\System32\nvidia-smi.exe"),
                Environment.ExpandEnvironmentVariables(@"%ProgramFiles%\NVIDIA Corporation\NVSMI\nvidia-smi.exe"),
            }.FirstOrDefault(System.IO.File.Exists);
            if (exe == null) return;
            var (code, output) = Shell.Run(exe, "--query-gpu=name,temperature.gpu,utilization.gpu --format=csv,noheader,nounits", 8000);
            if (code != 0 || string.IsNullOrEmpty(output)) return;
            foreach (var line in output.Split(new[] { '\r', '\n' }, StringSplitOptions.RemoveEmptyEntries))
            {
                var f = line.Split(',').Select(x => x.Trim()).ToArray();
                if (f.Length < 3) continue;
                var g = gpus.FirstOrDefault(x => x.Temp == null && x.Name.IndexOf(f[0], StringComparison.OrdinalIgnoreCase) >= 0)
                        ?? gpus.FirstOrDefault(x => x.Temp == null && x.Name.IndexOf("NVIDIA", StringComparison.OrdinalIgnoreCase) >= 0);
                if (g == null) continue;
                g.Temp = Range(f[1], 1, 130);
                g.Pct = Range(f[2], 0, 100);
            }
        }

        /// <summary>
        /// ACPI thermal zone (board / chipset area). Hindi palaging CPU, at maraming desktop
        /// ang walang ganito. Ang totoong CPU temperature ay nangangailangan ng kernel driver.
        /// </summary>
        private static int? boardCache;
        private static DateTime boardAt = DateTime.MinValue;

        private static int? BoardTemp()
        {
            if ((DateTime.Now - boardAt).TotalMinutes < 5) return boardCache;
            boardAt = DateTime.Now;
            boardCache = ReadBoardTemp();
            return boardCache;
        }

        private static int? ReadBoardTemp()
        {
            double best = 0;
            foreach (var z in Query("SELECT HighPrecisionTemperature, Temperature FROM Win32_PerfFormattedData_Counters_ThermalZoneInformation"))
            {
                double c = double.TryParse(Str(z["HighPrecisionTemperature"]), out var hp) && hp > 0 ? hp / 10.0 - 273.15
                         : double.TryParse(Str(z["Temperature"]), out var t) && t > 0 ? t - 273.15 : 0;
                if (c > 5 && c < 120) best = Math.Max(best, c);
            }
            return best > 0 ? (int)Math.Round(best) : (int?)null;
        }

        // May internet ba? Pareho sa ginagamit ng Windows (msftconnecttest), may sukat ng bilis.
        private static void Connectivity(PcInfo i)
        {
            var tests = new[]
            {
                ("http://www.msftconnecttest.com/connecttest.txt", "Microsoft Connect Test"),
                ("http://connectivitycheck.gstatic.com/generate_204", null),
            };
            foreach (var (url, expect) in tests)
            {
                var sw = System.Diagnostics.Stopwatch.StartNew();
                try
                {
                    var req = (System.Net.HttpWebRequest)System.Net.WebRequest.Create(url);
                    req.Timeout = 6000; req.ReadWriteTimeout = 6000; req.AllowAutoRedirect = false;
                    req.UserAgent = "KoppelPCMonitor/" + AppInfo.VersionText;
                    using (var resp = (System.Net.HttpWebResponse)req.GetResponse())
                    using (var sr = new System.IO.StreamReader(resp.GetResponseStream()))
                    {
                        var body = sr.ReadToEnd();
                        bool ok = expect == null ? (int)resp.StatusCode == 204 : body.Trim() == expect;
                        if (ok) { i.Internet = true; i.InternetMs = (int)sw.ElapsedMilliseconds; return; }
                    }
                }
                catch { }
            }
            i.Internet = false;
        }

        public static Dictionary<string, object> Payload(PcInfo i) => new Dictionary<string, object>
        {
            ["hostname"] = i.Hostname, ["mac"] = i.Mac, ["ip"] = i.Ip, ["os"] = i.Os,
            ["user"] = i.User, ["domain"] = i.Domain, ["cpu"] = i.Cpu, ["ram"] = i.Ram,
            ["disk"] = i.Disk, ["serial"] = i.Serial, ["model"] = i.Model,
            ["manufacturer"] = i.Manufacturer, ["dtype"] = i.DType, ["agent_ver"] = AppInfo.VersionText,
            ["cpu_pct"] = i.CpuPct, ["ram_total_mb"] = i.RamTotalMb, ["ram_used_mb"] = i.RamUsedMb,
            ["disks"] = i.Disks.Select(k => new Dictionary<string, object>
            {
                ["drive"] = k.Drive, ["label"] = k.Label, ["fs"] = k.Fs, ["size"] = k.Size, ["free"] = k.Free, ["avail"] = k.Avail,
                ["media"] = k.Media, ["bus"] = k.Bus, ["model"] = k.Model, ["removable"] = k.Removable,
                ["health"] = k.Health, ["temp"] = k.Temp, ["temp_max"] = k.TempMax, ["wear"] = k.Wear,
            }).ToList(),
            ["internet"] = i.Internet, ["internet_ms"] = i.InternetMs,
            ["gpu_pct"] = i.GpuPct, ["board_temp"] = i.BoardTemp, ["rdp"] = i.Rdp,
            ["support"] = i.Support, ["session_id"] = i.Session,
            ["local_admins"] = i.Admins.Select(a => new Dictionary<string, object>
            {
                ["name"] = a.Name, ["enabled"] = a.Enabled, ["builtin"] = a.Builtin, ["signed_in"] = a.SignedIn,
            }).ToList(),
            ["domain_admins"] = i.DomainAdmins.Select(a => new Dictionary<string, object> { ["name"] = a.Name, ["group"] = a.Group }).ToList(),
            ["gpus"] = i.Gpus.Select(g => new Dictionary<string, object>
            {
                ["name"] = g.Name, ["driver"] = g.Driver, ["vram_mb"] = g.VramMb, ["temp"] = g.Temp, ["pct"] = g.Pct,
            }).ToList(),
        };

        // Ang adapter na may IPv4 gateway at naka-Up = ang talagang ginagamit
        private static void Network(PcInfo i)
        {
            try
            {
                NetworkInterface pick = null;
                foreach (var n in NetworkInterface.GetAllNetworkInterfaces())
                {
                    if (n.OperationalStatus != OperationalStatus.Up) continue;
                    if (n.NetworkInterfaceType == NetworkInterfaceType.Loopback || n.NetworkInterfaceType == NetworkInterfaceType.Tunnel) continue;
                    var p = n.GetIPProperties();
                    bool gw = p.GatewayAddresses.Any(g => g.Address.AddressFamily == AddressFamily.InterNetwork && !g.Address.ToString().StartsWith("0."));
                    bool v4 = p.UnicastAddresses.Any(a => a.Address.AddressFamily == AddressFamily.InterNetwork);
                    if (gw && v4) { pick = n; break; }
                    if (pick == null && v4) pick = n;
                }
                if (pick == null) return;
                var mac = pick.GetPhysicalAddress().GetAddressBytes();
                i.Mac = string.Join(":", mac.Select(x => x.ToString("X2")));
                var ip = pick.GetIPProperties().UnicastAddresses.FirstOrDefault(a => a.Address.AddressFamily == AddressFamily.InterNetwork);
                if (ip != null) i.Ip = ip.Address.ToString();
            }
            catch (Exception ex) { Log.Write("Inventory: network info failed (" + ex.Message + ")"); }
        }

        private static string ExplorerOwner()
        {
            try
            {
                foreach (ManagementObject p in Query("SELECT Handle FROM Win32_Process WHERE Name='explorer.exe'"))
                {
                    var o = p.InvokeMethod("GetOwner", null, null);
                    var user = Str(o?["User"]);
                    if (user != "") return user;
                }
            }
            catch { }
            return "";
        }

        private static IEnumerable<ManagementBaseObject> Query(string wql)
        {
            var list = new List<ManagementBaseObject>();
            try
            {
                using (var s = new ManagementObjectSearcher(new ManagementScope(@"\\.\root\cimv2"), new ObjectQuery(wql), Opts()))
                    foreach (var o in s.Get()) list.Add(o);
            }
            catch (Exception ex) { Log.Write("Inventory: " + wql.Split(' ').Last() + " failed (" + ex.Message + ")"); }
            return list;
        }

        // Para hindi maipit ang ulat (bawat 1 minuto) sa mabagal na WMI
        private static EnumerationOptions Opts() => new EnumerationOptions { Timeout = TimeSpan.FromSeconds(20), ReturnImmediately = true, Rewindable = false };

        private static string Str(object o) => (o == null ? "" : Convert.ToString(o)).Trim();
    }
}

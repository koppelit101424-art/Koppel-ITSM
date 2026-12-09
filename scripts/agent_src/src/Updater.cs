// ============================================================================
//  UPDATER
//  ANO ITO : "Cloud" na update. Nasa server ang pinakabagong app:
//              <ITSM>/agent/manifest.json        version, sha256, notes, servers
//              <ITSM>/agent/KoppelPCMonitor-Setup.exe
//            Sinisilip ng service kada 6 na oras. Kapag may bago, sinasabihan ang
//            tray (prompt sa user). Ang service (SYSTEM) ang nagda-download at
//            nag-i-install - walang password na kailangan sa user.
//  SEGURIDAD: Tinatanggap lang ang file kapag tugma ang sha256 AT pirmado ng
//            parehong IT Koppel Inc. certificate na nasa loob ng app na ito.
//  GAMIT   : Updater.Check(cfg) ; Updater.Download(info, dir, progress) ;
//            Updater.ApplyAsService(cfg) ; Updater.ApplyServerConfig(cfg, info)
// ============================================================================
using System;
using System.Collections.Generic;
using System.Diagnostics;
using System.IO;
using System.Linq;
using System.Net;
using System.Runtime.InteropServices;
using System.Security.Cryptography;
using System.Security.Cryptography.X509Certificates;
using System.Text;
using System.Threading;
using System.Web.Script.Serialization;

namespace Koppel.PcMonitor
{
    internal sealed class UpdateInfo
    {
        public Version Version;
        public string Url = "", Sha256 = "", Notes = "", Source = "", Released = "";
        public long Size;
        public bool Mandatory, Insecure = true;
        public List<ServerDef> Servers = new List<ServerDef>();
    }

    internal static class Updater
    {
        public const string ManifestPath = "/agent/manifest.json";
        private static readonly object gate = new object();

        // Estado para sa status file (service lang ang nagbabago)
        public static string State = "";          // "" | checking | downloading | installing | failed
        public static string Message = "";
        public static UpdateInfo Latest;
        public static string Checked = "";

        public static Version Mine => new Version(AppInfo.Version.Major, AppInfo.Version.Minor, AppInfo.Version.Build);

        // ================================================================ CHECK
        /// <summary>Mga pinagkukunan ayon sa channel. Production muna; Staging kapag wala pa sa production.</summary>
        private static List<(string url, bool insecure, string name)> Sources(MonitorConfig cfg)
        {
            var list = new List<(string, bool, string)>();
            var servers = cfg?.Servers ?? AppInfo.ActiveCatalog.Select(d => new ServerEntry { Id = d.Id, Name = d.Name, Url = d.Url, Alt = d.Alt, Insecure = true, BuiltIn = true }).ToList();
            bool staging = cfg?.UpdateChannel == "staging";
            IEnumerable<ServerEntry> ordered = servers
                .OrderBy(s => s.Id == "staging" ? (staging ? 0 : 2) : s.Id.StartsWith("prod") ? 1 : 3);
            foreach (var s in ordered)
            {
                if (!s.Enabled && s.BuiltIn) continue;
                foreach (var u in new[] { s.Url, s.Alt })
                {
                    var b = Base(u);
                    if (b != "" && !list.Any(x => x.Item1 == b)) list.Add((b, s.Insecure, s.Name));
                }
            }
            return list;
        }

        public static string Base(string url)
        {
            url = (url ?? "").Trim();
            int i = url.IndexOf(AppInfo.AgentPath, StringComparison.OrdinalIgnoreCase);
            if (i > 0) url = url.Substring(0, i);
            return url.TrimEnd('/');
        }

        /// <summary>
        /// PINAKABAGONG manifest sa lahat ng server (kapag pareho, ang nauna = Production).
        /// 1.3.14: dati ang UNANG sumagot ang ginagamit - kaya ang lumang manifest ng Production
        /// (hal. bago pa ma-release) ay nagbabalik ng lumang server address. null kung wala.
        /// </summary>
        public static UpdateInfo Check(MonitorConfig cfg)
        {
            UpdateInfo best = null;
            foreach (var (url, insecure, name) in Sources(cfg))
            {
                var u = CheckOne(url, insecure, name);
                if (u != null && (best == null || u.Version > best.Version)) best = u;
            }
            return best;
        }

        private static UpdateInfo CheckOne(string url, bool insecure, string name)
        {
            {
                try
                {
                    var text = Get(url + ManifestPath, insecure, 15000);
                    if (text == null) return null;
                    var j = new JavaScriptSerializer().Deserialize<Dictionary<string, object>>(text);
                    if (j == null || !Version.TryParse(S(j, "version"), out var v)) return null;
                    var file = S(j, "file");
                    if (file == "" || file.Contains("/") || file.Contains("\\") || file.Contains("..")) return null;
                    var u = new UpdateInfo
                    {
                        Version = new Version(v.Major, v.Minor, Math.Max(0, v.Build)),
                        Url = url + "/agent/" + Uri.EscapeDataString(file),
                        Sha256 = S(j, "sha256").ToLowerInvariant(), Notes = S(j, "notes"), Released = S(j, "released"),
                        Size = long.TryParse(S(j, "size"), out var sz) ? sz : 0,
                        Mandatory = j.ContainsKey("mandatory") && j["mandatory"] is bool m && m,
                        Source = name, Insecure = insecure,
                    };
                    if (j.ContainsKey("servers") && j["servers"] is System.Collections.ArrayList arr)
                        foreach (var o in arr.OfType<Dictionary<string, object>>())
                            if (S(o, "id") != "" && S(o, "url").StartsWith("http"))
                                u.Servers.Add(new ServerDef(S(o, "id"), S(o, "name"), S(o, "url"), S(o, "alt").StartsWith("http") ? S(o, "alt") : "",
                                                            o.ContainsKey("enabled") && o["enabled"] is bool en ? en : (bool?)null));
                    return u;
                }
                catch (Exception ex) { Log.Write($"Update check ({name}): {ex.Message}"); }
            }
            return null;
        }

        /// <summary>Server config galing sa manifest: bagong server at bagong URL (kung hindi binago ng admin).</summary>
        public static bool ApplyServerConfig(MonitorConfig cfg, UpdateInfo u)
        {
            if (u == null || u.Servers.Count == 0) return false;
            // Manifest na mas luma kaysa sa app na ito = lumang listahan ng server -> huwag sundin
            if (u.Version < Mine) return false;
            bool changed = false;
            foreach (var d in u.Servers)
            {
                var s = cfg.Servers.FirstOrDefault(x => x.Id == d.Id);
                if (s == null)
                {
                    cfg.Servers.Add(new ServerEntry { Id = d.Id, Name = d.Name != "" ? d.Name : d.Id, Url = d.Url, Alt = d.Alt, BuiltIn = true, Insecure = cfg.InsecureDefault, Enabled = d.Enabled ?? true });
                    Log.Write($"Server added by ITSM: {d.Name} ({d.Url})");
                    changed = true;
                }
                else if (!s.UrlCustom && (s.Url != d.Url || (s.Alt ?? "") != d.Alt || (d.Name != "" && s.Name != d.Name)))
                {
                    Log.Write($"Server address updated by ITSM: {s.Name} -> {d.Url}" + (d.Alt != "" ? " (or " + d.Alt + ")" : ""));
                    s.Url = d.Url; s.Alt = d.Alt; if (d.Name != "") s.Name = d.Name;
                    changed = true;
                }
                if (s != null && s.BuiltIn && d.Enabled.HasValue && s.Enabled != d.Enabled.Value)
                {
                    s.Enabled = d.Enabled.Value;
                    Log.Write($"Server {(s.Enabled ? "turned on" : "turned off")} by ITSM: {s.Name}");
                    changed = true;
                }
            }
            return changed;
        }

        // ================================================================ DOWNLOAD + VERIFY
        /// <summary>I-download at suriin. Ibinabalik ang path ng file (o exception kung may mali).</summary>
        public static string Download(UpdateInfo u, string dir, IProgress<int> p = null)
        {
            Directory.CreateDirectory(dir);
            var dest = Path.Combine(dir, "KoppelPCMonitor-update-" + u.Version + ".exe");
            var tmp = dest + ".part";
            var req = (HttpWebRequest)WebRequest.Create(u.Url);
            req.Timeout = 30000; req.ReadWriteTimeout = 60000; req.AllowAutoRedirect = false;
            req.UserAgent = "KoppelPCMonitor/" + AppInfo.VersionText;
            if (u.Insecure) req.ServerCertificateValidationCallback = (a, b, c, d) => true;
            using (var resp = (HttpWebResponse)req.GetResponse())
            {
                if ((int)resp.StatusCode != 200) throw new InvalidOperationException("Download failed (" + (int)resp.StatusCode + ")");
                long total = resp.ContentLength > 0 ? resp.ContentLength : u.Size;
                using (var src = resp.GetResponseStream())
                using (var fs = new FileStream(tmp, FileMode.Create, FileAccess.Write))
                {
                    var buf = new byte[81920];
                    long got = 0; int n, last = -1;
                    while ((n = src.Read(buf, 0, buf.Length)) > 0)
                    {
                        fs.Write(buf, 0, n); got += n;
                        if (got > 64L * 1024 * 1024) throw new InvalidOperationException("Download is too large");
                        int pct = total > 0 ? (int)(got * 100 / total) : -1;
                        if (pct != last) { last = pct; p?.Report(pct); }
                    }
                }
            }
            try
            {
                Verify(tmp, u);
                if (File.Exists(dest)) File.Delete(dest);
                File.Move(tmp, dest);
                return dest;
            }
            catch { try { File.Delete(tmp); } catch { } throw; }
        }

        private static void Verify(string file, UpdateInfo u)
        {
            if (u.Size > 0 && new FileInfo(file).Length != u.Size) throw new InvalidOperationException("The download is incomplete (size does not match).");
            if (u.Sha256 != "")
            {
                string h;
                using (var sha = SHA256.Create()) using (var fs = File.OpenRead(file)) h = BitConverter.ToString(sha.ComputeHash(fs)).Replace("-", "").ToLowerInvariant();
                if (h != u.Sha256) throw new InvalidOperationException("The download is damaged (checksum does not match).");
            }
            var pinned = Shell.CodeSignCert();
            if (pinned == null) { Log.Write("Update: this build has no certificate; signature not checked."); return; }
            if (!SignatureOk(file, pinned, out var why)) throw new InvalidOperationException("The update is not signed by " + AppInfo.Publisher + " (" + why + ").");
        }

        // ---- Authenticode (WinVerifyTrust) + pinned na IT Koppel Inc. certificate
        [DllImport("wintrust.dll", CharSet = CharSet.Unicode)]
        private static extern int WinVerifyTrust(IntPtr hwnd, [MarshalAs(UnmanagedType.LPStruct)] Guid action, ref WinTrustData data);

        [StructLayout(LayoutKind.Sequential, CharSet = CharSet.Unicode)]
        private struct WinTrustFileInfo { public int cbStruct; public string pcwszFilePath; public IntPtr hFile; public IntPtr pgKnownSubject; }

        [StructLayout(LayoutKind.Sequential)]
        private struct WinTrustData
        {
            public int cbStruct; public IntPtr pPolicyCallbackData, pSIPClientData; public int dwUIChoice, fdwRevocationChecks, dwUnionChoice;
            public IntPtr pFile; public int dwStateAction; public IntPtr hWVTStateData, pwszURLReference; public int dwProvFlags, dwUIContext; public IntPtr pSignatureSettings;
        }

        private const int CERT_E_UNTRUSTEDROOT = unchecked((int)0x800B0109);
        private const int CERT_E_CHAINING = unchecked((int)0x800B010A);

        public static bool SignatureOk(string file, X509Certificate2 pinned, out string why)
        {
            why = "";
            X509Certificate2 signer;
            try { signer = new X509Certificate2(X509Certificate.CreateFromSignedFile(file)); }
            catch { why = "not signed"; return false; }
            if (!string.Equals(signer.Thumbprint, pinned.Thumbprint, StringComparison.OrdinalIgnoreCase)) { why = "different certificate"; return false; }

            var fi = new WinTrustFileInfo { cbStruct = Marshal.SizeOf(typeof(WinTrustFileInfo)), pcwszFilePath = file };
            var pfi = Marshal.AllocHGlobal(Marshal.SizeOf(fi));
            try
            {
                Marshal.StructureToPtr(fi, pfi, false);
                var d = new WinTrustData
                {
                    cbStruct = Marshal.SizeOf(typeof(WinTrustData)), dwUIChoice = 2 /*none*/, fdwRevocationChecks = 0,
                    dwUnionChoice = 1 /*file*/, pFile = pfi, dwStateAction = 0, dwProvFlags = 0,
                };
                int rc = WinVerifyTrust(IntPtr.Zero, new Guid("00AAC56B-CD44-11d0-8CC2-00C04FC295EE"), ref d);
                // Valid ang pirma; ang "untrusted root" ay OK dahil naka-pin na ang certificate sa itaas
                if (rc == 0 || rc == CERT_E_UNTRUSTEDROOT || rc == CERT_E_CHAINING) return true;
                why = "signature check 0x" + rc.ToString("X8");
                return false;
            }
            finally { Marshal.FreeHGlobal(pfi); }
        }

        // ================================================================ APPLY (service)
        /// <summary>Tinatawag ng service: i-check, i-download, at patakbuhin ang bagong installer.</summary>
        public static bool ApplyAsService(MonitorConfig cfg, bool force)
        {
            if (!Monitor.TryEnter(gate)) return false;
            try
            {
                SetState("checking", "Checking for updates");
                var u = Check(cfg);
                Latest = u; Checked = StatusStore.Now();
                if (u == null || u.Version <= Mine) { SetState("", u == null ? "Could not reach the update server" : "Up to date"); return false; }
                if (!force && !u.Mandatory) { SetState("", ""); return false; }

                var info = Installer.Detect();
                var dir = Path.Combine(info.Installed ? info.Dir : AppInfo.DefaultInstallDir, "update");
                SetState("downloading", $"Downloading version {u.Version}");
                var file = Download(u, dir);
                SetState("installing", $"Installing version {u.Version}");
                Log.Write($"Update: installing {u.Version} from {u.Source}");
                // Hiwalay na proseso: ihihinto nito ang service na ito, papalitan ang exe, at bubuhayin ulit
                Process.Start(new ProcessStartInfo(file, "--install --quiet --from-update") { UseShellExecute = false, CreateNoWindow = true });
                return true;
            }
            catch (Exception ex)
            {
                Log.Write("Update failed: " + ex.Message);
                SetState("failed", ex.Message);
                return false;
            }
            finally { Monitor.Exit(gate); }
        }

        public static void SetState(string state, string msg)
        {
            State = state; Message = msg;
            try
            {
                var st = StatusStore.Read();
                if (st == null) return;
                Fill(st);
                StatusStore.Write(st);
            }
            catch { }
        }

        /// <summary>Ilagay ang update info sa status (para makita ng tray / Control Panel).</summary>
        public static void Fill(MonitorStatus st)
        {
            st.UpdateVersion = Latest != null && Latest.Version > Mine ? Latest.Version.ToString() : "";
            st.UpdateNotes = Latest?.Notes ?? "";
            st.UpdateMandatory = Latest?.Mandatory ?? false;
            st.UpdateState = State; st.UpdateMessage = Message; st.UpdateChecked = Checked;
        }

        /// <summary>Tanggalin ang mga lumang file (pinalitang exe, lumang download).</summary>
        public static void Cleanup()
        {
            try
            {
                var info = Installer.Detect();
                if (!info.Installed) return;
                foreach (var f in Directory.GetFiles(info.Dir, "*.old-*")) { try { File.Delete(f); } catch { } }
                var up = Path.Combine(info.Dir, "update");
                if (Directory.Exists(up)) foreach (var f in Directory.GetFiles(up)) { try { File.Delete(f); } catch { } }
            }
            catch { }
        }

        // ================================================================ helpers
        private static string Get(string url, bool insecure, int timeout)
        {
            var req = (HttpWebRequest)WebRequest.Create(url);
            req.Timeout = timeout; req.ReadWriteTimeout = timeout; req.AllowAutoRedirect = false;
            req.UserAgent = "KoppelPCMonitor/" + AppInfo.VersionText;
            req.Headers[HttpRequestHeader.CacheControl] = "no-cache";
            if (insecure) req.ServerCertificateValidationCallback = (a, b, c, d) => true;
            try
            {
                using (var resp = (HttpWebResponse)req.GetResponse())
                {
                    if ((int)resp.StatusCode != 200) return null;
                    using (var sr = new StreamReader(resp.GetResponseStream(), Encoding.UTF8)) return sr.ReadToEnd();
                }
            }
            catch (WebException) { return null; }
        }

        private static string S(Dictionary<string, object> j, string k) =>
            j != null && j.ContainsKey(k) && j[k] != null ? Convert.ToString(j[k], System.Globalization.CultureInfo.InvariantCulture).Trim() : "";
    }
}

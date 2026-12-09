// ============================================================================
//  SHELL
//  ANO ITO : Mga helper sa Windows: admin / runas, service (sc.exe), shortcut,
//            registry (Apps & features, auto-start ng tray), certificate store.
// ============================================================================
using System;
using System.ComponentModel;
using System.Diagnostics;
using System.IO;
using System.Linq;
using System.Runtime.InteropServices;
using System.Security.Cryptography.X509Certificates;
using System.Security.Principal;
using System.ServiceProcess;
using Microsoft.Win32;

namespace Koppel.PcMonitor
{
    internal static class Shell
    {
        // ------------------------------------------------------------- admin
        public static bool IsAdmin
        {
            get
            {
                try { return new WindowsPrincipal(WindowsIdentity.GetCurrent()).IsInRole(WindowsBuiltInRole.Administrator); }
                catch { return false; }
            }
        }

        /// <summary>Patakbuhin ulit ang sarili bilang admin (UAC). false kung kinansela.</summary>
        public static bool RelaunchElevated(string args, string exe = null)
        {
            try
            {
                Process.Start(new ProcessStartInfo(exe ?? AppInfo.ExePath, args) { UseShellExecute = true, Verb = "runas" });
                return true;
            }
            catch (Win32Exception) { return false; }
        }

        /// <summary>Simulan bilang ordinaryong user (hindi elevated) gamit ang shortcut + explorer.</summary>
        public static void StartUnelevated(string lnk)
        {
            try { Process.Start(new ProcessStartInfo("explorer.exe", "\"" + lnk + "\"") { UseShellExecute = false }); }
            catch (Exception ex) { Log.Write("Cannot start tray: " + ex.Message); }
        }

        public static void Open(string target)
        {
            try { Process.Start(new ProcessStartInfo(target) { UseShellExecute = true }); } catch { }
        }

        // ------------------------------------------------------------ process
        public static (int code, string output) Run(string exe, string args, int timeoutMs = 60000)
        {
            try
            {
                var p = Process.Start(new ProcessStartInfo(exe, args)
                {
                    UseShellExecute = false, CreateNoWindow = true,
                    RedirectStandardOutput = true, RedirectStandardError = true,
                });
                // Basahin nang sabay (async) para gumana ang timeout kahit maipit ang program
                var so = p.StandardOutput.ReadToEndAsync();
                var se = p.StandardError.ReadToEndAsync();
                if (!p.WaitForExit(timeoutMs)) { try { p.Kill(); } catch { } return (-1, "timeout"); }
                System.Threading.Tasks.Task.WaitAll(new System.Threading.Tasks.Task[] { so, se }, 5000);
                var o = (so.IsCompleted ? so.Result : "") + (se.IsCompleted ? se.Result : "");
                return (p.ExitCode, o.Trim());
            }
            catch (Exception ex) { return (-1, ex.Message); }
        }

        public static string Sys(string exe) => Path.Combine(Environment.SystemDirectory, exe);

        /// <summary>Isara ang lahat ng ibang KoppelPCMonitor.exe (tray ng bawat user, lumang Control Panel).</summary>
        public static void KillOtherInstances()
        {
            int me = Process.GetCurrentProcess().Id;
            foreach (var p in Process.GetProcessesByName(Path.GetFileNameWithoutExtension(AppInfo.ExeName)))
            {
                if (p.Id == me) continue;
                try { p.Kill(); p.WaitForExit(5000); } catch { }
            }
        }

        // ------------------------------------------------------------ service
        public static ServiceController Service()
        {
            try { return ServiceController.GetServices().FirstOrDefault(s => s.ServiceName == AppInfo.ServiceName); }
            catch { return null; }
        }

        public static string ServiceState()
        {
            using (var s = Service()) return s == null ? "Not installed" : s.Status.ToString();
        }

        public static void StopService()
        {
            using (var s = Service())
            {
                if (s == null) return;
                try
                {
                    if (s.Status != ServiceControllerStatus.Stopped && s.Status != ServiceControllerStatus.StopPending) s.Stop();
                    s.WaitForStatus(ServiceControllerStatus.Stopped, TimeSpan.FromSeconds(30));
                }
                catch (Exception ex) { Log.Write("Stop service: " + ex.Message); }
            }
        }

        public static void StartService()
        {
            using (var s = Service())
            {
                if (s == null) throw new InvalidOperationException("The background service is not installed.");
                if (s.Status == ServiceControllerStatus.Running) return;
                s.Start();
                s.WaitForStatus(ServiceControllerStatus.Running, TimeSpan.FromSeconds(30));
            }
        }

        public static void RegisterService(string exe)
        {
            string sc = Sys("sc.exe");
            string bin = $"binPath= \"\\\"{exe}\\\" --service\"";
            bool exists;
            using (var s = Service()) exists = s != null;
            var r = exists
                ? Run(sc, $"config {AppInfo.ServiceName} {bin} start= auto DisplayName= \"{AppInfo.Name}\"")
                : Run(sc, $"create {AppInfo.ServiceName} {bin} start= auto DisplayName= \"{AppInfo.Name}\"");
            if (r.code != 0) throw new InvalidOperationException("Cannot register the service: " + r.output);
            Run(sc, $"description {AppInfo.ServiceName} \"Official PC monitoring agent of {AppInfo.Publisher}. Reports this PC's inventory to Koppel ITSM.\"");
            Run(sc, $"failure {AppInfo.ServiceName} reset= 86400 actions= restart/60000/restart/60000/restart/300000");
        }

        public static void DeleteService()
        {
            StopService();
            Run(Sys("sc.exe"), $"delete {AppInfo.ServiceName}");
        }

        // ------------------------------------------------------------ registry
        public static RegistryKey LocalMachine =>
            RegistryKey.OpenBaseKey(RegistryHive.LocalMachine, Environment.Is64BitOperatingSystem ? RegistryView.Registry64 : RegistryView.Default);

        public static void SetTrayAutostart(bool on, string exe)
        {
            using (var k = LocalMachine.CreateSubKey(@"SOFTWARE\Microsoft\Windows\CurrentVersion\Run"))
            {
                if (on) k.SetValue(AppInfo.RunValue, $"\"{exe}\" --tray");
                else if (k.GetValue(AppInfo.RunValue) != null) k.DeleteValue(AppInfo.RunValue, false);
            }
        }

        public static bool TrayAutostart
        {
            get
            {
                try { using (var k = LocalMachine.OpenSubKey(@"SOFTWARE\Microsoft\Windows\CurrentVersion\Run")) return k?.GetValue(AppInfo.RunValue) != null; }
                catch { return false; }
            }
        }

        // ------------------------------------------------------------ shortcuts
        public static void Shortcut(string lnk, string target, string args, string description, string workDir)
        {
            Type t = Type.GetTypeFromProgID("WScript.Shell");
            dynamic sh = Activator.CreateInstance(t);
            try
            {
                Directory.CreateDirectory(Path.GetDirectoryName(lnk));
                dynamic s = sh.CreateShortcut(lnk);
                s.TargetPath = target;
                s.Arguments = args ?? "";
                s.Description = description ?? "";
                s.WorkingDirectory = workDir ?? "";
                s.IconLocation = target + ",0";
                s.Save();
                Marshal.FinalReleaseComObject(s);
            }
            finally { Marshal.FinalReleaseComObject(sh); }
        }

        public static void TryDelete(string path)
        {
            try { if (File.Exists(path)) File.Delete(path); } catch { }
        }

        // ------------------------------------------------------------ certificate
        public static X509Certificate2 CodeSignCert()
        {
            var raw = Assets.CodeSignCert;
            return raw == null ? null : new X509Certificate2(raw);
        }

        public static bool IsTrusted(X509Certificate2 c)
        {
            if (c == null) return false;
            return InStore(StoreName.Root, c) && InStore(StoreName.TrustedPublisher, c);
        }

        private static bool InStore(StoreName name, X509Certificate2 c)
        {
            try
            {
                var st = new X509Store(name, StoreLocation.LocalMachine);
                st.Open(OpenFlags.ReadOnly);
                try { return st.Certificates.Find(X509FindType.FindByThumbprint, c.Thumbprint, false).Count > 0; }
                finally { st.Close(); }
            }
            catch { return false; }
        }

        public static void Trust(X509Certificate2 c)
        {
            foreach (var n in new[] { StoreName.Root, StoreName.TrustedPublisher })
            {
                var st = new X509Store(n, StoreLocation.LocalMachine);
                st.Open(OpenFlags.ReadWrite);
                try { st.Add(c); } finally { st.Close(); }
            }
        }

        public static void Untrust(string thumbprint)
        {
            foreach (var n in new[] { StoreName.Root, StoreName.TrustedPublisher })
            {
                try
                {
                    var st = new X509Store(n, StoreLocation.LocalMachine);
                    st.Open(OpenFlags.ReadWrite);
                    try { foreach (var c in st.Certificates.Find(X509FindType.FindByThumbprint, thumbprint, false)) st.Remove(c); }
                    finally { st.Close(); }
                }
                catch { }
            }
        }

        /// <summary>Sino ang pumirma sa exe (null kung hindi signed).</summary>
        public static string SignedBy(string exe)
        {
            try
            {
                var c = new X509Certificate2(X509Certificate.CreateFromSignedFile(exe));
                return c.GetNameInfo(X509NameType.SimpleName, false);
            }
            catch { return null; }
        }
    }
}

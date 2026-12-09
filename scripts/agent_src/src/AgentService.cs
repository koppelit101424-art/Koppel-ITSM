// ============================================================================
//  AGENT SERVICE
//  ANO ITO : Ang Windows service (SYSTEM). Nagsisimula sa boot kahit walang
//            naka-login, nag-uulat kada N minuto, at sumusunod sa "report" /
//            "reload" mula sa tray o Control Panel (named pipe).
//            Pagkatapos ng update: pinapalitan ang lumang tray (TrayLauncher).
// ============================================================================
using System;
using System.ServiceProcess;
using System.Threading;

namespace Koppel.PcMonitor
{
    internal sealed class AgentService : ServiceBase
    {
        private readonly ManualResetEvent stop = new ManualResetEvent(false);
        private readonly AutoResetEvent wake = new AutoResetEvent(false);
        private readonly AutoResetEvent updWake = new AutoResetEvent(false);
        private volatile bool updForce;
        private Thread updater;
        private volatile bool forceMatch = true;
        private Thread worker;
        private string started;

        public AgentService()
        {
            ServiceName = AppInfo.ServiceName;
            CanStop = true;
            CanShutdown = true;
            AutoLog = true;
        }

        protected override void OnStart(string[] args)
        {
            started = StatusStore.Now();
            var startedAt = DateTime.Now;
            string prevVer = "";
            try { prevVer = StatusStore.Read()?.Version ?? ""; } catch { }
            Log.Write($"Service started (v{AppInfo.VersionText})");
            // Kaka-update / install: palitan ang lumang tray icon ng mga naka-login na user
            if (prevVer != "" && prevVer != AppInfo.VersionText)
                new Thread(() =>
                {
                    try { Thread.Sleep(8000); TrayLauncher.ReplaceStale(startedAt); }
                    catch (Exception ex) { Log.Write("Tray: " + ex.Message); }   // huwag patayin ang service
                }) { IsBackground = true, Name = "tray" }.Start();
            Updater.Cleanup();
            PipeServer.Start(cmd =>
            {
                if (cmd == "update") { updForce = true; updWake.Set(); return; }
                if (cmd == "check") { updWake.Set(); return; }
                if (cmd == "reload") forceMatch = true;
                wake.Set();
            }, stop);
            worker = new Thread(Loop) { IsBackground = true, Name = "report" };
            worker.Start();
            // 1.3.18: "may bagong version" mula sa ITSM -> silipin agad (hanggang isang beses kada 20 minuto)
            var lastHint = DateTime.MinValue;
            Engine.UpdateHint = v =>
            {
                if ((DateTime.Now - lastHint).TotalMinutes < 20) return;
                lastHint = DateTime.Now;
                Log.Write("Update: ITSM has version " + v + " - checking now");
                updWake.Set();
            };
            updater = new Thread(UpdateLoop) { IsBackground = true, Name = "update" };
            updater.Start();
            new Thread(RemoteLoop) { IsBackground = true, Name = "remote" }.Start();
            try { RemoteSupport.EndAllow(true); } catch { }       // naiwang bukas (hal. nag-crash habang naka-Allow)
            new Thread(AskLoop) { IsBackground = true, Name = "ask" }.Start();
        }

        protected override void OnStop()
        {
            stop.Set();
            wake.Set();
            worker?.Join(20000);
            Log.Write("Service stopped");
        }

        protected override void OnShutdown() => OnStop();

        /// <summary>Silipin ang update kada 6 na oras (o kapag inutusan). Mandatory = kusang i-install.</summary>
        private void UpdateLoop()
        {
            if (WaitHandle.WaitAny(new WaitHandle[] { stop, updWake }, TimeSpan.FromSeconds(90)) == 0) return;
            while (!stop.WaitOne(0))
            {
                try
                {
                    var cfg = ConfigStore.Load();
                    bool force = updForce; updForce = false;
                    Updater.ApplyAsService(cfg, force);
                    // Server config (bagong server / bagong address) galing sa manifest
                    if (Updater.ApplyServerConfig(cfg, Updater.Latest)) { ConfigStore.Save(cfg); forceMatch = true; wake.Set(); }
                }
                catch (Exception ex) { Log.Write("Update loop: " + ex.Message); }
                if (WaitHandle.WaitAny(new WaitHandle[] { stop, updWake }, TimeSpan.FromHours(6)) == 0) break;
            }
        }

        /// <summary>
        /// Kada 15 minuto: siguraduhing bukas pa rin ang lahat ng kailangan ng IT sa remote
        /// (Remote Desktop, screen sharing, firewall, Server service...). Inaayos ang kulang.
        /// </summary>
        private void RemoteLoop()
        {
            if (stop.WaitOne(TimeSpan.FromSeconds(60))) return;
            while (!stop.WaitOne(0))
            {
                try
                {
                    var cfg = ConfigStore.Load();
                    var msg = RemoteSupport.Ensure(!cfg.RdpOff, !cfg.SupportOff);
                    if (msg != "") { Log.Write("Remote support check: " + msg); wake.Set(); }   // iulat agad ang bagong estado
                }
                catch (Exception ex) { Log.Write("Remote support check: " + ex.Message); }
                if (stop.WaitOne(TimeSpan.FromMinutes(15))) break;
            }
        }

        /// <summary>
        /// 1.3.12: kada ~4 s habang may naka-login: may nagre-request ba ng remote sa ITSM?
        /// Kapag meron, lalabas kay user ang Koppel pop-up (pangalan ng IT, Allow / Deny).
        /// </summary>
        private void AskLoop()
        {
            if (stop.WaitOne(TimeSpan.FromSeconds(30))) return;
            MonitorConfig cfg = null; var loaded = DateTime.MinValue;
            while (!stop.WaitOne(0))
            {
                int wait = 4;
                try
                {
                    if (cfg == null || (DateTime.Now - loaded).TotalSeconds >= 60) { cfg = ConfigStore.Load(); loaded = DateTime.Now; }
                    if (cfg.SupportOff || !RemoteAsk.Poll(cfg)) wait = 15;   // walang naka-login / naka-off: mas madalang
                }
                catch (Exception ex) { Log.Write("Remote request check: " + ex.Message); wait = 30; }
                if (stop.WaitOne(TimeSpan.FromSeconds(wait))) break;
            }
        }

        private void Loop()
        {
            // Pagka-boot: bigyan ng oras ang network (o simulan agad kapag inutusan)
            if (WaitHandle.WaitAny(new WaitHandle[] { stop, wake }, 20000) == 0) return;
            var lastMatch = DateTime.MinValue;
            while (!stop.WaitOne(0))
            {
                int interval = 1;
                try
                {
                    var cfg = ConfigStore.Load();
                    interval = cfg.IntervalMinutes;
                    bool match = forceMatch || (DateTime.Now - lastMatch).TotalMinutes >= 30;
                    if (match) { lastMatch = DateTime.Now; forceMatch = false; }
                    Engine.RunCycle(cfg, match, DateTime.Now.AddMinutes(interval), started);
                }
                catch (Exception ex) { Log.Write("Report cycle failed: " + ex.Message); }
                if (WaitHandle.WaitAny(new WaitHandle[] { stop, wake }, TimeSpan.FromMinutes(interval)) == 0) break;
            }
        }
    }
}

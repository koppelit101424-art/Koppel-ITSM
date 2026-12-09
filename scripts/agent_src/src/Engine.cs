// ============================================================================
//  ENGINE
//  ANO ITO : Isang "cycle" ng pag-uulat: kolektahin ang info ng PC, ipadala sa
//            bawat naka-enable na server, at isulat ang status.
//            Ang server na wala pang token ay sinusubukan sa lahat ng token sa
//            pool (ping) - kaya kapag na-release ang PC Inventory sa Production
//            mamaya, kusa itong kokonekta nang walang bagong setup.
// ============================================================================
using System;
using System.Collections.Generic;
using System.Linq;

namespace Koppel.PcMonitor
{
    internal static class Engine
    {
        /// <summary>Subukan ang bawat token sa server; ibalik ang unang tinanggap.</summary>
        public static string MatchToken(ServerEntry s, IEnumerable<string> tokens, out SendResult last)
        {
            last = new SendResult { State = "notoken", Message = "No token yet" };
            foreach (var t in tokens)
            {
                var r = Reporter.Ping(s, t);
                if (r.Ok) { last = r; return t; }
                // Kung wala ang feature o hindi maabot, hindi na kailangang subukan ang iba
                if (r.State == "unavailable" || r.State == "offline" || r.State == "off") { last = r; return null; }
                last = r;
            }
            return null;
        }

        public static MonitorStatus RunCycle(MonitorConfig cfg, bool matchTokens, DateTime next, string serviceStarted)
        {
            var info = Inventory.Collect();
            var payload = Inventory.Payload(info);
            payload["interval"] = cfg.IntervalMinutes;   // 1.3.9: para malaman ng ITSM kung kailan ito offline
            var prev = StatusStore.Read();
            bool changed = false;

            var st = new MonitorStatus
            {
                Version = AppInfo.VersionText, ServiceStarted = serviceStarted, LastCycle = StatusStore.Now(),
                NextCycle = next.ToString("yyyy-MM-ddTHH:mm:ss"), IntervalMinutes = cfg.IntervalMinutes, Notify = cfg.Notify,
                Hostname = info.Hostname, User = info.User, Domain = info.Domain, Ip = info.Ip, Mac = info.Mac,
                Os = info.Os, Model = info.Model, Manufacturer = info.Manufacturer, Serial = info.Serial,
                Cpu = info.Cpu, Ram = info.Ram, Disk = info.Disk, DType = info.DType,
            };

            foreach (var s in cfg.Servers)
            {
                var old = prev?.Servers?.FirstOrDefault(x => x.Id == s.Id);
                var ss = new ServerStatus
                {
                    Id = s.Id, Name = s.Name, Url = s.Url, Enabled = s.Enabled,
                    LastAttempt = StatusStore.Now(), LastOk = old?.LastOk ?? "",
                };
                if (!s.Enabled) { ss.State = "disabled"; ss.Message = "Turned off in Control Panel"; ss.LastAttempt = old?.LastAttempt ?? ""; st.Servers.Add(ss); continue; }

                if (string.IsNullOrEmpty(s.Token))
                {
                    if (matchTokens && cfg.Tokens.Count > 0)
                    {
                        var t = MatchToken(s, cfg.Tokens, out var mr);
                        if (t != null) { s.Token = t; changed = true; Log.Write($"{s.Name}: token matched"); }
                        else { ss.State = mr.State; ss.Message = mr.Message; }
                    }
                    else { ss.State = old != null && old.State != "ok" && old.State != "pending" ? old.State : "notoken"; ss.Message = old?.Message ?? "No token yet"; }
                }

                if (!string.IsNullOrEmpty(s.Token))
                {
                    var r = Reporter.Send(s, payload);
                    ss.State = r.State; ss.Message = r.Message;
                    if (r.Ok) ss.LastOk = StatusStore.Now();
                    // Utos ng ITSM: palitan ang pangalan ng PC -> gawin, at iulat agad ang resulta
                    if (r.Ok && r.Cmd != null && r.Cmd.ContainsKey("rename"))
                    {
                        var res = Renamer.Apply(Convert.ToString(r.Cmd["rename"]), info);
                        payload["rename_result"] = res;
                        Reporter.Send(s, payload);
                        payload.Remove("rename_result");
                    }
                    // Tinanggihan ang token (hal. ni-regenerate sa ITSM): hanapin ulit sa pool
                    if (r.State == "badtoken" && matchTokens)
                    {
                        var t = MatchToken(s, cfg.Tokens.Where(x => x != s.Token), out var mr);
                        if (t != null)
                        {
                            s.Token = t; changed = true;
                            var r2 = Reporter.Send(s, payload);
                            ss.State = r2.State; ss.Message = r2.Message;
                            if (r2.Ok) ss.LastOk = StatusStore.Now();
                        }
                    }
                    if (!r.Ok && (old == null || old.State != r.State)) Log.Write($"{s.Name}: {Reporter.Label(r.State)} - {r.Message}");
                    if (r.Ok && old != null && old.State != "ok") Log.Write($"{s.Name}: connected");
                }
                ss.TokenHint = ConfigStore.Hint(s.Token);
                st.Servers.Add(ss);
            }

            st.PendingRename = Renamer.Pending(info, prev);
            Updater.Fill(st);
            if (changed) { try { ConfigStore.Save(cfg); } catch (Exception ex) { Log.Write("Config save failed: " + ex.Message); } }
            StatusStore.Write(st);
            return st;
        }
    }
}

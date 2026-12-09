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
        /// <summary>Sinasabi ng ITSM na may mas bagong version (itinatakda ng service).</summary>
        public static Action<string> UpdateHint;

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

        // ------------------------------------------------------------ AUTO-ENROLL (1.3.19)
        private static readonly Dictionary<string, DateTime> nextEnroll = new Dictionary<string, DateTime>();

        /// <summary>
        /// Magparehistro sa server (walang token). OK + approved -> null (iulat na agad);
        /// kung hindi, ang resulta (pending / hindi pa puwede). Kapag pumalya, susubukan ulit
        /// pagkalipas ng 10 minuto (huwag bahain ang lumang ITSM na token pa ang hinihingi).
        /// </summary>
        public static SendResult TryEnroll(ServerEntry s, Dictionary<string, object> payload, ref bool changed)
        {
            var id = s.Id ?? s.Url;
            lock (nextEnroll)
                if (nextEnroll.TryGetValue(id, out var at) && DateTime.Now < at)
                    return new SendResult { State = "notoken", Message = "Connecting automatically…" };
            var r = Reporter.Enroll(s, payload);
            string key = r.Ok && r.Json != null && r.Json.TryGetValue("key", out var k) ? Convert.ToString(k) : "";
            if (key.Length != 64)
            {
                lock (nextEnroll) nextEnroll[id] = DateTime.Now.AddMinutes(10);
                return r.Ok ? new SendResult { State = "error", Message = "Unexpected answer from Koppel ITSM" } : r;
            }
            s.Key = key; changed = true;
            lock (nextEnroll) nextEnroll.Remove(id);
            string state = r.Json.TryGetValue("state", out var st) ? Convert.ToString(st) : "";
            Log.Write($"{s.Name}: connected automatically" + (state == "pending" ? " - waiting for approval in Koppel ITSM" : ""));
            return state == "pending" ? new SendResult { State = "pending", Message = "Waiting for approval in Koppel ITSM (PC Inventory)" } : null;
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

                if (string.IsNullOrEmpty(s.Token) && string.IsNullOrEmpty(s.Key))
                {
                    if (matchTokens && cfg.Tokens.Count > 0)
                    {
                        var t = MatchToken(s, cfg.Tokens, out var mr);
                        if (t != null) { s.Token = t; changed = true; Log.Write($"{s.Name}: token matched"); }
                        else { ss.State = mr.State; ss.Message = mr.Message; }
                    }
                    else { ss.State = old != null && old.State != "ok" && old.State != "pending" ? old.State : "notoken"; ss.Message = old?.Message ?? "No token yet"; }
                }

                // 1.3.19: walang token at walang key -> kusang magparehistro (auto-enroll)
                if (!Reporter.HasAuth(s))
                {
                    var er = TryEnroll(s, payload, ref changed);
                    if (er != null) { ss.State = er.State; ss.Message = er.Message; }
                }

                if (Reporter.HasAuth(s))
                {
                    var r = Reporter.Send(s, payload);
                    // Hindi na kilala ang key (hal. binura ang PC sa ITSM) -> magparehistro ulit
                    if (r.State == "rekey")
                    {
                        Log.Write($"{s.Name}: key not recognized - connecting again");
                        s.Key = ""; changed = true;
                        lock (nextEnroll) nextEnroll.Remove(s.Id ?? s.Url);
                        var er = TryEnroll(s, payload, ref changed);
                        if (er == null && Reporter.HasAuth(s)) r = Reporter.Send(s, payload);
                        else if (er != null) r = er;
                    }
                    ss.State = r.State; ss.Message = r.Message;
                    if (r.Ok) ss.LastOk = StatusStore.Now();
                    RemoteAsk.SetCapable(s, r);
                    // 1.3.18: may mas bagong version sa ITSM -> mag-update na (hindi na hihintayin ang 6 na oras)
                    if (r.Ok && r.Cmd != null && r.Cmd.ContainsKey("update")) UpdateHint?.Invoke(Convert.ToString(r.Cmd["update"]));
                    // Utos ng ITSM: palitan ang pangalan ng PC -> gawin, at iulat agad ang resulta
                    if (r.Ok && r.Cmd != null && r.Cmd.ContainsKey("rename"))
                    {
                        var res = Renamer.Apply(Convert.ToString(r.Cmd["rename"]), info);
                        payload["rename_result"] = res;
                        Reporter.Send(s, payload);
                        payload.Remove("rename_result");
                    }
                    // Tinanggihan ang token (hal. ni-regenerate sa ITSM): hanapin ulit sa pool
                    if (r.State == "badtoken" && matchTokens && string.IsNullOrEmpty(s.Key))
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
                ss.TokenHint = !string.IsNullOrEmpty(s.Key) ? "own key" : ConfigStore.Hint(s.Token);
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

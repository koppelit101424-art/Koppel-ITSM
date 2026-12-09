// ============================================================================
//  STATUS
//  ANO ITO : Huling resulta ng pag-uulat, para sa tray at Control Panel.
//  DATA    : %ProgramData%\KoppelITSM\monitor.status.json  (nababasa ng Users;
//            WALANG token dito - huling 4 na character lang)
// ============================================================================
using System;
using System.Collections.Generic;
using System.IO;
using System.Linq;
using System.Text;
using System.Web.Script.Serialization;

namespace Koppel.PcMonitor
{
    public sealed class ServerStatus
    {
        public string Id { get; set; }
        public string Name { get; set; }
        public string Url { get; set; }
        public bool Enabled { get; set; }
        public string TokenHint { get; set; } = "";
        /// <summary>ok | badtoken | off | unavailable | offline | rejected | error | notoken | disabled | pending</summary>
        public string State { get; set; } = "pending";
        public string Message { get; set; } = "";
        public string LastAttempt { get; set; } = "";
        public string LastOk { get; set; } = "";
    }

    public sealed class MonitorStatus
    {
        public string Version { get; set; } = "";
        public string ServiceStarted { get; set; } = "";
        public string LastCycle { get; set; } = "";
        public string NextCycle { get; set; } = "";
        public int IntervalMinutes { get; set; }
        public string Hostname { get; set; } = "";
        public string User { get; set; } = "";
        public string Domain { get; set; } = "";
        public string Ip { get; set; } = "";
        public string Mac { get; set; } = "";
        public string Os { get; set; } = "";
        public string Model { get; set; } = "";
        public string Manufacturer { get; set; } = "";
        public string Serial { get; set; } = "";
        public string Cpu { get; set; } = "";
        public string Ram { get; set; } = "";
        public string Disk { get; set; } = "";
        public string DType { get; set; } = "";
        public bool Notify { get; set; } = true;
        // Update (galing sa server)
        public string UpdateVersion { get; set; } = "";
        public string UpdateNotes { get; set; } = "";
        public bool UpdateMandatory { get; set; }
        public string UpdateState { get; set; } = "";
        public string UpdateMessage { get; set; } = "";
        public string UpdateChecked { get; set; } = "";
        // Rename mula sa ITSM na naghihintay ng restart
        public string PendingRename { get; set; } = "";
        public List<ServerStatus> Servers { get; set; } = new List<ServerStatus>();

        /// <summary>ok = lahat ng naka-enable ay OK; partial = may OK at may problema; bad = walang OK; idle = walang server.</summary>
        public string Overall
        {
            get
            {
                var on = Servers.Where(s => s.Enabled && s.State != "disabled").ToList();
                if (on.Count == 0) return "idle";
                int ok = on.Count(s => s.State == "ok");
                int waiting = on.Count(s => s.State == "unavailable" || s.State == "notoken" || s.State == "pending");
                if (ok == 0) return waiting == on.Count ? "waiting" : "bad";
                return ok + waiting == on.Count ? "ok" : "partial";
            }
        }
    }

    internal static class StatusStore
    {
        public static MonitorStatus Read()
        {
            try
            {
                if (!File.Exists(AppInfo.StatusFile)) return null;
                string txt;
                using (var fs = new FileStream(AppInfo.StatusFile, FileMode.Open, FileAccess.Read, FileShare.ReadWrite | FileShare.Delete))
                using (var sr = new StreamReader(fs, Encoding.UTF8)) txt = sr.ReadToEnd();
                return new JavaScriptSerializer().Deserialize<MonitorStatus>(txt);
            }
            catch { return null; }
        }

        public static DateTime LastWrite =>
            File.Exists(AppInfo.StatusFile) ? File.GetLastWriteTimeUtc(AppInfo.StatusFile) : DateTime.MinValue;

        private static readonly object writeLock = new object();

        public static void Write(MonitorStatus s)
        {
            lock (writeLock) try
            {
                Directory.CreateDirectory(AppInfo.DataDir);
                var tmp = AppInfo.StatusFile + ".tmp";
                File.WriteAllText(tmp, new JavaScriptSerializer().Serialize(s), new UTF8Encoding(false));
                if (File.Exists(AppInfo.StatusFile)) File.Replace(tmp, AppInfo.StatusFile, null);
                else File.Move(tmp, AppInfo.StatusFile);
            }
            catch (Exception ex) { Log.Write("Status: cannot write (" + ex.Message + ")"); }
        }

        public static string Now() => DateTime.Now.ToString("yyyy-MM-ddTHH:mm:ss");

        public static DateTime? Parse(string s) =>
            DateTime.TryParse(s, out var d) ? d : (DateTime?)null;

        /// <summary>"2 min ago", "just now", ...</summary>
        public static string Ago(string iso)
        {
            var d = Parse(iso);
            if (d == null) return "never";
            var t = DateTime.Now - d.Value;
            if (t.TotalSeconds < 45) return "just now";
            if (t.TotalMinutes < 60) return $"{(int)t.TotalMinutes} min ago";
            if (t.TotalHours < 24) return $"{(int)t.TotalHours} h ago";
            return d.Value.ToString("MMM d, h:mm tt");
        }

        public static string In(string iso)
        {
            var d = Parse(iso);
            if (d == null) return "—";
            var t = d.Value - DateTime.Now;
            if (t.TotalSeconds <= 30) return "any moment";
            if (t.TotalMinutes < 60) return $"in {Math.Max(1, (int)Math.Round(t.TotalMinutes))} min";
            return d.Value.ToString("h:mm tt");
        }
    }
}

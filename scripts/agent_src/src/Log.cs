// ============================================================================
//  LOG
//  ANO ITO : Simpleng log sa %ProgramData%\KoppelITSM\monitor.log (max ~1 MB,
//            may isang lumang kopya .1). Walang token na isinusulat dito.
// ============================================================================
using System;
using System.IO;
using System.Text;

namespace Koppel.PcMonitor
{
    internal static class Log
    {
        private static readonly object Gate = new object();
        private const long MaxBytes = 1024 * 1024;

        public static void Write(string msg)
        {
            try
            {
                lock (Gate)
                {
                    Directory.CreateDirectory(AppInfo.DataDir);
                    var f = AppInfo.LogFile;
                    if (File.Exists(f) && new FileInfo(f).Length > MaxBytes)
                    {
                        var old = f + ".1";
                        if (File.Exists(old)) File.Delete(old);
                        File.Move(f, old);
                    }
                    var line = DateTime.Now.ToString("yyyy-MM-dd HH:mm:ss") + "  " + msg + Environment.NewLine;
                    using (var fs = new FileStream(f, FileMode.Append, FileAccess.Write, FileShare.ReadWrite))
                    {
                        var b = Encoding.UTF8.GetBytes(line);
                        fs.Write(b, 0, b.Length);
                    }
                }
            }
            catch { /* hindi dapat bumagsak ang app dahil sa log */ }
        }

        /// <summary>Huling bahagi ng log (para sa Activity page).</summary>
        public static string Tail(int maxLines = 400)
        {
            try
            {
                var f = AppInfo.LogFile;
                if (!File.Exists(f)) return "";
                string text;
                using (var fs = new FileStream(f, FileMode.Open, FileAccess.Read, FileShare.ReadWrite))
                using (var sr = new StreamReader(fs, Encoding.UTF8)) text = sr.ReadToEnd();
                var lines = text.Replace("\r", "").Split('\n');
                int start = Math.Max(0, lines.Length - maxLines);
                return string.Join(Environment.NewLine, lines, start, lines.Length - start).TrimEnd();
            }
            catch (Exception ex) { return "Cannot read the log: " + ex.Message; }
        }
    }
}

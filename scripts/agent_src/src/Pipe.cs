// ============================================================================
//  PIPE
//  ANO ITO : Paraan ng tray / Control Panel para utusan ang service.
//            Kilalang utos lang ang tinatanggap: "report" (mag-ulat ngayon),
//            "reload" (basahin ulit ang config), "check" (silipin kung may update)
//            at "update" (i-install ang update mula sa server - pirmado lang).
// ============================================================================
using System;
using System.IO;
using System.IO.Pipes;
using System.Security.AccessControl;
using System.Security.Principal;
using System.Text;
using System.Threading;

namespace Koppel.PcMonitor
{
    internal static class PipeServer
    {
        public static void Start(Action<string> onCommand, ManualResetEvent stop)
        {
            var th = new Thread(() =>
            {
                while (!stop.WaitOne(0))
                {
                    try
                    {
                        var sec = new PipeSecurity();
                        sec.AddAccessRule(new PipeAccessRule(new SecurityIdentifier(WellKnownSidType.AuthenticatedUserSid, null), PipeAccessRights.ReadWrite, AccessControlType.Allow));
                        sec.AddAccessRule(new PipeAccessRule(new SecurityIdentifier(WellKnownSidType.LocalSystemSid, null), PipeAccessRights.FullControl, AccessControlType.Allow));
                        sec.AddAccessRule(new PipeAccessRule(new SecurityIdentifier(WellKnownSidType.BuiltinAdministratorsSid, null), PipeAccessRights.FullControl, AccessControlType.Allow));
                        using (var srv = new NamedPipeServerStream(AppInfo.PipeName, PipeDirection.InOut, 1, PipeTransmissionMode.Byte, PipeOptions.None, 256, 256, sec))
                        {
                            srv.WaitForConnection();
                            var buf = new byte[64];
                            int n = srv.Read(buf, 0, buf.Length);
                            var cmd = Encoding.ASCII.GetString(buf, 0, Math.Max(0, n)).Trim().ToLowerInvariant();
                            string reply = "unknown";
                            if (cmd == "report" || cmd == "reload" || cmd == "update" || cmd == "check") { onCommand(cmd); reply = "ok"; }
                            else if (cmd == "ping") reply = "ok";
                            var o = Encoding.ASCII.GetBytes(reply);
                            srv.Write(o, 0, o.Length);
                            srv.Flush();
                            try { srv.WaitForPipeDrain(); } catch { }
                        }
                    }
                    catch (Exception ex) { Log.Write("Pipe: " + ex.Message); Thread.Sleep(1000); }
                }
            }) { IsBackground = true, Name = "pipe" };
            th.Start();
        }
    }

    internal static class PipeClient
    {
        /// <summary>Ipadala ang utos sa service. true kung tumugon ang service.</summary>
        public static bool Send(string cmd, int timeoutMs = 2000)
        {
            try
            {
                using (var c = new NamedPipeClientStream(".", AppInfo.PipeName, PipeDirection.InOut))
                {
                    c.Connect(timeoutMs);
                    var b = Encoding.ASCII.GetBytes(cmd);
                    c.Write(b, 0, b.Length);
                    c.Flush();
                    var buf = new byte[16];
                    int n = c.Read(buf, 0, buf.Length);
                    return Encoding.ASCII.GetString(buf, 0, Math.Max(0, n)) == "ok";
                }
            }
            catch { return false; }
        }
    }
}

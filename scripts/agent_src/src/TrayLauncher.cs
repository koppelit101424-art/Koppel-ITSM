// ============================================================================
//  TRAY LAUNCHER  (ginagamit ng service)
//  ANO ITO : Pagkatapos ng update, pinapalitan ng service ang lumang tray icon
//            ng bago sa bawat naka-login na user - kahit na ang lumang tray
//            ang hindi nakapag-restart (hal. naipit ang "Updating…" window).
//  PAANO   : Kapag iba ang version sa huling status (= kaka-update / install),
//            hinahanap ang mga "--tray" process na nagsimula BAGO ang service,
//            isinasara, at binubuksan ulit ang tray sa parehong session gamit
//            ang token ng user mismo (WTSQueryUserToken). Kaya ordinaryong user
//            ang tray: walang admin, walang UAC.
//  TANDA   : Sa session lang na may tray na dati - kung itinago ng user ang
//            tray icon, hindi ito binubuksan ulit.
// ============================================================================
using System;
using System.Collections.Generic;
using System.Diagnostics;
using System.Management;
using System.Runtime.InteropServices;

namespace Koppel.PcMonitor
{
    internal static class TrayLauncher
    {
        /// <summary>Palitan ang mga tray na mas luma kaysa sa service na ito.</summary>
        public static void ReplaceStale(DateTime serviceStart)
        {
            var sessions = new HashSet<int>();
            try
            {
                using (var s = new ManagementObjectSearcher("SELECT ProcessId, SessionId, CommandLine, CreationDate FROM Win32_Process WHERE Name LIKE 'KoppelPCMonitor%'"))
                    foreach (ManagementObject p in s.Get())
                    {
                        var cmd = Convert.ToString(p["CommandLine"] ?? "");
                        int pid = Convert.ToInt32(p["ProcessId"]);
                        if (pid == Process.GetCurrentProcess().Id || cmd.IndexOf("--tray", StringComparison.OrdinalIgnoreCase) < 0) continue;
                        DateTime made;
                        try { made = ManagementDateTimeConverter.ToDateTime(Convert.ToString(p["CreationDate"])); } catch { continue; }
                        if (made >= serviceStart) continue;   // bago na (hal. nag-restart na ang luma nang mag-isa)
                        int sid = Convert.ToInt32(p["SessionId"]);
                        try { using (var proc = Process.GetProcessById(pid)) { proc.Kill(); proc.WaitForExit(5000); } }
                        catch (Exception ex) { Log.Write("Tray: cannot close the old tray (" + ex.Message + ")"); continue; }
                        if (sid > 0) sessions.Add(sid);
                    }
            }
            catch (Exception ex) { Log.Write("Tray: cannot list processes (" + ex.Message + ")"); return; }

            var exe = Installer.Detect().Exe;
            if (string.IsNullOrEmpty(exe)) exe = AppInfo.ExePath;
            foreach (var sid in sessions)
            {
                var err = StartInSession(sid, exe, "--tray --restarted");
                Log.Write(err == null ? $"Tray: restarted in session {sid} (v{AppInfo.VersionText})" : $"Tray: could not restart in session {sid} ({err})");
            }
        }

        /// <summary>
        /// 1.3.12: patakbuhin sa session ng user at hintayin (Koppel pop-up ng remote request).
        /// OUTPUT: exit code; -1 kapag hindi nabuksan (err) o lumampas sa oras (pinapatay).
        /// </summary>
        public static int RunInSessionWait(int sessionId, string exe, string args, int timeoutMs, out string err)
        {
            err = null;
            IntPtr token = IntPtr.Zero, env = IntPtr.Zero;
            try
            {
                if (!WTSQueryUserToken((uint)sessionId, out token)) { err = "no user token (" + Marshal.GetLastWin32Error() + ")"; return -1; }
                CreateEnvironmentBlock(out env, token, false);
                var si = new STARTUPINFO { cb = Marshal.SizeOf(typeof(STARTUPINFO)), lpDesktop = @"winsta0\default" };
                var cmd = new System.Text.StringBuilder($"\"{exe}\" {args}");
                if (!CreateProcessAsUser(token, null, cmd, IntPtr.Zero, IntPtr.Zero, false,
                        CREATE_UNICODE_ENVIRONMENT, env, System.IO.Path.GetDirectoryName(exe), ref si, out var pi))
                { err = "CreateProcessAsUser " + Marshal.GetLastWin32Error(); return -1; }
                CloseHandle(pi.hThread);
                try
                {
                    if (WaitForSingleObject(pi.hProcess, (uint)timeoutMs) != 0)
                    { TerminateProcess(pi.hProcess, 1); err = "no answer"; return RemoteAsk.ExitTimeout; }
                    return GetExitCodeProcess(pi.hProcess, out var code) ? (int)code : -1;
                }
                finally { CloseHandle(pi.hProcess); }
            }
            catch (Exception ex) { err = ex.Message; return -1; }
            finally
            {
                if (env != IntPtr.Zero) DestroyEnvironmentBlock(env);
                if (token != IntPtr.Zero) CloseHandle(token);
            }
        }

        /// <summary>
        /// 1.3.20: patakbuhin ang exe bilang SYSTEM pero nasa desktop ng session ni user.
        /// Kailangan para sa pagpindot ng Windows "Remote Control Request" - mataas ang antas ng
        /// window na iyon kaya hindi ito mapindot ng karaniwang process ni user (UIPI).
        /// </summary>
        public static string StartAsSystemInSession(int sessionId, string exe, string args)
        {
            IntPtr self = IntPtr.Zero, dup = IntPtr.Zero;
            try
            {
                if (!OpenProcessToken(System.Diagnostics.Process.GetCurrentProcess().Handle, 0xF01FF /* TOKEN_ALL_ACCESS */, out self))
                    return "OpenProcessToken " + Marshal.GetLastWin32Error();
                if (!DuplicateTokenEx(self, 0x02000000 /* MAXIMUM_ALLOWED */, IntPtr.Zero, 2 /* SecurityImpersonation */, 1 /* TokenPrimary */, out dup))
                    return "DuplicateTokenEx " + Marshal.GetLastWin32Error();
                int sid = sessionId;
                if (!SetTokenInformation(dup, 12 /* TokenSessionId */, ref sid, sizeof(int)))
                    return "SetTokenInformation " + Marshal.GetLastWin32Error();
                var si = new STARTUPINFO { cb = Marshal.SizeOf(typeof(STARTUPINFO)), lpDesktop = @"winsta0\default" };
                var cmd = new System.Text.StringBuilder($"\"{exe}\" {args}");
                if (!CreateProcessAsUser(dup, null, cmd, IntPtr.Zero, IntPtr.Zero, false,
                        CREATE_NO_WINDOW, IntPtr.Zero, System.IO.Path.GetDirectoryName(exe), ref si, out var pi))
                    return "CreateProcessAsUser " + Marshal.GetLastWin32Error();
                CloseHandle(pi.hThread); CloseHandle(pi.hProcess);
                return null;
            }
            catch (Exception ex) { return ex.Message; }
            finally
            {
                if (dup != IntPtr.Zero) CloseHandle(dup);
                if (self != IntPtr.Zero) CloseHandle(self);
            }
        }
        [DllImport("advapi32.dll", SetLastError = true)] private static extern bool OpenProcessToken(IntPtr h, uint access, out IntPtr token);
        [DllImport("advapi32.dll", SetLastError = true)] private static extern bool DuplicateTokenEx(IntPtr tok, uint access, IntPtr sa, int level, int type, out IntPtr dup);
        [DllImport("advapi32.dll", SetLastError = true)] private static extern bool SetTokenInformation(IntPtr tok, int cls, ref int info, int len);

        /// <summary>Patakbuhin ang exe bilang ang user na naka-login sa session (hindi elevated).</summary>
        private static string StartInSession(int sessionId, string exe, string args)
        {
            IntPtr token = IntPtr.Zero, env = IntPtr.Zero;
            try
            {
                if (!WTSQueryUserToken((uint)sessionId, out token)) return "no user token (" + Marshal.GetLastWin32Error() + ")";
                CreateEnvironmentBlock(out env, token, false);
                var si = new STARTUPINFO { cb = Marshal.SizeOf(typeof(STARTUPINFO)), lpDesktop = @"winsta0\default" };
                var cmd = new System.Text.StringBuilder($"\"{exe}\" {args}");
                if (!CreateProcessAsUser(token, null, cmd, IntPtr.Zero, IntPtr.Zero, false,
                        CREATE_UNICODE_ENVIRONMENT | CREATE_NO_WINDOW, env, System.IO.Path.GetDirectoryName(exe), ref si, out var pi))
                    return "CreateProcessAsUser " + Marshal.GetLastWin32Error();
                CloseHandle(pi.hThread); CloseHandle(pi.hProcess);
                return null;
            }
            catch (Exception ex) { return ex.Message; }
            finally
            {
                if (env != IntPtr.Zero) DestroyEnvironmentBlock(env);
                if (token != IntPtr.Zero) CloseHandle(token);
            }
        }

        // ------------------------------------------------------------ Win32
        private const uint CREATE_UNICODE_ENVIRONMENT = 0x00000400, CREATE_NO_WINDOW = 0x08000000;

        [StructLayout(LayoutKind.Sequential, CharSet = CharSet.Unicode)]
        private struct STARTUPINFO
        {
            public int cb; public string lpReserved; public string lpDesktop; public string lpTitle;
            public int dwX, dwY, dwXSize, dwYSize, dwXCountChars, dwYCountChars, dwFillAttribute, dwFlags;
            public short wShowWindow, cbReserved2; public IntPtr lpReserved2, hStdInput, hStdOutput, hStdError;
        }

        [StructLayout(LayoutKind.Sequential)]
        private struct PROCESS_INFORMATION { public IntPtr hProcess, hThread; public int dwProcessId, dwThreadId; }

        [DllImport("wtsapi32.dll", SetLastError = true)] private static extern bool WTSQueryUserToken(uint sessionId, out IntPtr token);
        [DllImport("userenv.dll", SetLastError = true)] private static extern bool CreateEnvironmentBlock(out IntPtr env, IntPtr token, bool inherit);
        [DllImport("userenv.dll", SetLastError = true)] private static extern bool DestroyEnvironmentBlock(IntPtr env);
        [DllImport("kernel32.dll", SetLastError = true)] private static extern bool CloseHandle(IntPtr h);
        [DllImport("kernel32.dll", SetLastError = true)] private static extern uint WaitForSingleObject(IntPtr h, uint ms);
        [DllImport("kernel32.dll", SetLastError = true)] private static extern bool GetExitCodeProcess(IntPtr h, out uint code);
        [DllImport("kernel32.dll", SetLastError = true)] private static extern bool TerminateProcess(IntPtr h, uint code);
        [DllImport("advapi32.dll", SetLastError = true, CharSet = CharSet.Unicode)]
        private static extern bool CreateProcessAsUser(IntPtr token, string app, System.Text.StringBuilder cmd, IntPtr pa, IntPtr ta, bool inherit,
            uint flags, IntPtr env, string dir, ref STARTUPINFO si, out PROCESS_INFORMATION pi);
    }
}

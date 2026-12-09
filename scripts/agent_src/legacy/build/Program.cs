// ============================================================================
//  KOPPEL PC MONITOR - SETUP LAUNCHER
//  ANO ITO : Maliit na launcher. Nasa loob nito ang Setup.ps1 (GUI wizard na
//            may naka-embed na agent + logo). Inilalabas sa temp, pinapatakbo
//            sa PowerShell nang walang console window, tapos binubura.
//  GAMIT   : KoppelPCMonitor-Setup.exe              -> wizard
//            KoppelPCMonitor-Setup.exe -Uninstall   -> tanggalin (Apps & features)
//            Ipinapasa ang sariling path sa env KOPPEL_SETUP_EXE para makopya ng
//            wizard ang installer sa Program Files (shortcut / uninstall).
//  OUTPUT  : exit code ng wizard; error log sa %TEMP%\KoppelPCMonitor-Setup.error.txt
// ============================================================================
using System;
using System.Diagnostics;
using System.IO;
using System.Reflection;

internal static class Program
{
    [STAThread]
    private static int Main(string[] args)
    {
        string tmp = null;
        try
        {
            using Stream s = Assembly.GetExecutingAssembly().GetManifestResourceStream("KoppelSetup.Setup.ps1");
            if (s == null) throw new InvalidOperationException("Walang naka-embed na Setup.ps1.");
            tmp = Path.Combine(Path.GetTempPath(), "KoppelPCMonitor-Setup-" + Guid.NewGuid().ToString("N") + ".ps1");
            using (FileStream f = File.Create(tmp)) s.CopyTo(f);

            string ps = Path.Combine(Environment.GetFolderPath(Environment.SpecialFolder.System), @"WindowsPowerShell\v1.0\powershell.exe");
            if (!File.Exists(ps)) ps = "powershell.exe";

            var psi = new ProcessStartInfo
            {
                FileName = ps,
                Arguments = "-NoProfile -ExecutionPolicy Bypass -WindowStyle Hidden -File \"" + tmp + "\"" + Forward(args),
                UseShellExecute = false,
                CreateNoWindow = true
            };
            psi.Environment["KOPPEL_SETUP_EXE"] = Environment.ProcessPath ?? "";
            using Process p = Process.Start(psi);
            p.WaitForExit();
            return p.ExitCode;
        }
        catch (Exception ex)
        {
            try { File.WriteAllText(Path.Combine(Path.GetTempPath(), "KoppelPCMonitor-Setup.error.txt"), ex.ToString()); } catch { }
            return 1;
        }
        finally
        {
            if (tmp != null) { try { File.Delete(tmp); } catch { } }
        }
    }

    // Ipasa lang ang mga kilalang switch (iwas sa injection sa command line)
    private static string Forward(string[] args)
    {
        string o = "";
        foreach (string a in args)
        {
            string k = a.TrimStart('-', '/').ToLowerInvariant();
            if (k == "uninstall") o += " -Uninstall";
            else if (k == "quiet" || k == "silent" || k == "s") o += " -Quiet";
        }
        return o;
    }
}

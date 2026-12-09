// ============================================================================
//  RENAME
//  ANO ITO : Pinapalitan ang Windows computer name kapag inutos ng ITSM
//            (PC Inventory > device > Windows computer name). Ang service
//            (SYSTEM) ang gumagawa. Kailangan ng restart para matapos; ang tray
//            ang nagsasabi sa user.
//            Domain PC: kadalasan "Access denied" - kailangan ng domain admin.
// ============================================================================
using System;
using System.Collections.Generic;
using System.Management;
using System.Text.RegularExpressions;

namespace Koppel.PcMonitor
{
    internal static class Renamer
    {
        private static string pending = "";     // napalitan na, naghihintay ng restart

        public static bool Valid(string n) =>
            n != null && Regex.IsMatch(n, "^(?![0-9]+$)(?!-)[A-Za-z0-9-]{1,15}(?<!-)$");

        /// <summary>Gawin ang rename. OUTPUT: { to, ok, msg } para sa ITSM.</summary>
        public static Dictionary<string, object> Apply(string to, PcInfo info)
        {
            to = (to ?? "").Trim().ToUpperInvariant();
            var res = new Dictionary<string, object> { ["to"] = to, ["ok"] = false, ["msg"] = "" };
            if (!Valid(to)) { res["msg"] = "Not a valid computer name"; return res; }
            if (string.Equals(pending, to, StringComparison.OrdinalIgnoreCase))
            { res["ok"] = true; res["msg"] = "Renamed - waiting for the PC to restart"; return res; }

            uint rc = 1;
            try
            {
                using (var mc = new ManagementClass("Win32_ComputerSystem"))
                    foreach (ManagementObject o in mc.GetInstances())
                    {
                        var p = o.GetMethodParameters("Rename");
                        p["Name"] = to;
                        var outp = o.InvokeMethod("Rename", p, null);
                        rc = Convert.ToUInt32(outp["ReturnValue"]);
                        break;
                    }
            }
            catch (Exception ex) { res["msg"] = ex.Message; Log.Write("Rename failed: " + ex.Message); return res; }

            if (rc == 0)
            {
                pending = to;
                res["ok"] = true;
                res["msg"] = "Renamed - restart the PC to finish";
                Log.Write($"Computer renamed to {to} (by ITSM). Restart needed.");
            }
            else
            {
                string why;
                switch (rc)
                {
                    case 5: why = info.PartOfDomain ? $"Access denied - this PC is on the {info.Domain} domain. A domain admin must rename it (Rename-Computer -NewName {to} -DomainCredential <domain>\\<admin> -Restart)." : "Access denied"; break;
                    case 87: why = "Not a valid computer name"; break;
                    case 1326: why = "Domain sign-in failed - a domain admin must rename this PC"; break;
                    case 2224: case 2691: why = "That name is already used in the domain"; break;
                    case 1355: case 1311: why = "The domain controller could not be reached"; break;
                    default: why = "Windows error " + rc + (info.PartOfDomain ? " (domain PC - a domain admin may need to rename it)" : ""); break;
                }
                res["msg"] = why;
                Log.Write($"Rename to {to} failed: {why}");
            }
            return res;
        }

        /// <summary>Pangalang naghihintay ng restart (para sa tray). "" kung wala.</summary>
        public static string Pending(PcInfo info, MonitorStatus prev)
        {
            if (pending == "" && prev != null && !string.IsNullOrEmpty(prev.PendingRename)) pending = prev.PendingRename;
            if (pending != "" && string.Equals(info.Hostname, pending, StringComparison.OrdinalIgnoreCase)) pending = "";
            return pending;
        }
    }
}

// ============================================================================
//  REPORTER
//  ANO ITO : Nagpapadala sa ITSM (pcinv_agent.php) at inuuri ang sagot.
//  OUTPUT  : SendResult.State
//              ok          200 {"ok":true}
//              badtoken    401  (maling token para sa server na ito)
//              off         403  (naka-OFF ang PC Inventory sa server)
//              rejected    422 / ok=false
//              unavailable 3xx / 404 / hindi JSON  (wala pa ang feature dito)
//              offline     hindi maabot ang server
//              error       iba pa (5xx, certificate, ...)
// ============================================================================
using System;
using System.Collections.Generic;
using System.IO;
using System.Net;
using System.Net.Security;
using System.Text;
using System.Web.Script.Serialization;

namespace Koppel.PcMonitor
{
    internal sealed class SendResult
    {
        public string State = "error";
        public int Code;
        public string Message = "";
        public Dictionary<string, object> Cmd;      // utos mula sa server (hal. rename)
        public bool Ok => State == "ok";
    }

    internal static class Reporter
    {
        static Reporter()
        {
            try { ServicePointManager.SecurityProtocol |= (SecurityProtocolType)3072; } catch { }  // TLS 1.2
        }

        public static SendResult Ping(ServerEntry s, string token) =>
            Post(s.Url, s.Insecure, token, new Dictionary<string, object> { ["ping"] = true }, 12000);

        public static SendResult Send(ServerEntry s, Dictionary<string, object> payload) =>
            Post(s.Url, s.Insecure, s.Token, payload, 25000);

        public static SendResult Post(string url, bool insecure, string token, Dictionary<string, object> body, int timeoutMs)
        {
            var r = new SendResult();
            if (string.IsNullOrWhiteSpace(token)) { r.State = "notoken"; r.Message = "No token yet"; return r; }
            HttpWebResponse resp = null;
            try
            {
                var req = (HttpWebRequest)WebRequest.Create(AppInfo.Endpoint(url));
                req.Method = "POST";
                req.ContentType = "application/json";
                req.Accept = "application/json";
                req.UserAgent = "KoppelPCMonitor/" + AppInfo.VersionText;
                req.AllowAutoRedirect = false;            // 302 = wala pa ang feature (huwag sundan)
                req.Timeout = timeoutMs;
                req.ReadWriteTimeout = timeoutMs;
                req.Headers["X-ITSM-Token"] = token;
                if (insecure) req.ServerCertificateValidationCallback = (a, b, c, d) => true;
                var bytes = Encoding.UTF8.GetBytes(new JavaScriptSerializer().Serialize(body));
                req.ContentLength = bytes.Length;
                using (var st = req.GetRequestStream()) st.Write(bytes, 0, bytes.Length);
                resp = (HttpWebResponse)req.GetResponse();
            }
            catch (WebException ex) when (ex.Response is HttpWebResponse hr) { resp = hr; }
            catch (WebException ex)
            {
                if (ex.Status == WebExceptionStatus.TrustFailure || ex.Status == WebExceptionStatus.SecureChannelFailure)
                { r.State = "error"; r.Message = "HTTPS certificate not trusted - turn on 'Allow self-signed certificate'"; }
                else { r.State = "offline"; r.Message = "Can't reach the server (" + ex.Status + ")"; }
                return r;
            }
            catch (Exception ex) { r.State = "error"; r.Message = ex.Message; return r; }

            using (resp)
            {
                r.Code = (int)resp.StatusCode;
                string text = "";
                try { using (var sr = new StreamReader(resp.GetResponseStream(), Encoding.UTF8)) text = sr.ReadToEnd(); } catch { }
                Dictionary<string, object> j = null;
                bool isJson = (resp.ContentType ?? "").IndexOf("json", StringComparison.OrdinalIgnoreCase) >= 0;
                if (isJson) { try { j = new JavaScriptSerializer().Deserialize<Dictionary<string, object>>(text); } catch { } }
                string msg = j != null && j.ContainsKey("msg") ? Convert.ToString(j["msg"]) : "";
                bool ok = j != null && j.ContainsKey("ok") && j["ok"] is bool b && b;

                if (r.Code >= 300 && r.Code < 400) { r.State = "unavailable"; r.Message = "PC Inventory isn't on this server yet"; }
                else if (r.Code == 404 || (r.Code == 200 && j == null)) { r.State = "unavailable"; r.Message = "PC Inventory isn't on this server yet"; }
                else if (r.Code == 401) { r.State = "badtoken"; r.Message = "Token not accepted by this server"; }
                else if (r.Code == 403) { r.State = "off"; r.Message = "PC Inventory is turned off in ITSM Settings"; }
                else if (r.Code == 200 && ok)
                {
                    r.State = "ok"; r.Message = "Connected";
                    if (j.ContainsKey("cmd") && j["cmd"] is Dictionary<string, object> cmd) r.Cmd = cmd;
                }
                else if (r.Code == 422 || r.Code == 200) { r.State = "rejected"; r.Message = msg != "" ? msg : "Report rejected"; }
                else { r.State = "error"; r.Message = "Server error " + r.Code + (msg != "" ? " - " + msg : ""); }
            }
            return r;
        }

        public static string Label(string state)
        {
            switch (state)
            {
                case "ok": return "Connected";
                case "badtoken": return "Wrong token";
                case "off": return "Turned off";
                case "unavailable": return "Not available yet";
                case "offline": return "Can't reach";
                case "rejected": return "Rejected";
                case "notoken": return "No token";
                case "disabled": return "Disabled";
                case "pending": return "Waiting";
                default: return "Error";
            }
        }
    }
}

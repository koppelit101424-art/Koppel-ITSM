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
        public Dictionary<string, object> Json;     // buong sagot (1.3.12: remote request)
        public bool Ok => State == "ok";
    }

    internal static class Reporter
    {
        static Reporter()
        {
            try { ServicePointManager.SecurityProtocol |= (SecurityProtocolType)3072; } catch { }  // TLS 1.2
        }

        public static SendResult Ping(ServerEntry s, string token) =>
            WithAlt(s, url => Post(url, s.Insecure, token, new Dictionary<string, object> { ["ping"] = true }, 12000));

        /// <summary>
        /// 1.3.19: magparehistro sa ITSM nang walang token. OK -> r.Json["key"] = sariling key ng PC,
        /// r.Json["state"] = approved | pending.
        /// </summary>
        public static SendResult Enroll(ServerEntry s, Dictionary<string, object> payload)
        {
            var body = new Dictionary<string, object>(payload) { ["enroll"] = true };
            return WithAlt(s, url => Post(url, s.Insecure, null, body, 25000, null, true));
        }

        /// <summary>1.3.12: mabilis na tanong/sagot tungkol sa remote request (poll / answer).</summary>
        public static SendResult Ask(ServerEntry s, Dictionary<string, object> body) =>
            WithAlt(s, url => Post(url, s.Insecure, s.Token, body, 8000, s.Key));

        /// <summary>Ulat: sariling key ng PC kung meron (1.3.19), kung wala ang token.</summary>
        public static SendResult Send(ServerEntry s, Dictionary<string, object> payload) =>
            WithAlt(s, url => Post(url, s.Insecure, s.Token, payload, 25000, s.Key));

        /// <summary>May paraan bang makilala ang PC na ito sa server (key o token)?</summary>
        public static bool HasAuth(ServerEntry s) => !string.IsNullOrEmpty(s.Key) || !string.IsNullOrEmpty(s.Token);

        /// <summary>
        /// 1.3.11: subukan ang Url; kapag hindi maabot (hal. hindi kilala ng PC ang itsm.koppel.local
        /// dahil wala ito sa AD), subukan ang Alt (IP). Ang huling gumana ay inuuna sa susunod.
        /// </summary>
        private static readonly Dictionary<string, bool> preferAlt = new Dictionary<string, bool>();
        private static SendResult WithAlt(ServerEntry s, Func<string, SendResult> post)
        {
            string alt = s.Alt ?? "";
            if (alt == "" || alt == s.Url) return post(s.Url);
            bool altFirst;
            lock (preferAlt) preferAlt.TryGetValue(s.Id ?? s.Url, out altFirst);
            var first = altFirst ? alt : s.Url; var second = altFirst ? s.Url : alt;
            var r = post(first);
            if (r.State != "offline" && r.State != "error") return r;
            var r2 = post(second);
            if (r2.State == "offline" || r2.State == "error") return r;
            lock (preferAlt) preferAlt[s.Id ?? s.Url] = !altFirst;
            return r2;
        }

        public static SendResult Post(string url, bool insecure, string token, Dictionary<string, object> body, int timeoutMs,
                                      string key = null, bool enroll = false)
        {
            var r = new SendResult();
            if (string.IsNullOrWhiteSpace(token) && string.IsNullOrEmpty(key) && !enroll) { r.State = "notoken"; r.Message = "Not connected yet"; return r; }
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
                if (!string.IsNullOrEmpty(key)) req.Headers["X-ITSM-Device-Key"] = key;      // 1.3.19: sariling key
                else if (!string.IsNullOrWhiteSpace(token)) req.Headers["X-ITSM-Token"] = token;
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
                else if (r.Code == 401 && j != null && j.ContainsKey("rekey")) { r.State = "rekey"; r.Message = "This PC's key is no longer known - connecting again"; }
                else if (r.Code == 401) { r.State = "badtoken"; r.Message = enroll ? (msg != "" && msg != "Bad token" ? msg : "This Koppel ITSM needs a token (older version)") : "Token not accepted by this server"; }
                else if (r.Code == 200 && j != null && j.ContainsKey("pending")) { r.State = "pending"; r.Message = msg != "" ? msg : "Waiting for approval in Koppel ITSM"; r.Json = j; }
                else if (r.Code == 403) { r.State = "off"; r.Message = "PC Inventory is turned off in ITSM Settings"; }
                else if (r.Code == 200 && ok)
                {
                    r.State = "ok"; r.Message = "Connected"; r.Json = j;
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
                case "rekey": return "Reconnecting";
                default: return "Error";
            }
        }
    }
}

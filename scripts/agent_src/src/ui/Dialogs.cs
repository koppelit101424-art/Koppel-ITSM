// ============================================================================
//  DIALOGS
//  ANO ITO : Mga maliit na window ng Control Panel:
//            ServerEditDialog - magdagdag / mag-edit ng server (pangalan, URL, token)
//            AddTokensDialog  - mag-paste ng bagong token(s) at itugma sa mga server
// ============================================================================
using System;
using System.Collections.Generic;
using System.Drawing;
using System.Linq;
using System.Threading.Tasks;
using System.Windows.Forms;

namespace Koppel.PcMonitor
{
    /// <summary>Base: puting dialog na may footer ng mga button.</summary>
    internal class KDialog : Form
    {
        protected readonly Panel Body = new Panel { Dock = DockStyle.Fill, BackColor = Color.White };
        protected readonly KButton Ok = new KButton("Save", BtnKind.Primary);
        protected readonly KButton Cancel = new KButton("Cancel", BtnKind.Ghost);
        protected readonly FlowLayoutPanel FooterRow = UI.Row(true);
        private bool busy;

        protected KDialog(string title, int w, int h)
        {
            Text = title;
            Icon = Assets.AppIcon(32);
            Font = Theme.Body;
            AutoScaleMode = AutoScaleMode.None;
            BackColor = Color.White;
            FormBorderStyle = FormBorderStyle.FixedDialog;
            MaximizeBox = false; MinimizeBox = false; ShowInTaskbar = false;
            StartPosition = FormStartPosition.CenterParent;
            ClientSize = Theme.Sz(w, h);

            Body.Padding = Theme.Pad(28, 22, 28, 8);
            var footer = new Panel { Dock = DockStyle.Bottom, Height = Theme.S(64), BackColor = Color.White, Padding = Theme.Pad(24, 14, 24, 14) };
            FooterRow.Dock = DockStyle.Fill;
            Ok.Margin = Theme.Pad(8, 0, 0, 0); Cancel.Margin = Theme.Pad(0);
            FooterRow.Controls.Add(Ok); FooterRow.Controls.Add(Cancel);
            footer.Controls.Add(FooterRow);
            footer.Controls.Add(new Line { Dock = DockStyle.Top });
            Bar.Dock = DockStyle.Bottom; Bar.Height = Theme.S(4); Bar.Visible = false;
            Cancel.Click += (s, e) => { DialogResult = DialogResult.Cancel; Close(); };
            CancelButton = Cancel;
            Controls.Add(Body);
            Controls.Add(Bar);
            Controls.Add(footer);
        }
        protected readonly KProgress Bar = new KProgress();

        protected void Busy(bool on)
        {
            busy = on;
            Ok.Enabled = !on; Cancel.Enabled = !on;
            Bar.Visible = on; Bar.Marquee = on;
            UseWaitCursor = on;
        }

        protected override void OnFormClosing(FormClosingEventArgs e)
        {
            if (busy) e.Cancel = true;
            base.OnFormClosing(e);
        }

        protected static Label FieldLabel(string text) => UI.Text(text, Theme.BodyBold, Theme.Text, 26);
    }

    // ======================================================================= Server edit
    internal sealed class ServerEditDialog : KDialog
    {
        public ServerEntry Result { get; private set; }
        private readonly ServerEntry orig;
        private readonly MonitorConfig cfg;
        private readonly KInput name = new KInput("e.g. Branch office ITSM");
        private readonly KInput url = new KInput("https://server/Koppel-ITSM");
        private readonly KInput token = new KInput("Leave empty to use a saved token");
        private readonly KToggle insecure;
        private readonly ToolTip tip = new ToolTip();
        private readonly Pill result = new Pill("", "neutral") { Visible = false };
        private readonly Label resultText = new Label { AutoSize = false, ForeColor = Theme.Muted, Font = Theme.Small, BackColor = Color.White, AutoEllipsis = true };

        public ServerEditDialog(ServerEntry s, MonitorConfig cfg) : base(s == null ? "Add server" : "Edit " + s.Name, 560, 520)
        {
            orig = s; this.cfg = cfg;
            Ok.Text = s == null ? "Add server" : "Save";
            name.Text = s?.Name ?? "";
            url.Text = s?.Url ?? "https://";
            token.Box.UseSystemPasswordChar = true;
            token.Box.Font = Theme.Mono;
            insecure = new KToggle("Allow the server's own HTTPS certificate", "Turn on for https://115.88.1.63 (self-signed).", s?.Insecure ?? cfg.InsecureDefault);
            if (s != null && s.BuiltIn)
            {
                name.ReadOnly = true;
                var def = AppInfo.Catalog.FirstOrDefault(d => d.Id == s.Id);
                if (def != null)
                {
                    var reset = new KButton("Reset address", BtnKind.Ghost, Theme.GRefresh) { Margin = Theme.Pad(0, 0, 8, 0) };
                    reset.Click += (o, e) => url.Text = def.Url;
                    FooterRow.Controls.Add(reset);
                    tip.SetToolTip(reset, "Default: " + def.Url);
                }
            }

            var tokenHint = UI.Text(s != null && !string.IsNullOrEmpty(s.Token) ? "Current token: " + ConfigStore.Hint(s.Token) + "  ·  leave empty to keep it" : "Optional. Without one, a saved token that this server accepts is used.", Theme.Small, Theme.Muted, 22);
            var testRow = new Panel { Height = Theme.S(38), BackColor = Color.White };
            var test = new KButton("Test connection", BtnKind.Secondary, Theme.GSync) { Dock = DockStyle.Left };
            test.Click += async (o, e) => await Test();
            var rwrap = new Panel { Dock = DockStyle.Fill, BackColor = Color.White, Padding = Theme.Pad(12, 7, 0, 0) };
            result.Dock = DockStyle.Left;
            resultText.Dock = DockStyle.Fill; resultText.TextAlign = ContentAlignment.MiddleLeft;
            rwrap.Controls.Add(resultText); rwrap.Controls.Add(result);
            testRow.Controls.Add(rwrap); testRow.Controls.Add(test);

            UI.Stack(Body,
                FieldLabel("Name"), name, UI.Gap(12),
                FieldLabel("ITSM address"), url,
                UI.Text("The address you open in the browser, e.g. https://115.88.1.63/Koppel-ITSM-staging", Theme.Small, Theme.Muted, 22), UI.Gap(8),
                FieldLabel("Token"), token, tokenHint, UI.Gap(10),
                insecure, UI.Gap(12), testRow);

            Ok.Click += (o, e) => Save();
        }

        private string Error()
        {
            if (name.Text.Trim() == "") return "Enter a name.";
            var u = url.Text.Trim();
            if (!Uri.TryCreate(u, UriKind.Absolute, out var uri) || (uri.Scheme != "https" && uri.Scheme != "http") || uri.Host == "") return "Enter a full address that starts with https://";
            var t = token.Text.Trim();
            if (t != "" && ConfigStore.ParseTokens(t).Count != 1) return "The token should be 16-64 letters and numbers.";
            var dup = cfg.Servers.FirstOrDefault(x => x != orig && string.Equals(AppInfo.Endpoint(x.Url), AppInfo.Endpoint(u), StringComparison.OrdinalIgnoreCase));
            if (dup != null) return "That address is already used by " + dup.Name + ".";
            return null;
        }

        private ServerEntry Draft() => new ServerEntry
        {
            Id = orig?.Id ?? "custom-" + Guid.NewGuid().ToString("N").Substring(0, 8),
            Name = name.Text.Trim(), Url = url.Text.Trim().TrimEnd('/'),
            Token = token.Text.Trim() != "" ? token.Text.Trim() : orig?.Token ?? "",
            Enabled = orig?.Enabled ?? true, Insecure = insecure.Checked, BuiltIn = orig?.BuiltIn ?? false,
        };

        private async Task Test()
        {
            var err = Error();
            if (err != null) { ShowResult("bad", "Check", err); return; }
            var d = Draft();
            Busy(true);
            ShowResult("neutral", "Testing", "Connecting…");
            try
            {
                var r = await Task.Run(() =>
                {
                    if (!string.IsNullOrEmpty(d.Token)) return Reporter.Ping(d, d.Token);
                    Engine.MatchToken(d, cfg.Tokens, out var mr);
                    return mr;
                });
                ShowResult(Theme.KindOf(r.State), Reporter.Label(r.State), r.Message);
            }
            finally { Busy(false); }
        }

        private void ShowResult(string kind, string pill, string text)
        {
            result.Set(pill, kind); result.Visible = true;
            resultText.Text = text;
        }

        private void Save()
        {
            var err = Error();
            if (err != null) { ShowResult("bad", "Check", err); return; }
            var d = Draft();
            if (orig == null) Result = d;
            else
            {
                var def = AppInfo.Catalog.FirstOrDefault(x => x.Id == orig.Id);
                if (orig.Url != d.Url) orig.UrlCustom = def == null || !string.Equals(def.Url.TrimEnd('/'), d.Url.TrimEnd('/'), StringComparison.OrdinalIgnoreCase);
                orig.Name = d.Name; orig.Url = d.Url; orig.Token = d.Token; orig.Insecure = d.Insecure;
                Result = orig;
            }
            DialogResult = DialogResult.OK;
            Close();
        }
    }

    // ======================================================================= Add tokens
    internal sealed class AddTokensDialog : KDialog
    {
        public List<string> Tokens { get; private set; } = new List<string>();
        public Dictionary<string, string> Matched { get; } = new Dictionary<string, string>();
        private readonly MonitorConfig cfg;
        private readonly KInput box = new KInput("Paste token(s) here - one per line", true);
        private readonly Label count = UI.Text("", Theme.Small, Theme.Muted, 22);
        private readonly Panel results = new Panel { Height = 0, BackColor = Color.White };
        private bool checkedOnce;

        public AddTokensDialog(MonitorConfig cfg) : base("Add tokens", 580, 560)
        {
            this.cfg = cfg;
            Ok.Text = "Add and check";
            box.Box.Font = Theme.Mono;
            box.Height = Theme.S(120);
            box.Box.TextChanged += (s, e) =>
            {
                var n = ConfigStore.ParseTokens(box.Text).Count;
                count.Text = n == 0 ? (box.Text.Trim() == "" ? "Copy the token from Koppel ITSM > Settings > PC Inventory." : "This doesn't look like a token (16-64 letters and numbers).") : (n == 1 ? "1 token" : n + " tokens");
                count.ForeColor = n > 0 ? Theme.Success : box.Text.Trim() == "" ? Theme.Muted : Theme.Danger;
                if (checkedOnce) { checkedOnce = false; Ok.Text = "Add and check"; }
            };
            count.Text = "Copy the token from Koppel ITSM > Settings > PC Inventory.";
            UI.Stack(Body,
                UI.Text("Add tokens", Theme.H1, Theme.Text, 36),
                UI.Para("Each server picks the token it recognizes. Staging and Production have different tokens; Prod 1 and Prod 2 share one."),
                UI.Gap(12), box, count, UI.Gap(10), results);
            Ok.Click += async (s, e) => await AddAndCheck();
        }

        private async Task AddAndCheck()
        {
            if (checkedOnce) { DialogResult = DialogResult.OK; Close(); return; }
            var tokens = ConfigStore.ParseTokens(box.Text);
            if (tokens.Count == 0) { System.Media.SystemSounds.Beep.Play(); box.Box.Focus(); return; }
            Tokens = tokens;
            Matched.Clear();
            var targets = cfg.Servers.Where(x => x.Enabled).ToList();
            var rows = targets.Select(x => new ResultRow(x.Name, "Checking…", "Checking", "neutral") { Height = Theme.S(54) }).ToList();
            results.Controls.Clear();
            UI.Stack(results, rows.Cast<Control>().ToArray());
            results.Height = rows.Sum(r => r.Height);
            Busy(true);
            try
            {
                var jobs = targets.Select((sv, i) => Task.Run(() =>
                {
                    // Ang may gumaganang token ay hindi na binabago
                    if (!string.IsNullOrEmpty(sv.Token))
                    {
                        var cur = Reporter.Ping(sv, sv.Token);
                        if (cur.Ok) return (i, cur, (string)null, true);
                    }
                    var t = Engine.MatchToken(sv, tokens, out var r);
                    return (i, r, t, false);
                })).ToList();
                while (jobs.Count > 0)
                {
                    var done = await Task.WhenAny(jobs);
                    jobs.Remove(done);
                    var (i, r, t, kept) = done.Result;
                    var sv = targets[i];
                    if (t != null) Matched[sv.Id] = t;
                    string msg = kept ? "Already connected with token " + ConfigStore.Hint(sv.Token)
                               : t != null ? "Will use token " + ConfigStore.Hint(t)
                               : r.State == "unavailable" ? "PC Inventory is not on this server yet - it will connect later by itself."
                               : r.Message;
                    rows[i].Set(msg, Reporter.Label(r.State), Theme.KindOf(r.State));
                }
            }
            finally { Busy(false); }
            checkedOnce = true;
            Ok.Text = "Save";
        }
    }
}

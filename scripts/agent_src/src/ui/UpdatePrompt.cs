// ============================================================================
//  UPDATE PROMPT
//  ANO ITO : Ang lumalabas sa user kapag may bagong version sa server.
//            Update now / Later (4 oras) / Cancel (hanggang sa susunod na
//            pag-login) / Don't ask me again (sa tray menu na lang:
//            "Install update").
//            Ang service (SYSTEM) ang nag-i-install, kaya walang password.
//  DATA    : Prefs (HKCU) - kada user ang pagpili.
// ============================================================================
using System;
using System.Drawing;
using System.Windows.Forms;
using Microsoft.Win32;

namespace Koppel.PcMonitor
{
    internal enum UpdateChoice { None, Now, Later, Cancel, Never }

    internal sealed class UpdatePrompt : Form
    {
        public UpdateChoice Choice { get; private set; } = UpdateChoice.Later;   // X = Later

        private readonly HeroIcon hero = new HeroIcon(52);
        private readonly Label title, sub;
        private readonly WrapLabel notes;
        private readonly KProgress bar = new KProgress { Visible = false };
        private readonly Label stateText;
        private readonly KButton now = new KButton("Update now", BtnKind.Primary, Theme.GSync);
        private readonly KButton later = new KButton("Later", BtnKind.Secondary);
        private readonly KButton cancel = new KButton("Cancel", BtnKind.Ghost);
        private readonly KButton never = new KButton("Don't ask me again", BtnKind.Ghost);
        private bool updating, done;
        private DateTime started;
        private readonly Version target;

        public UpdatePrompt(MonitorStatus st)
        {
            Text = AppInfo.Name + " update";
            Version.TryParse(st.UpdateVersion ?? "", out target);
            Icon = Assets.AppIcon(32);
            Font = Theme.Body;
            AutoScaleMode = AutoScaleMode.None;
            BackColor = Color.White;
            FormBorderStyle = FormBorderStyle.FixedSingle;
            MaximizeBox = false; MinimizeBox = false; TopMost = true; ShowInTaskbar = true;
            ClientSize = Theme.Sz(500, 290);
            StartPosition = FormStartPosition.Manual;
            var wa = Screen.PrimaryScreen.WorkingArea;
            Location = new Point(wa.Right - Width - Theme.S(16), wa.Bottom - Height - Theme.S(16));

            var body = new Panel { Dock = DockStyle.Fill, BackColor = Color.White, Padding = Theme.Pad(24, 22, 24, 8) };
            var head = new Panel { Height = Theme.S(60), BackColor = Color.White };
            hero.Set(Theme.GSync, "info");
            hero.Dock = DockStyle.Left;
            var ht = new Panel { Dock = DockStyle.Fill, BackColor = Color.White, Padding = Theme.Pad(16, 2, 0, 0) };
            title = UI.Text("Update the ITSM app", Theme.H1, Theme.Text, 32);
            sub = UI.Text($"Koppel PC Monitor {st.UpdateVersion} is ready  ·  you have {AppInfo.VersionText}", Theme.Body, Theme.Muted, 22);
            UI.Stack(ht, title, sub);
            head.Controls.Add(ht); head.Controls.Add(hero);

            notes = new WrapLabel
            {
                Text = string.IsNullOrWhiteSpace(st.UpdateNotes) ? "Improvements and fixes. It takes about a minute; you can keep working." : "What's new: " + st.UpdateNotes,
                Font = Theme.Body, ForeColor = Theme.Text,
            };
            stateText = UI.Text("", Theme.Small, Theme.Muted, 22);
            bar.Height = Theme.S(8);
            UI.Stack(body, head, UI.Gap(14), notes, UI.Gap(14), bar, UI.Gap(6), stateText);

            var foot = new Panel { Dock = DockStyle.Bottom, Height = Theme.S(64), BackColor = Color.White, Padding = Theme.Pad(20, 14, 20, 14) };
            var right = UI.Row(true); right.Dock = DockStyle.Fill;
            now.Margin = Theme.Pad(8, 0, 0, 0); later.Margin = Theme.Pad(8, 0, 0, 0); cancel.Margin = Theme.Pad(0);
            right.Controls.Add(now); right.Controls.Add(later); right.Controls.Add(cancel);
            never.Dock = DockStyle.Left; never.Font = Theme.Small; never.FitWidth();
            foot.Controls.Add(right); foot.Controls.Add(never);
            foot.Controls.Add(new Line { Dock = DockStyle.Top });

            Controls.Add(body);
            Controls.Add(foot);

            now.Click += (s, e) => StartUpdate();
            later.Click += (s, e) => { Choice = UpdateChoice.Later; Close(); };
            cancel.Click += (s, e) => { Choice = UpdateChoice.Cancel; Close(); };
            never.Click += (s, e) =>
            {
                if (MessageBox.Show(this, "You won't be asked again. To update later, right-click the Koppel icon near the clock and choose \"Install update\".",
                        Text, MessageBoxButtons.OKCancel, MessageBoxIcon.Information) != DialogResult.OK) return;
                Choice = UpdateChoice.Never; Close();
            };
            AcceptButton = now;
        }

        private void StartUpdate()
        {
            if (!PipeClient.Send("update", 3000))
            {
                stateText.Text = "The background service is not running, so the update can't start. Ask IT.";
                stateText.ForeColor = Theme.Danger;
                return;
            }
            Choice = UpdateChoice.Now;
            updating = true; started = DateTime.Now;
            title.Text = "Updating…";
            hero.Set(Theme.GSync, "info");
            bar.Visible = true; bar.Marquee = true;
            stateText.ForeColor = Theme.Muted;
            stateText.Text = "Downloading from the Koppel ITSM server…";
            now.Visible = later.Visible = never.Visible = false;
            cancel.Text = "Hide";
        }

        /// <summary>Tinatawag ng tray tuwing may bagong status.</summary>
        public void UpdateFrom(MonitorStatus st)
        {
            if (!updating || done || st == null) return;
            // Tapos na: ang service ay tumatakbo na sa bagong version
            if (Version.TryParse(st.Version ?? "", out var sv) && sv > Updater.Mine && (target == null || sv >= target)) { ShowDone(); return; }
            // Hindi na dapat umabot nang ganito katagal - huwag mag-marquee habambuhay
            if ((DateTime.Now - started).TotalMinutes > 3 && st.UpdateState != "downloading")
            {
                updating = false;
                bar.Marquee = false; bar.Visible = false;
                hero.Set(Theme.GWarning, "warn");
                title.Text = "Taking longer than expected";
                stateText.Text = "The update may already be done. You can close this window; the app keeps reporting. Sign out and back in to refresh the tray icon.";
                stateText.ForeColor = Theme.Muted;
                cancel.Text = "Close";
                return;
            }
            switch (st.UpdateState)
            {
                case "downloading": stateText.Text = "Downloading the update…"; break;
                case "installing": stateText.Text = "Installing - the app restarts by itself in a moment…"; break;
                case "failed":
                    updating = false;
                    bar.Marquee = false; bar.Visible = false;
                    hero.Set(Theme.GError, "bad");
                    title.Text = "Update failed";
                    stateText.Text = st.UpdateMessage;
                    stateText.ForeColor = Theme.Danger;
                    now.Visible = true; now.Text = "Try again"; later.Visible = true; cancel.Text = "Close";
                    break;
                default:
                    if ((DateTime.Now - started).TotalMinutes > 5) { stateText.Text = "Still working… you can hide this window."; }
                    break;
            }
        }

        /// <summary>Na-install na ang update.</summary>
        public void ShowDone()
        {
            if (done) return;
            done = true; updating = false;
            bar.Marquee = false; bar.Visible = false;
            hero.Set(Theme.GCheck, "ok");
            title.Text = target != null ? $"Updated to {target}" : "Update installed";
            stateText.Text = "Done. The tray icon restarts by itself.";
            stateText.ForeColor = Theme.Muted;
            now.Visible = later.Visible = never.Visible = false;
            cancel.Text = "Close";
        }

        protected override void OnFormClosing(FormClosingEventArgs e)
        {
            bar.Marquee = false;
            base.OnFormClosing(e);
        }
    }

    /// <summary>Mga pagpili ng user (HKCU - kada user, hindi kailangan ng admin).</summary>
    internal static class Prefs
    {
        private const string Key = @"Software\Koppel\PC Monitor";

        public static bool NeverAskUpdates
        {
            get => Get("NeverAskUpdates") == "1";
            set => Set("NeverAskUpdates", value ? "1" : "0");
        }

        public static DateTime SnoozeUntil
        {
            get => DateTime.TryParse(Get("UpdateSnoozeUntil"), out var d) ? d : DateTime.MinValue;
            set => Set("UpdateSnoozeUntil", value.ToString("s"));
        }

        private static string Get(string name)
        {
            try { using (var k = Registry.CurrentUser.OpenSubKey(Key)) return Convert.ToString(k?.GetValue(name) ?? ""); }
            catch { return ""; }
        }

        private static void Set(string name, string value)
        {
            try { using (var k = Registry.CurrentUser.CreateSubKey(Key)) k.SetValue(name, value); }
            catch { }
        }
    }
}

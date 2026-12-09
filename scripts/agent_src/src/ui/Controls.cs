// ============================================================================
//  CONTROLS
//  ANO ITO : Mga modernong control (custom-drawn): button, card, pill, toggle,
//            progress bar, input, sidebar button, action card, step list.
// ============================================================================
using System;
using System.Drawing;
using System.Drawing.Drawing2D;
using System.Runtime.InteropServices;
using System.Windows.Forms;

namespace Koppel.PcMonitor
{
    // ======================================================================= UI helpers
    internal static class UI
    {
        /// <summary>Isalansan mula itaas pababa (Dock=Top) sa tamang pagkakasunod.</summary>
        public static void Stack(Control parent, params Control[] items)
        {
            for (int i = items.Length - 1; i >= 0; i--)
            {
                if (items[i] == null) continue;
                items[i].Dock = DockStyle.Top;
                parent.Controls.Add(items[i]);
                items[i].SendToBack();
            }
        }

        public static Panel Gap(int h) => new Panel { Height = Theme.S(h), BackColor = Color.Transparent };

        public static Label Text(string text, Font font = null, Color? color = null, int height = 0)
        {
            var l = new Label
            {
                Text = text, Font = font ?? Theme.Body, ForeColor = color ?? Theme.Text,
                BackColor = Color.Transparent, AutoSize = height == 0, UseMnemonic = false,
            };
            if (height > 0) { l.Height = Theme.S(height); l.AutoEllipsis = true; }
            return l;
        }

        /// <summary>Label na nagwa-wrap at sumusunod sa lapad ng parent.</summary>
        public static Label Para(string text, Color? color = null, Font font = null)
        {
            var l = new WrapLabel { Text = text, Font = font ?? Theme.Body, ForeColor = color ?? Theme.Muted };
            return l;
        }

        public static FlowLayoutPanel Row(bool rightToLeft = false, int height = 40)
        {
            return new FlowLayoutPanel
            {
                Height = Theme.S(height), WrapContents = false, BackColor = Color.Transparent,
                FlowDirection = rightToLeft ? FlowDirection.RightToLeft : FlowDirection.LeftToRight,
                Padding = Theme.Pad(0), Margin = Theme.Pad(0),
            };
        }
    }

    /// <summary>Label na nag-a-adjust ang taas ayon sa lapad (para sa mahabang text).</summary>
    internal sealed class WrapLabel : Label
    {
        public WrapLabel() { AutoSize = false; BackColor = Color.Transparent; UseMnemonic = false; }
        protected override void OnResize(EventArgs e) { base.OnResize(e); Fit(); }
        protected override void OnTextChanged(EventArgs e) { base.OnTextChanged(e); Fit(); }
        protected override void OnFontChanged(EventArgs e) { base.OnFontChanged(e); Fit(); }
        private void Fit()
        {
            if (Width <= 0) return;
            var sz = TextRenderer.MeasureText(Text ?? "", Font, new Size(Width, int.MaxValue), TextFormatFlags.WordBreak);
            int h = Math.Max(sz.Height, Font.Height) + 2;
            if (Height != h) Height = h;
        }
    }

    // ======================================================================= Button
    internal enum BtnKind { Primary, Secondary, Danger, Ghost, GhostDanger }

    internal sealed class KButton : Button
    {
        private bool hover, press;
        public BtnKind Kind { get; set; }
        public string Glyph { get; set; }

        public KButton(string text, BtnKind kind = BtnKind.Primary, string glyph = null)
        {
            SetStyle(ControlStyles.UserPaint | ControlStyles.AllPaintingInWmPaint | ControlStyles.OptimizedDoubleBuffer |
                     ControlStyles.ResizeRedraw | ControlStyles.SupportsTransparentBackColor, true);
            Kind = kind; Glyph = glyph; Text = text;
            FlatStyle = FlatStyle.Flat; FlatAppearance.BorderSize = 0; UseVisualStyleBackColor = false;
            Cursor = Cursors.Hand; Font = Theme.BodyBold; Height = Theme.S(36);
            Margin = Theme.Pad(8, 0, 0, 0); BackColor = Color.Transparent;
            FitWidth();
        }

        public void FitWidth()
        {
            int w = TextRenderer.MeasureText(Text ?? "", Font).Width + Theme.S(34);
            if (!string.IsNullOrEmpty(Glyph)) w += Theme.S(string.IsNullOrEmpty(Text) ? 6 : 24);
            Width = Math.Max(Theme.S(string.IsNullOrEmpty(Text) ? 36 : 84), w);
        }

        protected override void OnTextChanged(EventArgs e) { base.OnTextChanged(e); FitWidth(); Invalidate(); }
        protected override void OnMouseEnter(EventArgs e) { hover = true; Invalidate(); base.OnMouseEnter(e); }
        protected override void OnMouseLeave(EventArgs e) { hover = false; press = false; Invalidate(); base.OnMouseLeave(e); }
        protected override void OnMouseDown(MouseEventArgs e) { press = true; Invalidate(); base.OnMouseDown(e); }
        protected override void OnMouseUp(MouseEventArgs e) { press = false; Invalidate(); base.OnMouseUp(e); }
        protected override void OnEnabledChanged(EventArgs e) { Invalidate(); base.OnEnabledChanged(e); }

        protected override void OnPaint(PaintEventArgs e)
        {
            var g = e.Graphics;
            g.Clear(Theme.BackOf(Parent));
            Theme.Smooth(g);
            Color fill, border, fore;
            switch (Kind)
            {
                case BtnKind.Secondary:
                    fill = press ? Theme.PrimarySoft : hover ? Theme.PrimarySofter : Color.White;
                    border = hover ? Theme.Primary : Theme.BorderStrong; fore = Theme.Primary; break;
                case BtnKind.Danger:
                    fill = press ? Theme.Danger : hover ? Theme.Danger : Theme.DangerFill; border = fill; fore = Color.White; break;
                case BtnKind.Ghost:
                    fill = press ? Theme.PrimarySoft : hover ? Theme.PrimarySofter : Theme.BackOf(Parent);
                    border = fill; fore = Theme.Primary; break;
                case BtnKind.GhostDanger:
                    fill = press || hover ? Theme.DangerBg : Theme.BackOf(Parent); border = fill; fore = Theme.Danger; break;
                default:
                    fill = press ? Theme.PrimaryDown : hover ? Theme.PrimaryHover : Theme.Primary; border = fill; fore = Color.White; break;
            }
            if (!Enabled)
            {
                fill = Kind == BtnKind.Ghost || Kind == BtnKind.GhostDanger ? Theme.BackOf(Parent) : Theme.NeutralBg;
                border = Kind == BtnKind.Secondary ? Theme.Border : fill; fore = Theme.Soft;
            }
            var r = new RectangleF(0.5f, 0.5f, Width - 1.5f, Height - 1.5f);
            using (var path = Theme.Round(r, Theme.Px(this, 8)))
            using (var b = new SolidBrush(fill))
            using (var pen = new Pen(border))
            {
                g.FillPath(b, path);
                g.DrawPath(pen, path);
            }
            if (Focused && ShowFocusCues)
                using (var path = Theme.Round(new RectangleF(2, 2, Width - 5, Height - 5), Theme.Px(this, 7)))
                using (var pen = new Pen(Color.FromArgb(160, Theme.Accent), 1.5f)) g.DrawPath(pen, path);

            var flags = TextFormatFlags.VerticalCenter | TextFormatFlags.NoPrefix | TextFormatFlags.SingleLine;
            if (string.IsNullOrEmpty(Glyph))
            {
                TextRenderer.DrawText(g, Text, Font, ClientRectangle, fore, flags | TextFormatFlags.HorizontalCenter);
                return;
            }
            using (var gf = Theme.Icon(Font.Size * 1.02f))
            {
                int gw = Theme.Px(this, 18);
                int tw = string.IsNullOrEmpty(Text) ? 0 : TextRenderer.MeasureText(Text, Font).Width;
                int total = gw + (tw > 0 ? Theme.Px(this, 6) + tw : 0);
                int x = (Width - total) / 2;
                Theme.Glyph(g, Glyph, gf, fore, new Rectangle(x, 0, gw, Height));
                if (tw > 0) TextRenderer.DrawText(g, Text, Font, new Rectangle(x + gw + Theme.Px(this, 6), 0, tw + 4, Height), fore, flags);
            }
        }
    }

    // ======================================================================= Card
    internal class Card : Panel
    {
        public Color Fill = Color.White;
        public Color Stroke = Theme.Border;
        public int Radius = 12;

        public Card()
        {
            SetStyle(ControlStyles.AllPaintingInWmPaint | ControlStyles.OptimizedDoubleBuffer | ControlStyles.ResizeRedraw | ControlStyles.UserPaint, true);
            BackColor = Color.White;
            Padding = Theme.Pad(20, 18, 20, 18);
        }

        protected override void OnPaintBackground(PaintEventArgs e)
        {
            var g = e.Graphics;
            g.Clear(Theme.BackOf(Parent));
            Theme.Smooth(g);
            using (var path = Theme.Round(new RectangleF(0.5f, 0.5f, Width - 1.5f, Height - 1.5f), Theme.Px(this, Radius)))
            using (var b = new SolidBrush(Fill))
            using (var p = new Pen(Stroke))
            {
                g.FillPath(b, path);
                if (Stroke.A > 0) g.DrawPath(p, path);
            }
        }
    }

    /// <summary>Card na kusang tumataas/lumiliit ayon sa laman nitong naka-Dock=Top.</summary>
    internal sealed class AutoCard : Card
    {
        protected override void OnLayout(LayoutEventArgs e)
        {
            base.OnLayout(e);
            int h = Padding.Vertical;
            foreach (Control c in Controls) if (c.Visible && c.Dock == DockStyle.Top) h += c.Height;
            if (Height != h) Height = h;
        }
    }

    // ======================================================================= Pill (status)
    internal sealed class Pill : Control
    {
        private string kind = "neutral";
        public bool Dot = true;

        public Pill(string text = "", string kind = "neutral")
        {
            SetStyle(ControlStyles.UserPaint | ControlStyles.AllPaintingInWmPaint | ControlStyles.OptimizedDoubleBuffer | ControlStyles.SupportsTransparentBackColor, true);
            Font = Theme.SmallBold; BackColor = Color.Transparent; Margin = Theme.Pad(6, 0, 0, 0);
            Set(text, kind);
        }

        public void Set(string text, string k)
        {
            Text = text; kind = k ?? "neutral";
            var w = TextRenderer.MeasureText(text ?? "", Font).Width + Theme.S(Dot ? 30 : 20);
            Size = new Size(w, Math.Max(Theme.S(24), Font.Height + 8));
            Invalidate();
        }

        protected override void OnPaint(PaintEventArgs e)
        {
            var g = e.Graphics;
            g.Clear(Theme.BackOf(Parent));
            Theme.Smooth(g);
            var (fg, bg) = Theme.Kind(kind);
            using (var path = Theme.Round(new RectangleF(0, 0, Width - 1, Height - 1), (Height - 1) / 2f))
            using (var b = new SolidBrush(bg)) g.FillPath(b, path);
            int x = 10;
            if (Dot)
            {
                int d = Theme.Px(this, 7);
                using (var b = new SolidBrush(fg)) g.FillEllipse(b, x, (Height - d) / 2f, d, d);
                x += d + 6;
            }
            TextRenderer.DrawText(g, Text, Font, new Rectangle(x, 0, Width - x, Height), fg,
                TextFormatFlags.VerticalCenter | TextFormatFlags.NoPrefix | TextFormatFlags.SingleLine);
        }
    }

    // ======================================================================= Progress bar
    internal sealed class KProgress : Control
    {
        private int value;
        private bool marquee;
        private float pos;
        private readonly Timer timer = new Timer { Interval = 16 };

        public KProgress()
        {
            SetStyle(ControlStyles.UserPaint | ControlStyles.AllPaintingInWmPaint | ControlStyles.OptimizedDoubleBuffer | ControlStyles.ResizeRedraw | ControlStyles.SupportsTransparentBackColor, true);
            Height = Theme.S(8); BackColor = Color.Transparent;
            timer.Tick += (s, e) => { pos += 0.012f; if (pos > 1.3f) pos = -0.3f; Invalidate(); };
        }

        public int Value { get => value; set { this.value = Math.Max(0, Math.Min(100, value)); Invalidate(); } }
        public bool Marquee
        {
            get => marquee;
            set { marquee = value; if (value) { pos = -0.3f; timer.Start(); } else timer.Stop(); Invalidate(); }
        }

        protected override void Dispose(bool disposing) { if (disposing) timer.Dispose(); base.Dispose(disposing); }

        protected override void OnPaint(PaintEventArgs e)
        {
            var g = e.Graphics;
            g.Clear(Theme.BackOf(Parent));
            Theme.Smooth(g);
            float h = Height - 1, rad = h / 2f;
            using (var track = Theme.Round(new RectangleF(0, 0, Width - 1, h), rad))
            using (var b = new SolidBrush(Theme.Border)) g.FillPath(b, track);
            RectangleF fill;
            if (marquee) { float w = Width * 0.3f; fill = new RectangleF(pos * Width, 0, w, h); }
            else fill = new RectangleF(0, 0, (Width - 1) * value / 100f, h);
            if (fill.Width < 1) return;
            var old = g.Clip;
            g.SetClip(new RectangleF(0, 0, Width, Height));
            using (var path = Theme.Round(fill, rad))
            using (var lb = new LinearGradientBrush(new RectangleF(0, 0, Width, Height), Theme.Primary, Theme.Accent, LinearGradientMode.Horizontal))
                g.FillPath(lb, path);
            g.Clip = old;
        }
    }

    // ======================================================================= Toggle switch
    internal sealed class KToggle : CheckBox
    {
        private bool hover;
        public string Description { get; set; }

        public KToggle(string text, string description = null, bool on = true)
        {
            SetStyle(ControlStyles.UserPaint | ControlStyles.AllPaintingInWmPaint | ControlStyles.OptimizedDoubleBuffer | ControlStyles.ResizeRedraw | ControlStyles.SupportsTransparentBackColor, true);
            Text = text; Description = description; Checked = on;
            AutoSize = false; Cursor = Cursors.Hand; Font = Theme.BodyBold; BackColor = Color.Transparent;
            Height = Theme.S(string.IsNullOrEmpty(description) ? 30 : 48);
        }

        protected override void OnMouseEnter(EventArgs e) { hover = true; Invalidate(); base.OnMouseEnter(e); }
        protected override void OnMouseLeave(EventArgs e) { hover = false; Invalidate(); base.OnMouseLeave(e); }
        protected override void OnCheckedChanged(EventArgs e) { Invalidate(); base.OnCheckedChanged(e); }

        protected override void OnPaint(PaintEventArgs e)
        {
            var g = e.Graphics;
            g.Clear(Theme.BackOf(Parent));
            Theme.Smooth(g);
            int tw = Theme.Px(this, 38), th = Theme.Px(this, 22);
            int top = string.IsNullOrEmpty(Description) ? (Height - th) / 2 : Theme.Px(this, 3);
            var track = new RectangleF(0.5f, top + 0.5f, tw, th);
            Color on = Enabled ? Theme.Primary : Theme.BorderStrong;
            Color off = Enabled ? (hover ? Theme.Soft : Theme.BorderStrong) : Theme.Border;
            using (var path = Theme.Round(track, th / 2f))
            using (var b = new SolidBrush(Checked ? on : off)) g.FillPath(b, path);
            int k = th - Theme.Px(this, 6);
            float kx = Checked ? track.Right - k - Theme.Px(this, 3) : track.X + Theme.Px(this, 3);
            using (var b = new SolidBrush(Color.White)) g.FillEllipse(b, kx, top + (th - k) / 2f + 0.5f, k, k);

            int x = tw + Theme.Px(this, 12);
            var tf = TextFormatFlags.NoPrefix | TextFormatFlags.EndEllipsis | TextFormatFlags.SingleLine;
            if (string.IsNullOrEmpty(Description))
                TextRenderer.DrawText(g, Text, Theme.Body, new Rectangle(x, 0, Width - x, Height), Enabled ? Theme.Text : Theme.Soft, tf | TextFormatFlags.VerticalCenter);
            else
            {
                TextRenderer.DrawText(g, Text, Font, new Rectangle(x, Theme.Px(this, 2), Width - x, Theme.Px(this, 20)), Enabled ? Theme.Text : Theme.Soft, tf);
                TextRenderer.DrawText(g, Description, Theme.Small, new Rectangle(x, Theme.Px(this, 23), Width - x, Theme.Px(this, 20)), Theme.Muted, tf);
            }
        }
    }

    // ======================================================================= Input
    internal sealed class KInput : Panel
    {
        public readonly TextBox Box = new TextBox();
        private readonly Label ph;
        private bool focused;

        [DllImport("user32.dll", CharSet = CharSet.Unicode)]
        private static extern IntPtr SendMessage(IntPtr h, int msg, IntPtr w, string l);

        public KInput(string placeholder = "", bool multiline = false)
        {
            SetStyle(ControlStyles.AllPaintingInWmPaint | ControlStyles.OptimizedDoubleBuffer | ControlStyles.ResizeRedraw | ControlStyles.UserPaint, true);
            BackColor = Color.White;
            Padding = multiline ? Theme.Pad(12, 10, 8, 8) : Theme.Pad(12, 9, 10, 6);
            Height = Theme.S(multiline ? 112 : 38);
            Box.BorderStyle = BorderStyle.None; Box.Font = Theme.Body; Box.BackColor = Color.White;
            Box.ForeColor = Theme.Text; Box.Dock = DockStyle.Fill;
            if (multiline) { Box.Multiline = true; Box.AcceptsReturn = true; Box.ScrollBars = ScrollBars.Vertical; Box.WordWrap = true; }
            Controls.Add(Box);
            Box.GotFocus += (s, e) => { focused = true; Invalidate(); };
            Box.LostFocus += (s, e) => { focused = false; Invalidate(); };
            Click += (s, e) => Box.Focus();

            if (multiline && placeholder != "")
            {
                ph = new Label { Text = placeholder, ForeColor = Theme.Soft, Font = Theme.Body, AutoSize = true, BackColor = Color.White, Location = new Point(1, 1), Cursor = Cursors.IBeam };
                ph.Click += (s, e) => Box.Focus();
                Box.Controls.Add(ph);
                Box.TextChanged += (s, e) => ph.Visible = Box.TextLength == 0;
            }
            else if (placeholder != "")
                Box.HandleCreated += (s, e) => SendMessage(Box.Handle, 0x1501, (IntPtr)1, placeholder);   // EM_SETCUEBANNER
        }

        public override string Text { get => Box.Text; set => Box.Text = value; }
        public bool ReadOnly { get => Box.ReadOnly; set { Box.ReadOnly = value; Box.BackColor = value ? Theme.Sidebar : Color.White; BackColor = Box.BackColor; Invalidate(); } }

        protected override void OnEnabledChanged(EventArgs e) { base.OnEnabledChanged(e); Invalidate(); }

        protected override void OnPaintBackground(PaintEventArgs e)
        {
            var g = e.Graphics;
            g.Clear(Theme.BackOf(Parent));
            Theme.Smooth(g);
            using (var path = Theme.Round(new RectangleF(0.5f, 0.5f, Width - 1.5f, Height - 1.5f), Theme.Px(this, 8)))
            using (var b = new SolidBrush(Box.BackColor))
            using (var p = new Pen(focused ? Theme.Primary : Theme.BorderStrong, focused ? 1.6f : 1f))
            {
                g.FillPath(b, path);
                g.DrawPath(p, path);
            }
        }
    }

    // ======================================================================= Sidebar button
    internal sealed class NavButton : Control
    {
        private bool hover, selected;
        public readonly string Glyph;
        public readonly string Key;

        public NavButton(string key, string text, string glyph)
        {
            SetStyle(ControlStyles.UserPaint | ControlStyles.AllPaintingInWmPaint | ControlStyles.OptimizedDoubleBuffer | ControlStyles.ResizeRedraw, true);
            Key = key; Text = text; Glyph = glyph; Height = Theme.S(42); Cursor = Cursors.Hand; Font = Theme.Body;
            TabStop = true;
        }

        public bool Selected { get => selected; set { selected = value; Invalidate(); } }
        protected override void OnMouseEnter(EventArgs e) { hover = true; Invalidate(); base.OnMouseEnter(e); }
        protected override void OnMouseLeave(EventArgs e) { hover = false; Invalidate(); base.OnMouseLeave(e); }
        protected override void OnKeyDown(KeyEventArgs e) { if (e.KeyCode == Keys.Enter || e.KeyCode == Keys.Space) OnClick(EventArgs.Empty); base.OnKeyDown(e); }

        protected override void OnPaint(PaintEventArgs e)
        {
            var g = e.Graphics;
            g.Clear(Theme.BackOf(Parent));
            Theme.Smooth(g);
            var r = new RectangleF(0.5f, 2.5f, Width - 1.5f, Height - 5.5f);
            if (selected || hover)
                using (var path = Theme.Round(r, Theme.Px(this, 8)))
                using (var b = new SolidBrush(selected ? Theme.PrimarySoft : Color.FromArgb(0xEE, 0xF2, 0xF7))) g.FillPath(b, path);
            if (selected)
                using (var path = Theme.Round(new RectangleF(0, Height * 0.3f, Theme.Px(this, 3), Height * 0.4f), 1.5f))
                using (var b = new SolidBrush(Theme.Primary)) g.FillPath(b, path);
            var fg = selected ? Theme.Primary : Theme.Text;
            using (var gf = Theme.Icon(11f)) Theme.Glyph(g, Glyph, gf, selected ? Theme.Primary : Theme.Muted, new Rectangle(Theme.Px(this, 10), 0, Theme.Px(this, 26), Height));
            TextRenderer.DrawText(g, Text, selected ? Theme.BodyBold : Theme.Body,
                new Rectangle(Theme.Px(this, 44), 0, Width - Theme.Px(this, 48), Height), fg,
                TextFormatFlags.VerticalCenter | TextFormatFlags.NoPrefix | TextFormatFlags.EndEllipsis | TextFormatFlags.SingleLine);
        }
    }

    // ======================================================================= Action card (maintenance)
    internal sealed class ActionCard : Control
    {
        private bool hover;
        public readonly string Glyph, Title, Desc;
        public readonly bool Danger;

        public ActionCard(string glyph, string title, string desc, bool danger = false)
        {
            SetStyle(ControlStyles.UserPaint | ControlStyles.AllPaintingInWmPaint | ControlStyles.OptimizedDoubleBuffer | ControlStyles.ResizeRedraw, true);
            Glyph = glyph; Title = title; Desc = desc; Danger = danger;
            Height = Theme.S(74); Cursor = Cursors.Hand; TabStop = true;
        }

        protected override void OnMouseEnter(EventArgs e) { hover = true; Invalidate(); base.OnMouseEnter(e); }
        protected override void OnMouseLeave(EventArgs e) { hover = false; Invalidate(); base.OnMouseLeave(e); }
        protected override void OnKeyDown(KeyEventArgs e) { if (e.KeyCode == Keys.Enter || e.KeyCode == Keys.Space) OnClick(EventArgs.Empty); base.OnKeyDown(e); }
        protected override void OnEnabledChanged(EventArgs e) { Invalidate(); base.OnEnabledChanged(e); }

        protected override void OnPaint(PaintEventArgs e)
        {
            var g = e.Graphics;
            g.Clear(Theme.BackOf(Parent));
            Theme.Smooth(g);
            var accent = Danger ? Theme.Danger : Theme.Primary;
            var r = new RectangleF(0.5f, 0.5f, Width - 1.5f, Height - 7.5f);
            using (var path = Theme.Round(r, Theme.Px(this, 12)))
            using (var b = new SolidBrush(hover && Enabled ? (Danger ? Color.FromArgb(0xFF, 0xF7, 0xF7) : Theme.PrimarySofter) : Color.White))
            using (var p = new Pen(hover && Enabled ? accent : Theme.Border))
            {
                g.FillPath(b, path);
                g.DrawPath(p, path);
            }
            int ic = Theme.Px(this, 40);
            var icr = new Rectangle(Theme.Px(this, 16), (int)(r.Height - ic) / 2, ic, ic);
            using (var b = new SolidBrush(Danger ? Theme.DangerBg : Theme.PrimarySoft)) g.FillEllipse(b, icr);
            using (var gf = Theme.Icon(13f)) Theme.Glyph(g, Glyph, gf, Enabled ? accent : Theme.Soft, icr);
            int x = icr.Right + Theme.Px(this, 14);
            var tf = TextFormatFlags.NoPrefix | TextFormatFlags.EndEllipsis | TextFormatFlags.SingleLine;
            TextRenderer.DrawText(g, Title, Theme.BodyBold, new Rectangle(x, (int)(r.Height / 2) - Theme.Px(this, 20), Width - x - 40, Theme.Px(this, 20)), Enabled ? (Danger ? Theme.Danger : Theme.Text) : Theme.Soft, tf);
            TextRenderer.DrawText(g, Desc, Theme.Small, new Rectangle(x, (int)(r.Height / 2) + 1, Width - x - 40, Theme.Px(this, 20)), Theme.Muted, tf);
            using (var gf = Theme.Icon(9f)) Theme.Glyph(g, Theme.GChevron, gf, hover ? accent : Theme.Soft, new Rectangle(Width - Theme.Px(this, 36), 0, Theme.Px(this, 20), (int)r.Height));
        }
    }

    // ======================================================================= Feature row (welcome)
    internal sealed class FeatureRow : Control
    {
        private readonly string glyph, title, desc;
        public FeatureRow(string glyph, string title, string desc)
        {
            SetStyle(ControlStyles.UserPaint | ControlStyles.AllPaintingInWmPaint | ControlStyles.OptimizedDoubleBuffer | ControlStyles.ResizeRedraw | ControlStyles.SupportsTransparentBackColor, true);
            this.glyph = glyph; this.title = title; this.desc = desc; Height = Theme.S(58); BackColor = Color.Transparent;
        }
        protected override void OnPaint(PaintEventArgs e)
        {
            var g = e.Graphics;
            g.Clear(Theme.BackOf(Parent));
            Theme.Smooth(g);
            int ic = Theme.Px(this, 36);
            var icr = new Rectangle(0, Theme.Px(this, 6), ic, ic);
            using (var path = Theme.Round(icr, Theme.Px(this, 10)))
            using (var b = new SolidBrush(Theme.PrimarySoft)) g.FillPath(b, path);
            using (var gf = Theme.Icon(12f)) Theme.Glyph(g, glyph, gf, Theme.Primary, icr);
            int x = ic + Theme.Px(this, 14);
            var tf = TextFormatFlags.NoPrefix | TextFormatFlags.EndEllipsis | TextFormatFlags.SingleLine;
            TextRenderer.DrawText(g, title, Theme.BodyBold, new Rectangle(x, Theme.Px(this, 5), Width - x, Theme.Px(this, 20)), Theme.Text, tf);
            TextRenderer.DrawText(g, desc, Theme.Small, new Rectangle(x, Theme.Px(this, 26), Width - x, Theme.Px(this, 20)), Theme.Muted, tf);
        }
    }

    // ======================================================================= Hero icon (malaking bilog na may glyph)
    internal sealed class HeroIcon : Control
    {
        private string glyph = Theme.GCheck, kind = "ok";
        public HeroIcon(int size = 64)
        {
            SetStyle(ControlStyles.UserPaint | ControlStyles.AllPaintingInWmPaint | ControlStyles.OptimizedDoubleBuffer | ControlStyles.SupportsTransparentBackColor, true);
            Size = Theme.Sz(size, size); BackColor = Color.Transparent;
        }
        public void Set(string g, string k) { glyph = g; kind = k; Invalidate(); }
        protected override void OnPaint(PaintEventArgs e)
        {
            var g = e.Graphics;
            g.Clear(Theme.BackOf(Parent));
            Theme.Smooth(g);
            var (fg, bg) = Theme.Kind(kind);
            var r = new Rectangle(0, 0, Width - 1, Height - 1);
            using (var b = new SolidBrush(bg)) g.FillEllipse(b, r);
            using (var gf = Theme.Icon(Height * 0.28f)) Theme.Glyph(g, glyph, gf, fg, r);
        }
    }

    // ======================================================================= Step list (wizard)
    internal sealed class StepList : Control
    {
        private string[] steps = new string[0];
        private int current;

        public StepList()
        {
            SetStyle(ControlStyles.UserPaint | ControlStyles.AllPaintingInWmPaint | ControlStyles.OptimizedDoubleBuffer | ControlStyles.ResizeRedraw | ControlStyles.SupportsTransparentBackColor, true);
            BackColor = Color.Transparent;
        }

        public void Set(string[] s, int cur) { steps = s; current = cur; Height = Theme.Px(this, 46) * s.Length; Invalidate(); }

        protected override void OnPaint(PaintEventArgs e)
        {
            var g = e.Graphics;
            Theme.Smooth(g);
            int row = Theme.Px(this, 46), d = Theme.Px(this, 26);
            for (int i = 0; i < steps.Length; i++)
            {
                int y = i * row;
                var c = new Rectangle(1, y + 2, d, d);
                if (i < steps.Length - 1)
                    using (var p = new Pen(Color.FromArgb(i < current ? 150 : 60, Color.White), 1.5f))
                        g.DrawLine(p, c.X + d / 2f, c.Bottom + 3, c.X + d / 2f, y + row + 1);
                if (i < current)
                {
                    using (var b = new SolidBrush(Color.White)) g.FillEllipse(b, c);
                    using (var gf = Theme.Icon(8.5f)) Theme.Glyph(g, Theme.GCheck, gf, Theme.Primary, c);
                }
                else if (i == current)
                {
                    using (var b = new SolidBrush(Color.White)) g.FillEllipse(b, c);
                    TextRenderer.DrawText(g, (i + 1).ToString(), Theme.SmallBold, c, Theme.Primary, TextFormatFlags.HorizontalCenter | TextFormatFlags.VerticalCenter);
                }
                else
                {
                    using (var p = new Pen(Color.FromArgb(110, Color.White), 1.5f)) g.DrawEllipse(p, c);
                    TextRenderer.DrawText(g, (i + 1).ToString(), Theme.Small, c, Color.FromArgb(170, 200, 210, 235), TextFormatFlags.HorizontalCenter | TextFormatFlags.VerticalCenter);
                }
                var col = i == current ? Color.White : i < current ? Color.FromArgb(225, 232, 245) : Color.FromArgb(160, 180, 205);
                TextRenderer.DrawText(g, steps[i], i == current ? Theme.BodyBold : Theme.Body,
                    new Rectangle(d + Theme.Px(this, 14), y + 2, Width - d - 16, d), col,
                    TextFormatFlags.VerticalCenter | TextFormatFlags.NoPrefix | TextFormatFlags.SingleLine);
            }
        }
    }

    // ======================================================================= Gradient panel (wizard sidebar)
    internal sealed class GradientPanel : Panel
    {
        public GradientPanel()
        {
            SetStyle(ControlStyles.AllPaintingInWmPaint | ControlStyles.OptimizedDoubleBuffer | ControlStyles.ResizeRedraw | ControlStyles.UserPaint, true);
            BackColor = Theme.Primary;
        }

        protected override void OnPaintBackground(PaintEventArgs e)
        {
            var g = e.Graphics;
            if (Width <= 0 || Height <= 0) return;
            using (var b = new LinearGradientBrush(ClientRectangle, Theme.Primary, Theme.PrimaryDeep, LinearGradientMode.Vertical)) g.FillRectangle(b, ClientRectangle);
            Theme.Smooth(g);
            using (var b = new SolidBrush(Color.FromArgb(14, Color.White)))
            {
                g.FillEllipse(b, Width - Width * 0.55f, Height - Width * 0.62f, Width * 1.1f, Width * 1.1f);
                g.FillEllipse(b, -Width * 0.35f, Height * 0.42f, Width * 0.7f, Width * 0.7f);
            }
        }
    }

    // ======================================================================= Divider line
    internal sealed class Line : Control
    {
        public Line() { Height = 1; BackColor = Theme.Divider; }
    }
}

// ============================================================================
//  THEME
//  ANO ITO : Kulay, font at drawing helper ng Koppel PC Monitor (navy ng Koppel,
//            pareho sa PC Inventory page ng ITSM).
// ============================================================================
using System;
using System.Drawing;
using System.Drawing.Drawing2D;
using System.Drawing.Text;
using System.Windows.Forms;

namespace Koppel.PcMonitor
{
    internal static class Theme
    {
        public static Color C(int rgb) => Color.FromArgb(255, (rgb >> 16) & 255, (rgb >> 8) & 255, rgb & 255);

        // Mga kulay
        public static readonly Color Primary = C(0x1E3A8A), PrimaryHover = C(0x2848A6), PrimaryDown = C(0x172E6E), PrimaryDeep = C(0x14204F);
        public static readonly Color Accent = C(0x3B82F6), PrimarySoft = C(0xE7EDF9), PrimarySofter = C(0xF2F5FC);
        public static readonly Color Bg = C(0xF3F5F9), Surface = Color.White, Sidebar = C(0xF8FAFC);
        public static readonly Color Border = C(0xE3E8EF), BorderStrong = C(0xCBD5E1), Divider = C(0xEDF0F5);
        public static readonly Color Text = C(0x0F172A), Muted = C(0x64748B), Soft = C(0x94A3B8);
        public static readonly Color Success = C(0x15803D), SuccessBg = C(0xDCFCE7);
        public static readonly Color Warning = C(0xB45309), WarningBg = C(0xFEF3C7);
        public static readonly Color Danger = C(0xB91C1C), DangerFill = C(0xDC2626), DangerBg = C(0xFEE2E2);
        public static readonly Color Info = C(0x1D4ED8), InfoBg = C(0xDBEAFE);
        public static readonly Color Neutral = C(0x475569), NeutralBg = C(0xF1F5F9);

        // Mga font
        public static readonly Font Body = new Font("Segoe UI", 9.75f);
        public static readonly Font BodyBold = new Font("Segoe UI Semibold", 9.75f);
        public static readonly Font Small = new Font("Segoe UI", 8.75f);
        public static readonly Font SmallBold = new Font("Segoe UI Semibold", 8.75f);
        public static readonly Font H2 = new Font("Segoe UI Semibold", 11.5f);
        public static readonly Font H1 = new Font("Segoe UI Semibold", 16f);
        public static readonly Font Title = new Font("Segoe UI Semibold", 18f);
        public static readonly Font Mono = new Font("Consolas", 9.5f);
        public static Font Icon(float size) => new Font("Segoe MDL2 Assets", size);

        // Mga glyph (Segoe MDL2 Assets - nasa Windows 10 at 11)
        public const string GHome = "", GServer = "", GSettings = "", GHistory = "",
            GInfo = "", GKey = "", GAdd = "", GEdit = "", GDelete = "",
            GSync = "", GRefresh = "", GCheck = "", GWarning = "", GError = "",
            GShield = "", GFolder = "", GGlobe = "", GPc = "", GPower = "",
            GPlay = "", GStop = "", GCopy = "", GChevron = "", GRepair = "",
            GLock = "", GUnlock = "", GEye = "", GClose = "", GBack = "";

        // Scale ayon sa DPI ng screen (system-aware ang app, kaya iisa lang ito)
        public static readonly float Dpi = GetDpi();
        private static float GetDpi()
        {
            try { using (var g = Graphics.FromHwnd(IntPtr.Zero)) return Math.Max(1f, g.DpiX / 96f); }
            catch { return 1f; }
        }
        public static int S(int v) => (int)Math.Round(v * Dpi);
        public static Padding Pad(int all) => new Padding(S(all));
        public static Padding Pad(int l, int t, int r, int b) => new Padding(S(l), S(t), S(r), S(b));
        public static Size Sz(int w, int h) => new Size(S(w), S(h));

        public static int Px(Control c, int v) => (int)Math.Round(v * (c?.DeviceDpi ?? 96) / 96.0);

        /// <summary>Unang hindi-transparent na kulay ng background paakyat sa parents.</summary>
        public static Color BackOf(Control c)
        {
            while (c != null)
            {
                if (c is Card card) return card.Fill;
                if (c.BackColor.A == 255) return c.BackColor;
                c = c.Parent;
            }
            return Bg;
        }

        public static GraphicsPath Round(RectangleF r, float radius)
        {
            var p = new GraphicsPath();
            float d = Math.Min(radius * 2, Math.Min(r.Width, r.Height));
            if (d <= 1) { p.AddRectangle(r); return p; }
            p.AddArc(r.X, r.Y, d, d, 180, 90);
            p.AddArc(r.Right - d, r.Y, d, d, 270, 90);
            p.AddArc(r.Right - d, r.Bottom - d, d, d, 0, 90);
            p.AddArc(r.X, r.Bottom - d, d, d, 90, 90);
            p.CloseFigure();
            return p;
        }

        public static void Smooth(Graphics g)
        {
            g.SmoothingMode = SmoothingMode.AntiAlias;
            g.PixelOffsetMode = PixelOffsetMode.HighQuality;
            g.TextRenderingHint = TextRenderingHint.ClearTypeGridFit;
        }

        public static void Glyph(Graphics g, string glyph, Font f, Color color, Rectangle r)
        {
            TextRenderer.DrawText(g, glyph, f, r, color,
                TextFormatFlags.HorizontalCenter | TextFormatFlags.VerticalCenter | TextFormatFlags.NoPadding | TextFormatFlags.NoPrefix);
        }

        /// <summary>Glyph bilang maliit na larawan (para sa menu ng tray).</summary>
        public static Bitmap GlyphImage(string glyph, Color color, int size = 16)
        {
            var b = new Bitmap(size, size);
            using (var g = Graphics.FromImage(b))
            using (var f = new Font("Segoe MDL2 Assets", size * 0.62f, GraphicsUnit.Pixel))
            using (var br = new SolidBrush(color))
            {
                g.TextRenderingHint = TextRenderingHint.AntiAliasGridFit;
                var sf = new StringFormat { Alignment = StringAlignment.Center, LineAlignment = StringAlignment.Center };
                g.DrawString(glyph, f, br, new RectangleF(0, 0, size, size), sf);
            }
            return b;
        }

        /// <summary>Kulay ayon sa estado: ok / warn / bad / info / neutral.</summary>
        public static (Color fg, Color bg) Kind(string kind)
        {
            switch (kind)
            {
                case "ok": return (Success, SuccessBg);
                case "warn": return (Warning, WarningBg);
                case "bad": return (Danger, DangerBg);
                case "info": return (Info, InfoBg);
                default: return (Neutral, NeutralBg);
            }
        }

        public static Color KindColor(string state) => Kind(KindOf(state)).fg;

        /// <summary>Estado ng server -> kind ng kulay.</summary>
        public static string KindOf(string state)
        {
            switch (state)
            {
                case "ok": return "ok";
                case "unavailable": case "notoken": case "pending": case "off": return "warn";
                case "disabled": return "neutral";
                default: return "bad";
            }
        }
    }
}

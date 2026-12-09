// ============================================================================
//  ASSETS
//  ANO ITO : Mga naka-embed sa exe: Koppel logo, icon, at (kung meron) ang
//            public certificate ng IT Koppel Inc. para sa "Verified publisher".
// ============================================================================
using System.Drawing;
using System.IO;
using System.Reflection;

namespace Koppel.PcMonitor
{
    internal static class Assets
    {
        private static byte[] Res(string name)
        {
            using (var s = Assembly.GetExecutingAssembly().GetManifestResourceStream(name))
            {
                if (s == null) return null;
                var ms = new MemoryStream();
                s.CopyTo(ms);
                return ms.ToArray();
            }
        }

        private static Image logo;
        private static MemoryStream logoStream;      // kailangang buhay habang ginagamit ang Image
        public static Image Logo
        {
            get
            {
                if (logo == null) { logoStream = new MemoryStream(Res("Koppel.png")); logo = Image.FromStream(logoStream); }
                return logo;
            }
        }

        public static Icon AppIcon(int size) => new Icon(new MemoryStream(Res("Koppel.ico")), size, size);

        /// <summary>Koppel icon (favicon ng ITSM) bilang larawan, eksaktong laki.</summary>
        public static Bitmap IconBitmap(int size)
        {
            using (var ic = AppIcon(size))
            using (var src = ic.ToBitmap())
            {
                var b = new Bitmap(size, size);
                using (var g = Graphics.FromImage(b))
                {
                    g.InterpolationMode = System.Drawing.Drawing2D.InterpolationMode.HighQualityBicubic;
                    g.DrawImage(src, 0, 0, size, size);
                }
                return b;
            }
        }

        public static byte[] CodeSignCert => Res("codesign.cer");
    }
}

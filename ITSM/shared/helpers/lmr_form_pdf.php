<?php
/*
 * ============================================================================
 *  IT LMR FORM -> PDF (may signature over printed name)
 * ============================================================================
 *  ANO ITO : Ginagawang PDF ang IT LMR print-out (kapareho ng
 *            admin/ticket/print/print_request.php: header, table ng items +
 *            16 blankong row, footer na PREPARED BY ... DISTRIBUTION, at ang
 *            mga pirma ayon sa signature placement ng IT LMR settings).
 *            Walang PDF library sa server: GD ang gumuguhit ng pahina
 *            (2x), tapos isinisilid ang PNG sa isang-pahinang PDF.
 *  GAMIT   : require_once .../shared/helpers/lmr_form_pdf.php;
 *            $pdf = lmr_form_pdf($conn, 'IT-101143', $withItBox);   // string (PDF) o null
 *  DATA    : request_tb, lmr_approval_tb (la_for_lmrs), la_map(),
 *            uploads/signatures/lmr/, lmr_print_box() (IT box)
 *  OUTPUT  : PDF bytes, o null kapag walang LMR / walang GD.
 * ============================================================================
 */
require_once __DIR__ . '/lmr_approval.php';
require_once __DIR__ . '/lmr_old_unit.php';     // lmr_print_box()

function lmr_form_pdf(mysqli $conn, string $lmrNo, bool $itBox = true, array $extra = []): ?string
{
    $png = lmr_form_png($conn, $lmrNo, $itBox, $wPx, $hPx, $extra);
    return $png === null ? null : lmr_png_to_pdf($png, $wPx, $hPx);
}

/*
 * ---------- Guhit ng form (GD) ----------
 * Lahat ng sukat ay "CSS px" ng print page (lapad 1100), x S = 2 sa larawan.
 */
/*
 * $extra (galing sa Purchasing LMR na ginawa mula sa IT LMR; lmr_form_pa_extra()):
 *   'sigs'  => [['file' => buong path ng PNG, 'name' => pangalan, 'm' => ['x','y','w'] (%)], ...]
 *   'dates' => [column => 'F j, Y']   (2 = Recommended ... 6 = Canvassed approved)
 */
function lmr_form_png(mysqli $conn, string $lmrNo, bool $itBox, ?int &$wPx = null, ?int &$hPx = null, array $extra = []): ?string
{
    if (!function_exists('imagecreatetruecolor')) return null;
    $st = $conn->prepare('SELECT * FROM request_tb WHERE lmr_no = ? ORDER BY request_id ASC');
    $st->bind_param('s', $lmrNo);
    $st->execute();
    $items = $st->get_result()->fetch_all(MYSQLI_ASSOC);
    if (!$items) return null;
    $first = $items[0];
    $created = (!empty($first['date_created']) && strpos((string) $first['date_created'], '0000') !== 0) ? date('F j, Y', strtotime($first['date_created'])) : '';
    $box = $itBox && function_exists('lmr_print_box') ? lmr_print_box($conn, $lmrNo) : [];
    $have = la_for_lmrs($conn, [$lmrNo])[$lmrNo] ?? [];
    $map  = la_map($conn);

    $S = 2; $M = 20;                                   // scale, margin (CSS px)
    $fontR = '/usr/share/fonts/liberation-serif/LiberationSerif-Regular.ttf';
    $fontB = '/usr/share/fonts/liberation-serif/LiberationSerif-Bold.ttf';
    $ttf   = is_file($fontR) && is_file($fontB) && function_exists('imagettftext');

    // Mga column ng items table (kapareho ng print: 5/7/25/7/7/7/7/18 % + IT box)
    $cols = [0, 55, 132, 407, 484, 560, 637, 714, 912, 1100];
    $tW = 1100;

    // ----- sukat ng teksto -----
    $pt = static fn(float $cssPx) => $cssPx * $S * 0.75;            // GD: points @ 96 dpi
    $tw = static function (string $t, float $px, bool $bold = false) use ($ttf, $fontR, $fontB, $pt, $S): float {
        if ($t === '') return 0;
        if (!$ttf) return strlen($t) * 5 / $S * ($px / 8);
        $b = imagettfbbox($pt($px), 0, $bold ? $fontB : $fontR, $t);
        return ($b[2] - $b[0]) / $S;
    };
    $wrap = static function (string $t, float $maxW, float $px) use ($tw): array {
        $out = [];
        foreach (preg_split('/\r\n|\r|\n/', $t) as $para) {
            $line = '';
            foreach (preg_split('/(\s+)/', $para, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) as $w) {
                $try = $line . $w;
                if ($line !== '' && $tw(rtrim($try), $px) > $maxW) { $out[] = rtrim($line); $line = ltrim($w); }
                else $line = $try;
                while ($tw($line, $px) > $maxW && mb_strlen($line) > 1) {      // napakahabang salita: hatiin
                    $n = mb_strlen($line);
                    while ($n > 1 && $tw(mb_substr($line, 0, $n), $px) > $maxW) $n--;
                    $out[] = mb_substr($line, 0, $n);
                    $line = mb_substr($line, $n);
                }
            }
            $out[] = rtrim($line);
        }
        return $out ?: [''];
    };

    // ----- taas ng bawat item row (lumalaki kapag mahaba ang teksto) -----
    $fs = 8; $lh = 10;
    $cells = [];
    foreach ($items as $i => $it) {
        $vals = [(string) ($i + 1), (string) $it['item'], (string) $it['description'], (string) $it['quantity'], (string) $it['UoM'], '',
                 (string) $it['date_needed'], (string) $it['remarks'], $itBox ? (string) ($box[(int) $it['request_id']] ?? '') : ''];
        $lines = []; $h = 20;
        foreach ($vals as $c => $v) {
            $pad = in_array($c, [2, 7, 8], true) ? 5 : 2;
            $lines[$c] = $wrap($v, $cols[$c + 1] - $cols[$c] - $pad * 2, $fs);
            $h = max($h, count($lines[$c]) * $lh + 6);
        }
        $cells[] = ['lines' => $lines, 'h' => $h];
    }
    $headTop = 180; $headH = 15;
    $rowsH = array_sum(array_column($cells, 'h')) + 16 * 20;
    $footTop = $headTop + $headH + $rowsH;
    $footH = [20, 65, 20];
    $pageH = max(850, $footTop + array_sum($footH) + 40);      // landscape (11 x 8.5 in) na proporsyon man lang

    $W = ($tW + 2 * $M) * $S; $H = $pageH * $S;
    $H = max($H, (int) round($W * 8.5 / 11));
    $im = imagecreatetruecolor($W, $H);
    imagealphablending($im, true);
    $white = imagecolorallocate($im, 255, 255, 255);
    $black = imagecolorallocate($im, 0, 0, 0);
    imagefilledrectangle($im, 0, 0, $W, $H, $white);
    imagesetthickness($im, 1);

    $X = static fn(float $x) => (int) round(($x + $M) * $S);
    $Y = static fn(float $y) => (int) round(($y + $M) * $S);
    $text = static function (float $x, float $baseline, string $t, float $px = 8, bool $bold = false) use ($im, $black, $ttf, $fontR, $fontB, $pt, $X, $Y) {
        if ($t === '') return;
        if ($ttf) imagettftext($im, $pt($px), 0, $X($x), $Y($baseline), $black, $bold ? $fontB : $fontR, $t);
        else imagestring($im, 3, $X($x), $Y($baseline) - 12, $t, $black);
    };
    $center = static function (float $x1, float $x2, float $baseline, string $t, float $px = 8, bool $bold = false) use ($text, $tw) {
        $text(($x1 + $x2) / 2 - $tw($t, $px, $bold) / 2, $baseline, $t, $px, $bold);
    };
    $hline = static fn(float $x1, float $x2, float $y) => imageline($im, $X($x1), $Y($y), $X($x2), $Y($y), $black);
    $vline = static fn(float $x, float $y1, float $y2) => imageline($im, $X($x), $Y($y1), $X($x), $Y($y2), $black);
    $under = static function (float $x, float $baseline, string $t, float $px = 8) use ($text, $tw, $hline) {
        $text($x, $baseline, $t, $px);
        $hline($x, $x + $tw($t, $px), $baseline + 1.5);
    };
    $up = static fn(string $s) => mb_strtoupper($s, 'UTF-8');

    // ----- HEADER -----
    $text(23, 76, 'Koppel, Inc');
    $center(367, 733, 66, 'LOCAL MATERIALS REQUISITION', 13, true);
    $text(23, 104, 'REQUISITIONING DEPT:');      $under(132, 104, $up((string) $first['department']));
    $text(23, 132, 'REQUESTOR:');                $under(100, 132, $up((string) $first['requestor']));
    $text(772, 104, 'LMR NO:');                  $under(823, 104, $up((string) $first['lmr_no']));
    $text(772, 132, 'DATE:');                    $under(821, 132, $up($created));
    $text(772, 160, 'P.0. NO:');                 $hline(820, 932, 161);

    // ----- ITEMS TABLE -----
    $heads = ['ITEM NO', 'ITEM', 'DESCRIPTION', 'QTY', 'UoM', 'PRICE', 'DATE NEEDED', 'REMARKS', ''];
    $last = $itBox ? 9 : 8;
    $right = $cols[$last];
    $bottom = $footTop;
    $hline(0, $right, $headTop);
    $hline(0, $right, $headTop + $headH);
    foreach ($heads as $c => $t) if ($c < $last) $center($cols[$c], $cols[$c + 1], $headTop + 11, $t, 8, true);
    // patayong guhit: ang IT box (huling column) ay walang guhit sa loob, border lang sa labas
    for ($c = 0; $c <= $last; $c++) $vline($cols[$c], $headTop, $bottom);
    $y = $headTop + $headH;
    foreach ($cells as $row) {
        foreach ($row['lines'] as $c => $lines) {
            if ($c >= $last) continue;
            foreach ($lines as $n => $ln) {
                $base = $y + 13 + $n * $lh;
                if (in_array($c, [2, 7, 8], true)) $text($cols[$c] + 5, $base, $ln);
                else $center($cols[$c], $cols[$c + 1], $base, $ln);
            }
        }
        if ($itBox && isset($row['lines'][8])) foreach ($row['lines'][8] as $n => $ln) $text($cols[8] + 5, $y + 13 + $n * $lh, $ln);
        $y += $row['h'];
        $hline(0, $cols[8], $y);
    }
    for ($i = 0; $i < 16; $i++) { $y += 20; $hline(0, $cols[8], $y); }
    if ($itBox) $hline($cols[8], $right, $bottom);

    // ----- FOOTER (PREPARED BY ... DISTRIBUTION) -----
    $fc = [0, 135, 250, 364, 479, 623, 768, 912, 1100];
    $fl = ['PREPARED BY:', 'CHECKED BY:', 'RECOMMENDED BY:', 'NOTED BY:', 'APPROVED BY:', 'CANVASSED BY:', 'CANVASSED APPROVED BY:', 'DISTRIBUTION'];
    $fy = [$footTop, $footTop + $footH[0], $footTop + $footH[0] + $footH[1], $footTop + array_sum($footH)];
    foreach ($fy as $yy) $hline(0, 1100, $yy);
    foreach ($fc as $xx) $vline($xx, $footTop, $fy[3]);
    foreach ($fl as $c => $t) $center($fc[$c], $fc[$c + 1], $footTop + 14, $t);
    $center($fc[7], $fc[8], $fy[1] + 30, 'Original Copy (Purchasing Dept.)');
    $center($fc[7], $fc[8], $fy[1] + 42, 'Duplicate Copy (Requititioning Dept)');
    $dPre = isset($have['pre']) ? date('F j, Y', strtotime($have['pre']['at'])) : $created;
    $dSup = isset($have['sup']) ? date('F j, Y', strtotime($have['sup']['at'])) : '';
    $text(4, $fy[2] + 14, 'Date:' . $dPre);
    $text($fc[1] + 5, $fy[2] + 14, 'Date' . ($dSup !== '' ? ':' . $dSup : ''));
    for ($c = 2; $c <= 6; $c++) $text($fc[$c] + 5, $fy[2] + 14, 'Date' . (!empty($extra['dates'][$c]) ? ':' . $extra['dates'][$c] : ''));

    // ----- MGA PIRMA (signature over printed name; lugar = IT LMR settings) -----
    $wrapH = array_sum($footH);
    $sigList = [];
    foreach (la_stages() as $k => $s) {
        $a = $have[$k] ?? null;
        if ($a) $sigList[] = ['file' => la_sig_dir() . basename($a['file']), 'name' => (string) $a['name'], 'm' => $map[$k]];
    }
    foreach ($extra['sigs'] ?? [] as $x) $sigList[] = $x;             // pirma ng Purchasing (iisang lugar sa form)
    foreach ($sigList as $a) {
        $m = $a['m'];
        $bx = $m['x'] / 100 * 1100; $by = $footTop + $m['y'] / 100 * $wrapH; $bw = $m['w'] / 100 * 1100;
        $imgH = 0;
        $f = (string) $a['file'];
        $sig = is_file($f) ? @imagecreatefrompng($f) : false;
        if ($sig) {
            $sw = imagesx($sig); $sh = imagesy($sig);
            $dw = $bw; $dh = $sh * $bw / max(1, $sw);
            if ($dh > 48) { $dw = $dw * 48 / $dh; $dh = 48; }            // max-height 48px, contain
            $imgH = $dh;
            // paliitin muna sa transparent na canvas (diretsong resample sa puting pahina = abong kahon)
            $tw2 = max(1, (int) round($dw * $S)); $th2 = max(1, (int) round($dh * $S));
            $tmp = imagecreatetruecolor($tw2, $th2);
            imagealphablending($tmp, false);
            imagesavealpha($tmp, true);
            imagefilledrectangle($tmp, 0, 0, $tw2, $th2, imagecolorallocatealpha($tmp, 255, 255, 255, 127));
            imagecopyresampled($tmp, $sig, 0, 0, 0, 0, $tw2, $th2, $sw, $sh);
            $clear = imagecolorallocatealpha($tmp, 255, 255, 255, 127);
            for ($py = 0; $py < $th2; $py++) for ($px = 0; $px < $tw2; $px++) {
                if (((imagecolorat($tmp, $px, $py) >> 24) & 127) >= 118) imagesetpixel($tmp, $px, $py, $clear);   // halos walang laman -> transparent
            }
            imagealphablending($im, true);
            imagecopy($im, $tmp, $X($bx + ($bw - $dw) / 2), $Y($by), 0, 0, $tw2, $th2);
            imagedestroy($tmp);
            imagedestroy($sig);
        } else {
            $imgH = 30;
        }
        $nameTop = $by + $imgH - 10;                                     // margin-bottom: -10px
        $name = (string) $a['name'];
        while ($name !== '' && $tw($name, 8) > $bw) $name = mb_substr($name, 0, -1);
        $center($bx, $bx + $bw, $nameTop + 8, $name);
    }

    ob_start();
    imagepng($im, null, 6);
    $png = (string) ob_get_clean();
    imagedestroy($im);
    $wPx = $W; $hPx = $H;
    return $png;
}

/*
 * ---------- PNG -> isang-pahinang PDF ----------
 * Isinisilid ang IDAT ng PNG (FlateDecode + PNG predictor), kaya malinaw.
 * Lapad ng pahina = 792 pt (11 in); taas ayon sa larawan.
 */
function lmr_png_to_pdf(string $png, int $w, int $h, int $pageW = 792): ?string
{
    if (substr($png, 0, 8) !== "\x89PNG\r\n\x1a\n") return null;
    $p = 8; $idat = ''; $ihdr = null;
    while ($p + 8 <= strlen($png)) {
        $len = unpack('N', substr($png, $p, 4))[1];
        $type = substr($png, $p + 4, 4);
        $data = substr($png, $p + 8, $len);
        if ($type === 'IHDR') $ihdr = unpack('Nw/Nh/Cbits/Ccolor/Ccomp/Cfilter/Cinterlace', $data);
        elseif ($type === 'IDAT') $idat .= $data;
        elseif ($type === 'IEND') break;
        $p += 12 + $len;
    }
    if (!$ihdr || $ihdr['bits'] !== 8 || $ihdr['interlace'] !== 0 || $ihdr['color'] !== 2) return null;
    $pageH = round($pageW * $h / $w, 2);
    $objs = [];
    $objs[] = '<< /Type /Catalog /Pages 2 0 R >>';
    $objs[] = '<< /Type /Pages /Kids [3 0 R] /Count 1 >>';
    $objs[] = "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 $pageW $pageH] /Resources << /XObject << /Im0 4 0 R >> >> /Contents 5 0 R >>";
    $objs[] = "<< /Type /XObject /Subtype /Image /Width $w /Height $h /ColorSpace /DeviceRGB /BitsPerComponent 8 /Filter /FlateDecode"
            . " /DecodeParms << /Predictor 15 /Colors 3 /BitsPerComponent 8 /Columns $w >> /Length " . strlen($idat) . " >>\nstream\n" . $idat . "\nendstream";
    $content = "q $pageW 0 0 $pageH 0 0 cm /Im0 Do Q";
    $objs[] = '<< /Length ' . strlen($content) . " >>\nstream\n" . $content . "\nendstream";

    $out = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
    $offs = [];
    foreach ($objs as $i => $o) {
        $offs[] = strlen($out);
        $out .= ($i + 1) . " 0 obj\n" . $o . "\nendobj\n";
    }
    $xref = strlen($out);
    $out .= "xref\n0 " . (count($objs) + 1) . "\n0000000000 65535 f \n";
    foreach ($offs as $o) $out .= sprintf("%010d 00000 n \n", $o);
    $out .= "trailer\n<< /Size " . (count($objs) + 1) . " /Root 1 0 R >>\nstartxref\n$xref\n%%EOF";
    return $out;
}

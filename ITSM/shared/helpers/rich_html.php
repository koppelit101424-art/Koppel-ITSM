<?php
/*
 * ============================================================================
 *  LIGTAS NA FORMATTED TEXT
 * ============================================================================
 *  ANO ITO : Iisang panglinis ng HTML na galing sa formatting toolbar
 *            (Announcements at Change Logs). Walang database, walang session.
 *  GAMIT   : require_once __DIR__ . '/rich_html.php';  an_clean_html($html)
 *  DATA    : HTML string
 *  OUTPUT  : Ligtas na HTML string
 * ============================================================================
 */

/*
 * ====================================================================
 *  AN_CLEAN_HTML
 * ====================================================================
 *  ANO ITO : Nililinis ang HTML ng formatted message para LIGTAS ipakita.
 *            Pinapayagan lang: talata, bold, italic, underline, strike,
 *            highlight, heading, subheading, bullet / numbered list,
 *            quote, link (http / https / mailto), divider, line break.
 *            Ibang tag: tinatanggal ang tag pero naiiwan ang text.
 *            script / style / iframe / form ...: buong tanggal.
 *            Kusang nagiging link ang URL na plain text.
 *  GAMIT   : $safe = an_clean_html($_POST['body']);
 *  DATA    : HTML string (mula sa editor ng composer)
 *  OUTPUT  : Malinis na HTML string ('' kapag walang laman)
 * ====================================================================
 */
function an_clean_html(string $html, ?array $dir = null) {
    if (trim($html) === '') return '';
    $doc = new DOMDocument();
    $prev = libxml_use_internal_errors(true);
    $doc->loadHTML('<?xml encoding="UTF-8"><div>' . $html . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD | LIBXML_NONET);
    libxml_clear_errors();
    libxml_use_internal_errors($prev);
    $map = ['p' => 'p', 'div' => 'p', 'br' => 'br', 'strong' => 'strong', 'b' => 'strong', 'em' => 'em', 'i' => 'em',
            'u' => 'u', 's' => 's', 'strike' => 's', 'del' => 's', 'mark' => 'mark',
            'h1' => 'h3', 'h2' => 'h3', 'h3' => 'h3', 'h4' => 'h4', 'h5' => 'h4', 'h6' => 'h4',
            'ul' => 'ul', 'ol' => 'ol', 'li' => 'li', 'blockquote' => 'blockquote', 'a' => 'a', 'hr' => 'hr'];
    $drop = ['script', 'style', 'iframe', 'object', 'embed', 'head', 'title', 'meta', 'link', 'svg', 'math', 'template',
             'noscript', 'form', 'input', 'button', 'select', 'textarea', 'img', 'video', 'audio', 'canvas'];
    $walk = function (DOMNode $n, bool $inA) use (&$walk, $map, $drop, $dir) {
        $out = '';
        foreach ($n->childNodes as $c) {
            if ($c instanceof DOMText) {
                $t = htmlspecialchars($c->nodeValue, ENT_QUOTES, 'UTF-8');
                if (!$inA) $t = preg_replace('~(https?://[^\s<]+[^\s<.,;:!?)\]])~i', '<a href="$1" target="_blank" rel="noopener noreferrer">$1</a>', $t);
                $out .= $t;
                continue;
            }
            if (!$c instanceof DOMElement) continue;
            $tag = strtolower($c->nodeName);
            if (in_array($tag, $drop, true)) continue;
            if ($tag === 'span' && function_exists('an_mention_clean') && preg_match('~\ban-mention\b~', $c->getAttribute('class'))) {   // @mention
                $m = an_mention_clean($c->getAttribute('data-type'), $c->getAttribute('data-value'), $c->textContent, $dir);
                $out .= $m ?? htmlspecialchars($c->textContent, ENT_QUOTES, 'UTF-8');               // hindi valid: text lang
                continue;
            }
            if (!isset($map[$tag])) { $out .= $walk($c, $inA); continue; }      // hindi kilala: text lang
            $t = $map[$tag];
            if ($t === 'br' || $t === 'hr') { $out .= "<$t>"; continue; }
            if ($t === 'a') {
                $href = trim($c->getAttribute('href'));
                if ($inA || !preg_match('~^(https?://|mailto:)~i', $href)) { $out .= $walk($c, $inA); continue; }
                $out .= '<a href="' . htmlspecialchars($href, ENT_QUOTES, 'UTF-8') . '" target="_blank" rel="noopener noreferrer">' . $walk($c, true) . '</a>';
                continue;
            }
            $out .= "<$t>" . $walk($c, $inA) . "</$t>";
        }
        return $out;
    };
    $root = $doc->getElementsByTagName('div')->item(0);
    $out = $root ? $walk($root, false) : '';
    $out = preg_replace('~<(strong|em|u|s|mark|h3|h4|blockquote|li)></\1>~', '', $out);   // walang lamang tag
    return trim($out);
}

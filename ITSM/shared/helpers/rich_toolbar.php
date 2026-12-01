<?php
/*
 * ============================================================================
 *  FORMATTING TOOLBAR
 * ============================================================================
 *  ANO ITO : HTML ng toolbar ng editor (Announcements at Change Logs).
 *  GAMIT   : <?= rich_toolbar('anTb') ?> ; galaw: assets/js/rich_editor.js
 *  DATA    : $id = id ng toolbar ; $blocks = [tag => label] ng Text style ;
 *            $extra = dagdag na HTML sa dulo
 *  OUTPUT  : HTML string
 * ============================================================================
 */
function rich_toolbar(string $id, array $blocks = ['p' => 'Normal text', 'h3' => 'Heading', 'h4' => 'Subheading'], string $extra = ''): string
{
    $opt = '';
    foreach ($blocks as $t => $label) $opt .= '<option value="' . $t . '">' . htmlspecialchars($label, ENT_QUOTES) . '</option>';
    return '<div class="an-tb" role="toolbar" aria-label="Formatting" id="' . $id . '">'
        . '<select class="an-tb-block" data-rte="block" aria-label="Text style" title="Text style">' . $opt . '</select>'
        . <<<'HTML'

    <span class="an-tb-sep"></span>
    <button type="button" data-rte="bold" title="Bold (Ctrl+B)" aria-label="Bold"><i class="fa-solid fa-bold"></i></button>
    <button type="button" data-rte="italic" title="Italic (Ctrl+I)" aria-label="Italic"><i class="fa-solid fa-italic"></i></button>
    <button type="button" data-rte="underline" title="Underline (Ctrl+U)" aria-label="Underline"><i class="fa-solid fa-underline"></i></button>
    <button type="button" data-rte="strikeThrough" title="Strikethrough" aria-label="Strikethrough"><i class="fa-solid fa-strikethrough"></i></button>
    <button type="button" data-rte="mark" title="Highlight" aria-label="Highlight"><i class="fa-solid fa-highlighter"></i></button>
    <span class="an-tb-sep"></span>
    <button type="button" data-rte="insertUnorderedList" title="Bulleted list" aria-label="Bulleted list"><i class="fa-solid fa-list-ul"></i></button>
    <button type="button" data-rte="insertOrderedList" title="Numbered list" aria-label="Numbered list"><i class="fa-solid fa-list-ol"></i></button>
    <button type="button" data-rte="quote" title="Quote" aria-label="Quote"><i class="fa-solid fa-quote-left"></i></button>
    <span class="an-tb-sep"></span>
    <button type="button" data-rte="link" title="Link (Ctrl+K)" aria-label="Insert link"><i class="fa-solid fa-link"></i></button>
    <button type="button" data-rte="insertHorizontalRule" title="Divider" aria-label="Insert divider"><i class="fa-solid fa-minus"></i></button>
    <button type="button" data-rte="clear" title="Clear formatting" aria-label="Clear formatting"><i class="fa-solid fa-text-slash"></i></button>
    <span class="an-tb-sep"></span>
    <button type="button" data-rte="undo" title="Undo (Ctrl+Z)" aria-label="Undo"><i class="fa-solid fa-rotate-left"></i></button>
    <button type="button" data-rte="redo" title="Redo (Ctrl+Y)" aria-label="Redo"><i class="fa-solid fa-rotate-right"></i></button>

HTML
        . $extra . '</div>';
}

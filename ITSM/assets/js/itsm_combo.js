/*
 * ============================================================================
 *  ITSM COMBO - text input na may dropdown suggestion
 * ============================================================================
 *  ANO ITO : Text field na puwedeng i-type; habang nagta-type, lumalabas sa
 *            ilalim ang mga tugma (kahit saang bahagi ng pangalan o ng
 *            department, hal. "acc" -> lahat ng taga-Accounting). Naka-bold
 *            ang tumugmang letra. Tanggap lang kapag napili mula sa listahan
 *            (o eksaktong pangalan ang na-type); blangko = walang napili.
 *            Mga key: ↑ ↓ para pumili, Enter para kunin, Esc para isara.
 *            free: true -> puwede rin ang sariling text (suggestion lang ang
 *            listahan; hal. Item na wala pa sa assets). Walang naka-highlight
 *            hangga't hindi pinipindot ang ↑ ↓, kaya hindi napapalitan ang
 *            na-type kapag Enter.
 *
 *  GAMIT   : <div class="itsm-combo">
 *              <input type="text" class="form-control" role="combobox">
 *              <input type="hidden" name="user_id">
 *              <ul class="itsm-combo-list" role="listbox"></ul>
 *            </div>
 *            const c = itsmCombo(rootEl, {
 *                source:   [{ id: 12, name: 'Juan Cruz', dept: 'Accounting' }],
 *                onChange: item => { ... },      // item o null
 *                emptyText: 'No matching user',
 *                free:     false,             // true = tanggap ang sariling text
 *                badge:    it => '<span ...>', // optional: HTML sa dulo ng bawat suggestion
 *                exact:    false,             // true = buong na-type na text ang hinahanap
 *                                             //  (eksaktong pattern, hindi bawat salita)
 *                stack:    false              // true = dept sa ilalim ng name (2 linya)
 *            });
 *            (Optional ang hidden input; kailangan lang kapag id ang ise-save.)
 *            c.set(12)            // piliin ayon sa id (o c.set(12, 'Pangalan')
 *                                 //  kapag wala sa listahan, hal. lumang user)
 *            c.clear(); c.selected();   // -> item o null
 *            c.setSource([...])   // palitan ang listahan (hal. ayon sa ibang field)
 *
 *  DATA    : source (array) - id, name, dept (dept ay optional)
 *  OUTPUT  : Laman ng hidden input = id ng napili ('' kapag wala).
 *            Style: assets/css/lmr_table.css (.itsm-combo)
 * ============================================================================
 */
(function () {
    const MAX_SHOWN = 50;

    const esc = s => String(s == null ? '' : s).replace(/[&<>"']/g, c =>
        ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));

    // I-bold ang mga bahaging tumugma sa mga salitang na-type
    function mark(text, words) {
        let out = esc(text);
        words.forEach(w => {
            if (!w) return;
            const re = new RegExp('(' + esc(w).replace(/[.*+?^${}()|[\]\\]/g, '\\$&') + ')', 'ig');
            out = out.replace(/(<[^>]*>)|([^<]+)/g, (m, tag, txt) => tag || txt.replace(re, '<b>$1</b>'));
        });
        return out;
    }

    window.itsmCombo = function (root, opts) {
        opts = opts || {};
        const input  = root.querySelector('input[type="text"], input:not([type])');
        const hidden = root.querySelector('input[type="hidden"]');
        const list   = root.querySelector('.itsm-combo-list');
        let source   = (opts.source || []).slice();
        let current  = null;                      // napiling item
        let shown    = [];                        // mga nakalistang item ngayon
        let active   = -1;                        // naka-highlight (↑ ↓)

        const norm = s => String(s || '').toLowerCase().trim();
        const byId = id => source.find(it => String(it.id) === String(id)) || null;

        if (opts.stack) root.classList.add('itsm-combo-stack');

        function render(query) {
            // exact: ang buong na-type (hal. "dela cr") ang hinahanap, hindi bawat salita
            const words = opts.exact
                ? (norm(query) ? [norm(query)] : [])
                : norm(query).split(/\s+/).filter(Boolean);
            const hay = it => norm(it.name + ' ' + (it.dept || ''));
            const matches = words.length ? source.filter(it => words.every(w => hay(it).includes(w))) : source;
            shown = matches.slice(0, MAX_SHOWN);
            active = shown.findIndex(it => current && it.id === current.id);
            if (active < 0 && words.length && shown.length && !opts.free) active = 0;

            list.innerHTML = shown.length
                ? shown.map((it, i) =>
                    `<li role="option" id="${list.id || 'cmb'}-o${i}" data-i="${i}"` +
                    ` aria-selected="${current && it.id === current.id ? 'true' : 'false'}"${i === active ? ' class="active"' : ''}>` +
                    `<span class="itsm-combo-name">${mark(it.name, words)}</span>` +
                    (it.dept ? `<span class="itsm-combo-sub">${mark(it.dept, words)}</span>` : '') +
                    (opts.badge ? opts.badge(it) : '') + '</li>').join('')
                  + (matches.length > MAX_SHOWN ? `<li class="itsm-combo-more" aria-disabled="true">${matches.length - MAX_SHOWN} more… keep typing to narrow down</li>` : '')
                : `<li class="itsm-combo-empty" aria-disabled="true">${esc(opts.emptyText || 'No match found')}</li>`;
            syncActive();
        }

        function syncActive() {
            list.querySelectorAll('li[data-i]').forEach(li => li.classList.toggle('active', +li.dataset.i === active));
            const li = list.querySelector('li.active');
            if (li) { li.scrollIntoView({ block: 'nearest' }); input.setAttribute('aria-activedescendant', li.id); }
            else input.removeAttribute('aria-activedescendant');
        }

        function open() {
            // Kapag eksaktong isang suggestion na ang laman (pinili o kusang
            // napuno): ipakita ang buong listahan para madaling makapagpalit
            const v = norm(input.value);
            const isChoice = (current && input.value === current.name) || (v && source.some(it => norm(it.name) === v));
            render(isChoice ? '' : input.value);
            root.classList.add('open');
            input.setAttribute('aria-expanded', 'true');
        }
        function close() {
            root.classList.remove('open');
            input.setAttribute('aria-expanded', 'false');
        }

        function choose(it, silent) {
            const changed = (current && current.id) !== (it && it.id);
            current = it || null;
            if (hidden) hidden.value = it ? it.id : '';
            if (it || !opts.free) input.value = it ? it.name : '';
            root.classList.remove('is-invalid');
            input.classList.remove('is-invalid');
            if (changed && !silent && opts.onChange) opts.onChange(current);
            // Para malaman ng ibang nakikinig (hal. listahan ng items) na nagbago
            if (it && !silent) input.dispatchEvent(new CustomEvent('itsm:combo-pick', { bubbles: true, detail: it }));
        }

        input.addEventListener('focus', open);
        input.addEventListener('click', () => { if (!root.classList.contains('open')) open(); });
        input.addEventListener('input', () => {
            // Nag-type: hindi na tugma sa napili hanggang pumili ulit
            if (current && input.value !== current.name) {
                current = null;
                if (hidden) hidden.value = '';
                if (opts.onChange) opts.onChange(null);
            }
            render(input.value);
            root.classList.add('open');
            input.setAttribute('aria-expanded', 'true');
        });

        input.addEventListener('keydown', e => {
            const isOpen = root.classList.contains('open');
            if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
                e.preventDefault();
                if (!isOpen) { open(); return; }
                if (!shown.length) return;
                active = e.key === 'ArrowDown' ? (active + 1) % shown.length : (active - 1 + shown.length) % shown.length;
                syncActive();
            } else if (e.key === 'Enter' && isOpen) {
                e.preventDefault();                       // huwag i-submit ang form
                if (shown[active]) choose(shown[active]);
                close();
            } else if (e.key === 'Escape' && isOpen) {
                e.preventDefault();
                e.stopPropagation();                      // huwag isara ang pop-up
                close();
            } else if (e.key === 'Tab' && isOpen && shown[active] && !current && input.value.trim()) {
                choose(shown[active]);                    // Tab = kunin ang naka-highlight
            }
        });

        // mousedown (hindi click) para hindi muna ma-blur ang input
        list.addEventListener('mousedown', e => {
            e.preventDefault();
            const li = e.target.closest('li[data-i]');
            if (!li) return;
            choose(shown[+li.dataset.i]);
            close();
        });

        input.addEventListener('blur', () => {
            close();
            const text = input.value.trim();
            if (!text) { if (current || (hidden && hidden.value)) choose(null); return; }
            if (current && text === current.name) return;
            // Eksaktong pangalan na na-type (isa lang ang kapangalan): tanggapin
            const exact = source.filter(it => norm(it.name) === norm(text));
            if (exact.length === 1) choose(exact[0], opts.free);
        });

        return {
            /* Piliin ayon sa id; kapag wala sa listahan, idagdag gamit ang name */
            set(id, name, dept) {
                if (!id || id === '0') { choose(null, true); return; }
                let it = byId(id);
                if (!it && name) { it = { id: Number(id) || id, name, dept: dept || '' }; source.unshift(it); }
                choose(it, true);
            },
            clear() { choose(null, true); },
            setSource(list) { source = (list || []).slice(); },
            selected: () => current,
            input
        };
    };
})();

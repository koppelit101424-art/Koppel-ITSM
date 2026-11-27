/*
 * ============================================================================
 *  CONFIRM MODAL  (pamalit sa confirm() ng browser)
 * ============================================================================
 *  ANO ITO : Bootstrap pop-up para sa pagkumpirma ng mapanganib na gawain
 *            (hal. Delete): may warning icon, malinaw na mensahe, listahan ng
 *            apektadong item, at Cancel / Confirm na button.
 *
 *  GAMIT   : <script src="../assets/js/confirm_modal.js"></script>
 *            (kasama na sa <head> ng admin/index.php)
 *
 *            itsmConfirm({
 *                title:       'Delete item?',
 *                message:     'This action cannot be undone.',
 *                items:       ['LAP123401 — Laptop (Lenovo)'],   // optional
 *                note:        'Items currently issued will be skipped.', // optional
 *                confirmText: 'Delete',
 *                variant:     'danger',          // danger | warning | primary
 *                onConfirm:   async () => { ... } // optional: tumatakbo habang
 *                                                 // may spinner ang button
 *            }).then(ok => { ... });
 *
 *  DATA    : Ang options sa itaas. Lahat ng text ay textContent (ligtas sa HTML).
 *
 *  OUTPUT  : Promise<boolean>: true kapag pinindot ang Confirm (at natapos
 *            ang onConfirm), false kapag Cancel / X / Esc / pindot sa labas.
 *            Kapag nag-error ang onConfirm, nananatiling bukas ang modal at
 *            may toast ng error.
 * ============================================================================
 */
(function () {
    const ICONS = {
        danger:  'fa-triangle-exclamation',
        warning: 'fa-circle-exclamation',
        primary: 'fa-circle-question'
    };

    let modalEl = null;

    /* Gumawa ng modal isang beses lang (sa unang gamit) */
    function build() {
        if (modalEl) return modalEl;
        const wrap = document.createElement('div');
        wrap.innerHTML = `
<div class="modal fade itsm-confirm" id="itsmConfirmModal" tabindex="-1" aria-hidden="true" aria-labelledby="itsmConfirmTitle">
  <div class="modal-dialog modal-dialog-centered">
    <div class="modal-content border-0 shadow-lg">
      <div class="modal-body text-center px-4 pt-4 pb-3">
        <div class="itsm-confirm-icon mx-auto mb-3"><i class="fas"></i></div>
        <h5 class="fw-bold mb-2" id="itsmConfirmTitle"></h5>
        <p class="itsm-confirm-message text-muted mb-0"></p>
        <ul class="itsm-confirm-items list-unstyled text-start mt-3 mb-0"></ul>
        <div class="itsm-confirm-note small mt-3"><i class="fas fa-circle-info me-1"></i><span></span></div>
      </div>
      <div class="modal-footer border-0 justify-content-center gap-2 pb-4 pt-0">
        <button type="button" class="btn btn-light px-4" data-bs-dismiss="modal">Cancel</button>
        <button type="button" class="btn px-4 itsm-confirm-ok"></button>
      </div>
    </div>
  </div>
</div>`;
        modalEl = wrap.firstElementChild;
        document.body.appendChild(modalEl);

        const style = document.createElement('style');
        style.textContent = `
.itsm-confirm .modal-dialog { max-width: 440px; }
.itsm-confirm .modal-content { border-radius: .9rem; }
.itsm-confirm-icon { width: 4rem; height: 4rem; border-radius: 50%; display: flex; align-items: center; justify-content: center; font-size: 1.75rem; }
.itsm-confirm[data-variant="danger"]  .itsm-confirm-icon { background: #fee2e2; color: #dc2626; }
.itsm-confirm[data-variant="warning"] .itsm-confirm-icon { background: #fef3c7; color: #d97706; }
.itsm-confirm[data-variant="primary"] .itsm-confirm-icon { background: #e0e7ff; color: #1E3A8A; }
.itsm-confirm-items { max-height: 180px; overflow-y: auto; background: #f8fafc; border: 1px solid #e5e7eb; border-radius: .5rem; padding: .5rem .75rem; font-size: .85rem; }
.itsm-confirm-items:empty { display: none; }
.itsm-confirm-items li { padding: .15rem 0; border-bottom: 1px dashed #e5e7eb; }
.itsm-confirm-items li:last-child { border-bottom: 0; }
.itsm-confirm-note { background: #fffbeb; color: #92400e; border-radius: .5rem; padding: .45rem .7rem; text-align: left; }
.itsm-confirm-note:not(.show) { display: none; }`;
        document.head.appendChild(style);
        return modalEl;
    }

    window.itsmConfirm = function (options) {
        const o = Object.assign({
            title: 'Are you sure?', message: '', items: [], note: '',
            confirmText: 'Confirm', variant: 'danger', onConfirm: null
        }, options || {});
        const el = build();
        const variant = ICONS[o.variant] ? o.variant : 'danger';

        el.dataset.variant = variant;
        el.querySelector('.itsm-confirm-icon i').className = 'fas ' + ICONS[variant];
        el.querySelector('#itsmConfirmTitle').textContent = o.title;
        el.querySelector('.itsm-confirm-message').textContent = o.message;

        const list = el.querySelector('.itsm-confirm-items');
        list.innerHTML = '';
        const MAX = 50;
        (o.items || []).slice(0, MAX).forEach(text => {
            const li = document.createElement('li');
            li.textContent = text;
            list.appendChild(li);
        });
        if ((o.items || []).length > MAX) {
            const li = document.createElement('li');
            li.className = 'text-muted';
            li.textContent = '…and ' + (o.items.length - MAX) + ' more';
            list.appendChild(li);
        }

        const note = el.querySelector('.itsm-confirm-note');
        note.querySelector('span').textContent = o.note || '';
        note.classList.toggle('show', !!o.note);

        const ok = el.querySelector('.itsm-confirm-ok');
        ok.className = 'btn px-4 itsm-confirm-ok btn-' + variant;
        ok.disabled = false;
        ok.textContent = o.confirmText;

        const modal = bootstrap.Modal.getOrCreateInstance(el);

        return new Promise(resolve => {
            let result = false;
            let working = false;

            function onOk() {
                if (working) return;
                if (typeof o.onConfirm !== 'function') {
                    result = true;
                    modal.hide();
                    return;
                }
                working = true;
                ok.disabled = true;
                ok.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span> Please wait...';
                Promise.resolve()
                    .then(() => o.onConfirm())
                    .then(() => {
                        working = false;            // bago mag-hide, para hindi harangin ng onHide
                        result = true;
                        modal.hide();
                    })
                    .catch(err => {
                        working = false;
                        if (window.showToast) showToast(err && err.message ? err.message : 'Something went wrong.', 'danger');
                        ok.disabled = false;
                        ok.textContent = o.confirmText;
                    });
            }

            // Huwag isara habang tumatakbo ang onConfirm
            function onHide(e) { if (working) e.preventDefault(); }

            function onHidden() {
                ok.removeEventListener('click', onOk);
                el.removeEventListener('hide.bs.modal', onHide);
                el.removeEventListener('hidden.bs.modal', onHidden);
                resolve(result);
            }

            ok.addEventListener('click', onOk);
            el.addEventListener('hide.bs.modal', onHide);
            el.addEventListener('hidden.bs.modal', onHidden);
            el.addEventListener('shown.bs.modal', () => ok.focus(), { once: true });
            modal.show();
        });
    };
})();

/*
 * ============================================================================
 *  PATONG-PATONG NA POP-UP (hal. confirm sa ibabaw ng Create / Edit form)
 * ============================================================================
 *  ANO ITO : Kapag nagsara ang pop-up na nasa ibabaw, tinatanggal ng Bootstrap
 *            ang scroll lock ng page kahit bukas pa ang pop-up sa ilalim, kaya
 *            nag-i-scroll ang page sa likod. Ibinabalik ito rito.
 *  GAMIT   : Kusa (kasama na sa confirm_modal.js).
 *  OUTPUT  : body.modal-open + overflow hidden habang may bukas pang pop-up.
 * ============================================================================
 */
document.addEventListener('hidden.bs.modal', function () {
    if (document.querySelector('.modal.show')) {
        document.body.classList.add('modal-open');
        document.body.style.overflow = 'hidden';
    }
});

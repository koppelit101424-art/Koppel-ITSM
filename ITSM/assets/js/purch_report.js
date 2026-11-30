/*
 * ============================================================================
 *  PURCHASING LMR - ACTIVITY REPORT (lahat ng LMR sa iisang view)
 * ============================================================================
 *  ANO ITO : Pop-up na "Activity report": preview sa table (unang 200 row) at
 *            Export CSV (lahat). Status changes, lahat ng activity, o petsa ng
 *            bawat status (isang row bawat item).
 *  GAMIT   : <script src="../assets/js/purch_report.js"></script>  pagkatapos ng purch_lmr.js
 *  DATA    : POST ticket/export_purch_log.php (type, status, from, to, ids, csv)
 *  OUTPUT  : Walang return.
 * ============================================================================
 */
(function () {
    const form = document.getElementById('purchReportForm'), modal = document.getElementById('purchReportModal');
    if (!form || !modal) return;
    const $ = id => document.getElementById(id), URL_ = 'ticket/export_purch_log.php';
    const esc = v => { const d = document.createElement('div'); d.textContent = v == null ? '' : String(v); return d.innerHTML; };
    function body(csv) {
        const b = new URLSearchParams(new FormData(form));
        if ($('prScope').value === 'shown') b.set('ids', PURCH_TABLE.shownIds().join(',') || '0');
        if (csv) b.set('csv', '1');
        b.set('t', Date.now());
        return b;
    }
    let seq = 0, timer = 0;
    function load() {
        const my = ++seq;
        $('prStatus').disabled = $('prType').value !== 'status';
        $('prInfo').innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Loading…';
        fetch(URL_, { method: 'POST', body: body(false), credentials: 'same-origin', headers: { Accept: 'application/json' } })
            .then(r => r.json().catch(() => ({ success: false, message: 'Your session may have expired. Please reload the page.' })))
            .then(d => {
                if (my !== seq) return;
                if (!d.success) throw new Error(d.message || 'Could not load the report.');
                $('prHead').innerHTML = d.head.map(h => `<th class="text-nowrap">${esc(h)}</th>`).join('');
                $('prRows').innerHTML = d.rows.map(r => '<tr>' + r.map(c => `<td style="white-space: pre-line; min-width: 90px; max-width: 260px">${esc(c)}</td>`).join('') + '</tr>').join('')
                    || `<tr><td colspan="${d.head.length}" class="text-center text-muted py-4">No activity found for these filters.</td></tr>`;
                $('prInfo').textContent = d.total.toLocaleString() + ' row' + (d.total === 1 ? '' : 's') + (d.total > d.rows.length ? '. Showing the latest ' + d.rows.length + '; the CSV has all of them.' : '.');
                $('prExport').disabled = !d.total;
            })
            .catch(e => { if (my === seq) { $('prInfo').textContent = e.message; $('prRows').innerHTML = ''; $('prExport').disabled = true; } });
    }
    modal.addEventListener('shown.bs.modal', load);
    form.addEventListener('change', () => { clearTimeout(timer); timer = setTimeout(load, 200); });
    form.addEventListener('submit', e => {
        e.preventDefault();
        $('prExport').disabled = true;
        fetch(URL_, { method: 'POST', body: body(true), credentials: 'same-origin' })
            .then(async r => {
                if (!r.ok || !/csv/.test(r.headers.get('content-type') || '')) throw new Error('The report could not be exported. Please try again.');
                const a = document.createElement('a');
                a.href = URL.createObjectURL(await r.blob());
                a.download = (/filename="([^"]+)"/.exec(r.headers.get('content-disposition') || '') || [])[1] || 'purchasing_activity.csv';
                document.body.appendChild(a);
                a.click();
                a.remove();
                setTimeout(() => URL.revokeObjectURL(a.href), 1000);
            })
            .catch(err => { if (window.showToast) showToast(err.message, 'danger'); })
            .finally(() => { $('prExport').disabled = false; });
    });
})();

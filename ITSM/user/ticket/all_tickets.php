<?php
/*
 * ============================================================================
 *  MY TICKETS (page)
 * ============================================================================
 *  ANO ITO : Page ng "My Tickets" ng user (pattern na "Help Center"):
 *            request-type tiles (bubukas ang Create Ticket pop-up), at ang table ng
 *            sariling tickets na may status chips (kapareho ng IT LMR).
 *            Click sa row -> View Ticket pop-up (realtime na conversation).
 *            Style: assets/css/my_tickets.css
 *
 *  GAMIT   : index.php?page=ticket/all_tickets
 *
 *  DATA    : WALANG query dito. Placeholder lang ang <tbody> ng table;
 *            ang rows ay galing sa backend:
 *              index.php?ajax=fetch_tickets
 *              -> ticket/includes/fetch_tickets.php
 *
 *  OUTPUT  : HTML ng page. Ang rows ay nilo-load ng loadTickets() sa
 *            ibaba at nire-refresh kapag may realtime signal.
 * ============================================================================
 */
include 'includes/auth.php';
include 'includes/db.php';

// PERMISSIONS (kapag naka-ON ang module): bawal tingnan -> lock, walang data
require_once __DIR__ . '/../../shared/helpers/permissions.php';   // Permissions (Enforce switch)
require_once __DIR__ . '/../../shared/helpers/realtime.php';      // token ng realtime hub (listahan)
if (!perm_allowed($conn, 'tickets.view_own')) {
    echo perm_page_lock('tickets.view_own', 'your tickets');
    return;
}
?>

<link rel="stylesheet" href="../assets/css/inventory_table.css">
<link rel="stylesheet" href="../assets/css/lmr_table.css">
<link rel="stylesheet" href="../assets/css/my_tickets.css?v=<?= @filemtime(__DIR__ . "/../../assets/css/my_tickets.css") ?>">

<div class="tk-page">

    <!-- PAGE HEAD -->
    <div class="tk-head">
        <h1 class="tk-title">How can we help?</h1>
        <p class="tk-sub">Choose the type of request, or check the status of your tickets below.</p>
    </div>

    <!-- ============================
         REQUEST TYPES (Help Center tiles)
         ============================ -->
    <div class="tk-types">
        <button type="button" class="tk-type tk-c-incident" data-perm="tickets.create" data-ticket-type="incident">
            <span class="tk-type-icon"><i class="fa-solid fa-triangle-exclamation"></i></span>
            <span>
                <span class="tk-type-name">Report an Incident</span>
                <span class="tk-type-desc d-block">Something is broken: no internet, can’t call outside, can’t print, etc.</span>
            </span>
            <i class="fa-solid fa-arrow-right tk-type-go" aria-hidden="true"></i>
        </button>
        <button type="button" class="tk-type tk-c-service" data-perm="tickets.create" data-ticket-type="service">
            <span class="tk-type-icon"><i class="fa-solid fa-screwdriver-wrench"></i></span>
            <span>
                <span class="tk-type-name">Service Request</span>
                <span class="tk-type-desc d-block">Password reset, borrow assets, software install, access requests, etc.</span>
            </span>
            <i class="fa-solid fa-arrow-right tk-type-go" aria-hidden="true"></i>
        </button>
        <button type="button" class="tk-type tk-c-change" data-perm="tickets.create" data-ticket-type="change">
            <span class="tk-type-icon"><i class="fa-solid fa-arrows-rotate"></i></span>
            <span>
                <span class="tk-type-name">Change Request</span>
                <span class="tk-type-desc d-block">System, process or hardware changes, upgrades, etc.</span>
            </span>
            <i class="fa-solid fa-arrow-right tk-type-go" aria-hidden="true"></i>
        </button>
        <a class="tk-type tk-c-material" data-perm="itlmr.create" href="?page=ticket/includes/add_request">
            <span class="tk-type-icon"><i class="fa-solid fa-cart-shopping"></i></span>
            <span>
                <span class="tk-type-name">Local Material Request</span>
                <span class="tk-type-desc d-block">Request to purchase new hardware, software, etc.</span>
            </span>
            <i class="fa-solid fa-arrow-right tk-type-go" aria-hidden="true"></i>
        </a>
    </div>

    <!-- COMPACT / EXPAND (assets/js/table_view_mode.js); inililipat ng JS sa tabi ng search -->
    <button type="button" class="inv-icon-btn inv-view-toggle" id="tkViewToggle" data-view-for="ticketsTable"
            aria-label="Expand table" title="Expand table (show all columns)">
        <i class="bi bi-arrows-angle-expand"></i>
    </button>

    <!-- ============================
         MY TICKETS
         ============================ -->
    <div class="card shadow-sm rounded-3 mb-4">
        <div class="card-header d-flex flex-wrap gap-2 justify-content-between align-items-center bg-white border-bottom-0 pt-3">
            <h5 class="mb-0 text-primary fw-semibold">My Tickets</h5>
        </div>

        <div class="card-body pt-2">
            <!-- FILTER NG STATUS (bilang ay ina-update ng loadTickets) -->
            <div class="lmr-filters mb-3" role="group" aria-label="Filter by status">
                <button type="button" class="lmr-filter active" data-group="open">Open <span class="lmr-count" data-count="open">0</span></button>
                <button type="button" class="lmr-filter" data-group="resolved">Resolved <span class="lmr-count" data-count="resolved">0</span></button>
                <button type="button" class="lmr-filter" data-group="closed">Closed <span class="lmr-count" data-count="closed">0</span></button>
                <button type="button" class="lmr-filter" data-group="canceled">Canceled <span class="lmr-count" data-count="canceled">0</span></button>
                <button type="button" class="lmr-filter" data-group="archived" title="Tickets with no activity for a long time. Open one to ask IT Support to reopen it."><i class="fa-solid fa-box-archive me-1"></i>Archived <span class="lmr-count" data-count="archived">0</span></button>
                <button type="button" class="lmr-filter" data-group="">All <span class="lmr-count" data-count="all">0</span></button>
            </div>

            <div class="tk-table-wrap">
                <table class="table inv-table align-middle" id="ticketsTable" data-view="compact">
                    <thead>
                        <tr>
                            <th>Ticket</th>
                            <th>Subject</th>
                            <th>Category</th>
                            <th class="inv-xcol">Impact</th>
                            <th>Priority</th>
                            <th>Assigned To</th>
                            <th>Status</th>
                            <th>Created</th>
                            <th class="inv-xcol">CSAT</th>
                        </tr>
                    </thead>
                    <!-- PLACEHOLDER: ang rows ay galing sa ?ajax=fetch_tickets (tingnan ang loadTickets() sa ibaba) -->
                    <tbody id="ticketsBody"></tbody>
                </table>
            </div>
        </div>
    </div>
</div>

<!-- CREATE TICKET POP-UP (ticket_form_modal.php + assets/js/ticket_create.js) -->
<?php include __DIR__ . '/includes/ticket_form_modal.php'; ?>

<!-- VIEW TICKET POP-UP (ticket_view_modal.php + assets/js/ticket_view.js; realtime) -->
<?php include __DIR__ . '/includes/ticket_view_modal.php'; ?>

<!-- CHAT WINDOW -->
<div id="chat-container">
    <div id="chat-header">IT Support Bot</div>
    <div id="chatbox"></div>

    <div id="chat-input-area" data-perm="tickets.ai_create" data-perm-mode="form">
        <input type="text" id="chat-input" placeholder="Type a message...">
        <button id="chat-send">Send</button>
    </div>
</div>

<script src="../assets/js/table_view_mode.js"></script>
<script>
/*
 * ============================================================================
 *  LOAD TICKETS
 * ============================================================================
 *  ANO ITO : Kinukuha ang rows ng "My Tickets" mula sa backend at
 *            inilalagay sa table. Ito lang ang naglalagay ng rows; walang
 *            rows na naka-type sa page na ito. Ina-update din ang bilang
 *            ng status chips (Open / Resolved / Closed / Canceled / Archived / All).
 *
 *  GAMIT   : loadTickets();   // isang beses; tinatawag ulit kapag may realtime
 *                             // signal ("user.<id>") o pagbalik sa tab (walang polling)
 *
 *  DATA    : GET index.php?ajax=fetch_tickets
 *            -> mga <tr class="ticket-row" data-ticket-id="..." data-group="...">
 *               ng tickets ng naka-login (ticket/includes/fetch_tickets.php)
 *
 *  OUTPUT  : Walang return. Ina-update ang #ticketsTable. Hindi nagbabago
 *            ang kasalukuyang page number, sort, search at chip ng user.
 * ============================================================================
 */
let ticketsTable = null;
let activeGroup  = 'open';
const ticketsEl  = document.getElementById('ticketsTable');

// Filter ng chip (sa browser lang)
$.fn.dataTable.ext.search.push(function (settings, data, index) {
    if (settings.nTable !== ticketsEl || !activeGroup) return true;
    const tr = settings.aoData[index] && settings.aoData[index].nTr;
    return !!tr && tr.dataset.group === activeGroup;
});

function initTicketsTable() {
    ticketsTable = $(ticketsEl).DataTable({
        pageLength: 10,
        lengthMenu: [10, 25, 50, 100],
        order: [[7, 'desc']], // Created, pinakabago muna
        autoWidth: false,
        dom: "<'row mb-3 align-items-center g-2'<'col-lg-6'f><'col-lg-6 inv-toolbar'>>" +
             "<'row dt-row'<'col-12'tr>>" +
             "<'row mt-2 align-items-center'<'col-md-5'i><'col-md-7'p>>",
        language: {
            search: '',
            searchPlaceholder: 'Search ticket no., subject, assignee…',
            emptyTable: 'You have no tickets yet. Choose a request type above to create one.',
            zeroRecords: 'No tickets match this filter.'
        },
        initComplete: function () {
            const lbl  = document.querySelector('#ticketsTable_wrapper .dataTables_filter label');
            const vtog = document.getElementById('tkViewToggle');
            if (lbl && vtog) lbl.after(vtog);
        },
        // [10 ▾] Showing 1 to 10 of 50 entries (kapareho ng IT LMR)
        infoCallback: function (settings, start, end, max, total) {
            const len = this.api().page.len();
            const options = settings.aLengthMenu.map(n =>
                `<option value="${n}"${n === len ? ' selected' : ''}>${n}</option>`).join('');
            const select = `<select class="form-select form-select-sm inv-len-select" aria-label="Rows per page">${options}</select>`;
            if (total === 0) return `${select} No entries`;
            const filtered = total !== max ? ` <span class="text-muted">(filtered from ${max})</span>` : '';
            return `${select} Showing ${start} to ${end} of ${total} entries${filtered}`;
        }
    });
}

$(document).on('change', '#ticketsTable_wrapper .inv-len-select', function () {
    ticketsTable.page.len(parseInt(this.value, 10)).draw();
});

document.querySelectorAll('.tk-page .lmr-filter').forEach(btn => {
    btn.addEventListener('click', () => {
        document.querySelectorAll('.tk-page .lmr-filter').forEach(b => b.classList.toggle('active', b === btn));
        activeGroup = btn.dataset.group || '';
        if (ticketsTable) ticketsTable.draw();
    });
});

let firstLoad = true;
function loadTickets() {
    fetch("?ajax=fetch_tickets")
        .then(response => response.text())
        .then(html => {

            // Gawing <tr> elements ang sagot ng backend
            const holder = document.createElement("tbody");
            holder.innerHTML = html;
            const rows = Array.from(holder.querySelectorAll("tr.ticket-row"));

            // Bilang ng bawat chip
            const counts = { open: 0, resolved: 0, closed: 0, canceled: 0, archived: 0, all: rows.length };
            rows.forEach(r => { if (r.dataset.group in counts) counts[r.dataset.group]++; });
            document.querySelectorAll('.tk-page [data-count]').forEach(el => {
                el.textContent = counts[el.dataset.count] || 0;
            });

            // Unang load: kung walang Open, ipakita agad ang All
            if (firstLoad) {
                firstLoad = false;
                if (!counts.open && rows.length) {
                    document.querySelector('.tk-page .lmr-filter[data-group=""]').click();
                }
            }

            if (!ticketsTable) initTicketsTable();

            // Palitan ang laman; false = manatili sa kasalukuyang page
            ticketsTable.clear();
            ticketsTable.rows.add(rows);
            ticketsTable.draw(false);
        })
        .catch(() => { /* subukan ulit sa susunod na refresh */ });
}

/*
 * ----------------------------------------------------------------------------
 *  BUKSAN ANG TICKET KAPAG NI-CLICK ANG ROW
 * ----------------------------------------------------------------------------
 *  ANO ITO : Isang click handler sa <tbody> (hindi sa bawat row), kaya
 *            gumagana pa rin kahit palitan ang rows kada refresh.
 *  DATA    : data-ticket-id ng na-click na <tr class="ticket-row">
 *  OUTPUT  : Bubukas ang View Ticket pop-up (assets/js/ticket_view.js)
 * ----------------------------------------------------------------------------
 */
document.getElementById("ticketsBody").addEventListener("click", function (e) {
    const row = e.target.closest("tr.ticket-row");
    if (row && window.TicketView) {
        TicketView.open(row.dataset.ticketId);
    }
});

// Load immediately
loadTickets();

/*
 * ----------------------------------------------------------------------------
 *  REALTIME NG LISTAHAN (walang polling)
 * ----------------------------------------------------------------------------
 *  ANO ITO : Naka-subscribe sa "user.<id>" sa realtime hub. Kapag may sumagot,
 *            nagpalit ng status, o na-assign ang isa sa mga ticket mo,
 *            nire-refresh ang listahan (debounced). Sarado kapag nakatago ang
 *            tab; pagbalik, isang refresh para sa na-miss.
 *  DATA    : ../rt/sub?topics=user.<id>&token=...  (scripts/realtime_hub.php)
 * ----------------------------------------------------------------------------
 */
(function () {
    const url = <?= json_encode(rt_sub_url(['user.' . (int) $_SESSION['user_id']], rt_token((int) $_SESSION['user_id'], ['user.' . (int) $_SESSION['user_id']]))) ?>;
    if (!url) return;
    let es = null, timer = null, missed = false;
    const refresh = () => { clearTimeout(timer); timer = setTimeout(loadTickets, 250); };
    function connect() {
        if (es || document.hidden) return;
        es = new EventSource(url);
        es.addEventListener('ready', () => { if (missed) { missed = false; refresh(); } });
        es.addEventListener('changed', refresh);
        es.onerror = () => {
            if (es && es.readyState === EventSource.CLOSED) { es.close(); es = null; missed = true; setTimeout(connect, 15000); }
        };
    }
    document.addEventListener('visibilitychange', () => {
        if (document.hidden) { if (es) { es.close(); es = null; } missed = true; }
        else connect();
    });
    connect();
})();
</script>

<script>
const chatbox = document.getElementById("chatbox");

function bot(msg){
    chatbox.innerHTML += `<div class="bot-msg">${msg}</div>`;
    chatbox.scrollTop = chatbox.scrollHeight;
}

function user(msg){
    chatbox.innerHTML += `<div class="user-msg">${msg}</div>`;
}

function sendMessage(){
    let input = document.getElementById("chat-input");
    let msg = input.value.trim();

    if(!msg) return;

    user(msg);
    input.value = "";

    bot("🤖 Analyzing your concern...");

    // Dumadaan sa router: index.php?ajax=ai_ticket -> ticket/includes/ai_ticket.php
    fetch("?ajax=ai_ticket", {
        method: "POST",
        headers: {"Content-Type": "application/json"},
        body: JSON.stringify({ message: msg })
    })
    .then(res => res.json())
    .then(data => {
        if(data.success){
            bot(`✅ Ticket Created!<br>
                 Ticket No: ${data.ticket_number}<br>
                 <small>${data.detected}</small>`);
        }else{
            bot("❌ Failed to create ticket.");
        }
    });
}

document.getElementById("chat-send").onclick = sendMessage;
document.getElementById("chat-input").addEventListener("keypress", e => {
    if(e.key === "Enter") sendMessage();
});

bot("👋 Hi! Just type your concern and I’ll create a ticket.");

document.addEventListener("DOMContentLoaded", function(){

    // Naka-comment out ang #chat-toggle button sa itaas, kaya i-check muna kung meron
    const chatToggle = document.getElementById("chat-toggle");
    if (chatToggle) {
        chatToggle.onclick = function(){
            const chat = document.getElementById("chat-container");
            chat.style.display = chat.style.display === "flex" ? "none" : "flex";
        };
    }

});
</script>
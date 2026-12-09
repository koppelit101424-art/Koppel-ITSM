<?php
/*
 * ============================================================================
 *  PERMISSIONS - LISTAHAN NG LAHAT NG ACTION + MGA PRESET
 * ============================================================================
 *  ANO ITO : Ang "catalog": bawat bagay na puwedeng gawin sa system, naka-
 *            grupo ayon sa portal at module, may simpleng pangalan para sa
 *            nagma-manage (hal. "Create", "Edit own", "Export").
 *            Bawat key ay may comment kung aling page / endpoint ang
 *            babantayan nito kapag ipinatupad na (susunod na phase).
 *
 *            Uri (type) ng action -> kulay / icon sa Permissions page:
 *              view, create, edit, delete, status (update / approve),
 *              interact (comment, chat, upload), export, print, manage
 *
 *  GAMIT   : require_once __DIR__ . '/permissions.php';   (shared/config)
 *            perm_catalog()        -> [portal => [module => [...]]]
 *            perm_keys()           -> [key => label] (pang-validate)
 *            perm_builtin_presets() -> mga nakahandang preset
 *
 *  DATA    : Wala (code lang). Ang naka-save na rule ay nasa perm_rule_tb
 *            (shared/helpers/permissions.php).
 *
 *  OUTPUT  : Mga array lang.
 * ============================================================================
 */

if (!function_exists('perm_catalog')) {

    function perm_catalog(): array
    {
        $catalog = [
            // =================================================================
            //  USER PORTAL (ITSM/user)
            // =================================================================
            'user' => [
                'label' => 'User Portal',
                'icon'  => 'bi-person-badge',
                'modules' => [
                    'tickets' => ['label' => 'Helpdesk Tickets', 'icon' => 'bi-life-preserver', 'actions' => [
                        'tickets.view_own'   => ['View', 'view', 'See their own tickets (My Tickets)'],                    // user ?page=ticket/all_tickets, ajax=fetch_tickets
                        'tickets.create'     => ['Create', 'create', 'Submit a new ticket'],                               // user: Create Ticket pop-up (?ajax=save_ticket)
                        'tickets.ai_create'  => ['Use chat assistant', 'create', 'Create a ticket through the chat bot'],   // user ajax=ai_ticket
                        'tickets.chat'       => ['Chat / reply', 'interact', 'Send messages on their ticket'],             // user ajax=send_message
                        'tickets.close_own'  => ['Close own', 'status', 'Close their own ticket'],                         // user ajax=update_ticket_status
                    ]],
                    'it_lmr' => ['label' => 'IT LMR', 'icon' => 'bi-file-earmark-text', 'actions' => [
                        'itlmr.view_own'     => ['View', 'view', 'See their own IT requests'],                             // user ?page=ticket/requests
                        'itlmr.create'       => ['Create', 'create', 'File a new IT request'],                             // user ajax=save_lmr (bago)
                        'itlmr.edit_own'     => ['Edit own', 'edit', 'Change their own request while it is still open'],  // user ajax=save_lmr (edit)
                        'itlmr.print'        => ['Print', 'print', 'Print the request form'],                              // user ?page=ticket/includes/print_request
                    ]],
                    'purch_lmr' => ['label' => 'Purchasing LMR', 'icon' => 'bi-cart3', 'actions' => [
                        'purch.view_own'     => ['View own', 'view', 'See the requests they filed'],                       // shared/purchasing/purch_table.php (purch_viewer)
                        'purch.view_dept'    => ["See department's requests", 'view', 'See all requests of their department'],
                        'purch.view_group'   => ["See company group's requests", 'view', 'See requests of the whole company group (Purchasing view)'],
                        'purch.view_all'     => ['See all companies', 'view', 'See requests of every company: Koppel, HEEC, HIMC and HI-AIRE'], // purch_table.php (purch_viewer)
                        'purch.create'       => ['Create', 'create', 'File a new purchase request (LMR)'],                 // shared/purchasing/create_request.php
                        'purch.edit_lmr_no'  => ['Change LMR number', 'edit', 'Type a custom LMR No. when creating'],      // create_request.php (lmr_no)
                        'purch.edit_own'     => ['Edit own', 'edit', 'Change their own request'],                          // user ?page=ticket/includes/edit_request
                        'purch.cancel_own'   => ['Cancel own', 'status', 'Cancel their own request while it is still Pending (kept in history)'], // cancel_lmr.php
                        'purch.update'       => ['Update request', 'status', 'Change status, purchaser, PO no. and order status'], // update_purch_request.php
                        'purch.assign_self'  => ['Assign to me', 'status', 'Take a request as the purchaser'],             // assign_request.php
                        'purch.bulk_update'  => ['Bulk update', 'status', 'Update many requests at once'],                 // bulk_update_requests.php
                        'purch.attach'       => ['Add attachments', 'interact', 'Upload files to a request'],              // lmr_attachments.php (kind=attachment)
                        'purch.attach_po'    => ['Add PO attachments', 'interact', 'Upload purchase order files'],         // lmr_attachments.php (kind=po)
                        'purch.comment'      => ['Comment', 'interact', 'Write comments in Activity'],                     // lmr_details.php (action=comment)
                        'purch.goods'        => ['Confirm goods received', 'status', 'Answer the Goods Received confirmation'], // lmr_details.php (goods_received)
                        'purch.print'        => ['Print', 'print', 'Print the LMR form'],                                  // print_request.php
                        'purch.export'       => ['Export', 'export', 'Download the list or activity as CSV'],              // purch_lmr.js exportCSV, export_activity.php
                        'purch.settings'     => ['Manage settings', 'manage', 'LMR prefixes, request categories, department users'], // lmr_settings.php, lmr_prefix.php, lmr_categories.php, lmr_dept_users.php
                    ]],
                    'u_other' => ['label' => 'Announcements & Items', 'icon' => 'bi-megaphone', 'actions' => [
                        'announce.view'      => ['View announcements', 'view', 'Read company announcements'],              // user ?page=announcement/announcements
                        'mytx.view'          => ['View my issued items', 'view', 'See items issued or lent to them'],      // user ?page=transaction/transactions
                    ]],
                ],
            ],

            // =================================================================
            //  ADMIN PORTAL (ITSM/admin)
            // =================================================================
            'admin' => [
                'label' => 'Admin Portal',
                'icon'  => 'bi-shield-lock',
                'modules' => [
                    'dashboard' => ['label' => 'Dashboard', 'icon' => 'bi-speedometer2', 'actions' => [
                        'dashboard.view'     => ['View', 'view', 'See the dashboard and charts'],                          // admin ?page=dashboard
                    ]],
                    'a_tickets' => ['label' => 'Helpdesk Tickets', 'icon' => 'bi-life-preserver', 'actions' => [
                        'atickets.view_all'      => ['View all', 'view', 'See every ticket'],                              // admin ?page=ticket/all_tickets
                        'atickets.view_assigned' => ['View assigned', 'view', 'See tickets assigned to them'],              // admin ?page=ticket/assigned_tickets
                        'atickets.create'        => ['Create', 'create', 'Create a ticket for a user'],                    // admin Create Ticket pop-up (?ajax=save_ticket)
                        'atickets.reply'         => ['Chat / reply', 'interact', 'Send messages on a ticket'],             // admin ajax=send_message
                        'atickets.update'        => ['Update status', 'status', 'Change status and ticket details'],       // update_ticket_status, update_ticket_field, update_status
                        'atickets.reassign'      => ['Reassign', 'status', 'Move a ticket to another agent'],              // ticket/includes/reassign_ticket
                    ]],
                    'a_itlmr' => ['label' => 'IT LMR', 'icon' => 'bi-file-earmark-text', 'actions' => [
                        'aitlmr.view'        => ['View', 'view', 'See all IT requests'],                                   // admin ?page=ticket/requests
                        'aitlmr.create'      => ['Create', 'create', 'File a request for a user'],                         // admin ajax=save_request (bago)
                        'aitlmr.edit'        => ['Edit', 'edit', 'Change any request'],                                    // admin ajax=save_request (edit)
                        'aitlmr.delete'      => ['Delete', 'delete', 'Remove requests'],                                   // admin ajax=delete_requests
                        'aitlmr.status'      => ['Update status', 'status', 'Approve, decline, issue or close'],           // admin ajax=update_status_lmr
                        'aitlmr.recommend'   => ['Add recommendation', 'interact', 'Write recommendations'],               // ajax=add_lmr_recommendation, crud/save_recommendation
                        'aitlmr.issuance'    => ['Link issuance', 'edit', 'Link or unlink issued items'],                  // ajax=lmr_issuance
                        'aitlmr.print'       => ['Print', 'print', 'Print the request form'],                              // ticket/print/print_request
                        'aitlmr.export'      => ['Export', 'export', 'Download as CSV'],                                  // lmr_requests.js exportCSV
                    ]],
                    'a_purch' => ['label' => 'Purchasing LMR', 'icon' => 'bi-cart3', 'actions' => [
                        'apurch.view'        => ['View all', 'view', 'See every purchase request'],                        // admin ?page=ticket/purch_lmr
                        'apurch.update'      => ['Update request', 'status', 'Change status, purchaser, PO no.'],          // admin update_purch_request / bulk
                        'apurch.export'      => ['Export', 'export', 'Download as CSV'],
                    ]],
                    'sla' => ['label' => 'SLA', 'icon' => 'bi-stopwatch', 'actions' => [
                        'sla.view'           => ['View reports', 'view', 'See SLA performance'],                           // admin ?page=ticket/sla, ajax=sla_ticket_logs
                        'sla.settings'       => ['Manage settings', 'manage', 'Targets, business hours, holidays'],        // (luma) SLA settings ay nasa Settings page na (settings.manage)
                    ]],
                    'assets' => ['label' => 'Inventory (Assets)', 'icon' => 'bi-box-seam', 'actions' => [
                        'assets.view'        => ['View', 'view', 'See all assets and asset listing'],                      // ?page=inventory/all_assets, asset_listing
                        'assets.create'      => ['Add', 'create', 'Add or copy items'],                                    // ajax=save_item, crud/copy_item
                        'assets.edit'        => ['Edit', 'edit', 'Change item details'],                                   // ajax=update_item
                        'assets.delete'      => ['Delete', 'delete', 'Remove items (one or many)'],                        // ajax=delete_items, crud/delete_item
                        'assets.issue'       => ['Issue / lend', 'status', 'Issue or borrow items to users'],              // ajax=issue_item, borrow_item
                        'assets.return'      => ['Return', 'status', 'Mark items as returned'],                           // ajax=return_transaction
                        'assets.qr'          => ['Generate QR', 'create', 'Create missing QR codes'],                      // inventory/includes/generate_missing_qr
                        'assets.export'      => ['Export', 'export', 'Download as CSV'],
                        'assets.status'      => ['Change status / location', 'status', 'In repair, missing, retired, disposed; move location; install in a desktop'], // ajax=asset_update
                        'assets.audit'       => ['Audit & data check', 'manage', 'Scan assets in a physical audit and fix record problems'],              // ?page=inventory/asset_audit, ajax=asset_audit_*, asset_check
                    ]],
                    'transactions' => ['label' => 'Issuance', 'icon' => 'bi-arrow-left-right', 'actions' => [
                        'tx.view'            => ['View', 'view', 'See all issuances and returns'],                         // ?page=inventory/transactions
                        'tx.edit'            => ['Edit', 'edit', 'Change an issuance'],                                    // ajax=update_transaction
                        'tx.print'           => ['Print', 'print', 'Print issuance and return forms'],                     // inventory/print/*
                        'tx.export'          => ['Export', 'export', 'Download as CSV'],                                  // issuance.js exportRows
                    ]],
                    'desktops' => ['label' => 'Desktops', 'icon' => 'bi-pc-display', 'actions' => [
                        'desktops.view'      => ['View', 'view', 'See desktops and their specs'],                          // ?page=inventory/desktops, ajax=get_desktop_details
                        'desktops.create'    => ['Add', 'create', 'Add a desktop'],                                        // ajax=save_desktop (bago)
                        'desktops.edit'      => ['Edit', 'edit', 'Change desktop details'],                                // ajax=save_desktop (edit)
                        'desktops.assign'    => ['Assign', 'status', 'Assign, reassign or unassign users'],                // ajax=assign_desktops
                        'desktops.qr'        => ['Generate QR', 'create', 'Create QR codes'],                              // ajax=generate_desktop_qr
                        'desktops.export'    => ['Export', 'export', 'Download as CSV'],
                    ]],
                    'credentials' => ['label' => 'Credentials', 'icon' => 'bi-key', 'actions' => [
                        'creds.view'         => ['View list', 'view', 'See systems, usernames and links'],                 // ?page=inventory/credentials, ajax=credential_get
                        'creds.reveal'       => ['Show / copy passwords', 'view', 'See or copy the actual passwords'],     // ajax=credential_secret
                        'creds.create'       => ['Add', 'create', 'Add credentials'],                                      // ajax=credential_save (bago)
                        'creds.edit'         => ['Edit', 'edit', 'Change credentials'],                                    // ajax=credential_save (edit)
                        'creds.delete'       => ['Delete', 'delete', 'Remove credentials'],                                // ajax=credential_delete
                        'creds.import'       => ['Import', 'create', 'Add many from a CSV file'],                          // ajax=import_credentials
                        'creds.export'       => ['Export', 'export', 'Download with passwords as CSV'],                    // ajax=export_credentials
                    ]],
                    'netmon' => ['label' => 'Network Monitor', 'icon' => 'bi-activity', 'actions' => [
                        'netmon.view'        => ['View', 'view', 'See the uptime board, details and incidents; Check now'],   // ?page=netmon/board, netmon/incidents, ajax=netmon_list|get|chart|events|check
                        'netmon.reveal'      => ['Show / copy passwords', 'view', 'See or copy saved login passwords'],     // ajax=netmon_secret
                        'netmon.create'      => ['Add', 'create', 'Add or copy a monitored branch / server'],              // ajax=netmon_save (bago), netmon_clone
                        'netmon.edit'        => ['Edit', 'edit', 'Change details, logins, pause and maintenance'],         // ajax=netmon_save (edit), netmon_pause, netmon_maint
                        'netmon.delete'      => ['Delete', 'delete', 'Remove an entry and its history'],                   // ajax=netmon_delete
                    ]],
                    'pcinv' => ['label' => 'PC Inventory', 'icon' => 'bi-pc-display', 'actions' => [
                        'apcinv.view'   => ['View', 'view', 'See the PC / device list and details'],                        // ?page=pcinv/devices, ajax=pcinv_list|get
                        'apcinv.scan'   => ['Scan now', 'manage', 'Run a network scan and manage scan ranges'],             // ajax=pcinv_scan
                        'apcinv.edit'   => ['Edit', 'edit', 'Edit a device, link an asset, delete'],                        // ajax=pcinv_save|delete|link
                        'apcinv.rdp'    => ['Connect RDP', 'manage', 'Open a remote desktop session to a PC'],              // ajax=pcinv_rdp
                        'apcinv.creds'  => ['Show / copy passwords', 'view', 'See or copy saved device passwords'],         // ajax=pcinv_cred
                    ]],
                    'announcements' => ['label' => 'Announcements', 'icon' => 'bi-megaphone', 'actions' => [
                        'aannounce.view'     => ['View', 'view', 'See posted announcements in the admin portal'],          // admin ?page=announcement/announcements
                        'announce.manage'    => ['Post / delete', 'manage', 'Create and remove announcements'],            // admin ?page=announcement/announcements (?ajax=announcement_api)
                    ]],
                    'a_feedback' => ['label' => 'Issues (Feedback)', 'icon' => 'bi-bug', 'actions' => [
                        'afeedback.view'     => ['View', 'view', 'See the reports sent by users'],                         // admin ?page=feedback
                        'afeedback.manage'   => ['Triage and reply', 'status', 'Change status, assign, reply and add notes'],  // ajax=feedback (update, message)
                        'afeedback.repo'     => ['GitHub issues', 'manage', 'Create, link and close GitHub issues'],        // ajax=feedback (gh_*)
                    ]],
                    'organization' => ['label' => 'Organization', 'icon' => 'bi-diagram-3', 'actions' => [
                        'org.company'        => ['Manage companies', 'manage', 'Add or edit companies'],                   // ?page=organization/company
                        'org.departments'    => ['Manage departments', 'manage', 'Add or edit departments'],               // ?page=organization/departments
                        'users.view'         => ['View users', 'view', 'See the user list and profiles'],                  // ?page=organization/users, ajax=user_profile
                        'users.create'       => ['Add users', 'create', 'Create user accounts'],                           // organization/crud/add_user
                        'users.edit'         => ['Edit users', 'edit', 'Change user details, activate or resign'],         // organization/crud/edit_user, includes/toggle_status
                        'users.password'     => ['Reset passwords', 'edit', "Change a user's password"],                   // organization/crud/change_password
                        'users.delete'       => ['Delete users', 'delete', 'Remove user accounts'],                        // organization/crud/delete_user
                        'users.export'       => ['Export / print users', 'export', 'Download or print the user list'],     // users page: Export CSV / Print
                    ]],
                    'deploy' => ['label' => 'Control Panel', 'icon' => 'bi-rocket-takeoff', 'actions' => [
                        'deploy.view'        => ['View', 'view', 'See the control panel (staging only)'],               // admin ?page=deploy
                        'deploy.commit'      => ['Commit and pull request', 'manage', 'Commit, push and merge pull requests'],
                        'deploy.db'          => ['Copy database', 'manage', 'Replace the staging database with a copy of production'],
                        'deploy.release'     => ['Release', 'manage', 'Release, transfer users and roll back production'],
                    ]],
                    'system' => ['label' => 'System', 'icon' => 'bi-gear', 'actions' => [
                        'logs.view'          => ['View logs', 'view', 'See user and system logs'],                         // ?page=logs, ajax=fetch_logs
                        'settings.manage'    => ['Manage settings', 'manage', 'System settings, backup, clear logs'],      // ?page=settings
                        'perms.manage'       => ['Manage permissions', 'manage', 'Change who can do what (this page)'],    // ?page=organization/permissions
                    ]],
                ],
            ],
        ];
        // Control Panel: sa staging lang makikita (kasama ang permissions nito)
        if (strpos(__DIR__, 'staging') === false) unset($catalog['admin']['modules']['deploy']);
        return $catalog;
    }

    /* Lahat ng key => label (pang-validate at para sa logs) */
    function perm_keys(): array
    {
        static $keys = null;
        if ($keys !== null) return $keys;
        $keys = [];
        foreach (perm_catalog() as $portal) {
            foreach ($portal['modules'] as $mod) {
                foreach ($mod['actions'] as $k => $a) {
                    $keys[$k] = $mod['label'] . ': ' . $a[0];
                }
            }
        }
        return $keys;
    }

    /*
     * ------------------------------------------------------------------------
     *  perm_builtin_presets()  -> mga nakahandang template
     * ------------------------------------------------------------------------
     *  ANO ITO : Puwedeng i-apply sa kahit anong department / position / user.
     *            Ang nasa listahan = Allow; ang wala = bumabalik sa inherit
     *            (o "not set" sa department).
     * ------------------------------------------------------------------------
     */
    function perm_builtin_presets(): array
    {
        $requester = ['tickets.view_own', 'tickets.create', 'tickets.ai_create', 'tickets.chat', 'tickets.close_own',
                      'itlmr.view_own', 'itlmr.create', 'itlmr.edit_own', 'itlmr.print',
                      'purch.view_own', 'purch.create', 'purch.edit_own', 'purch.cancel_own', 'purch.attach', 'purch.comment', 'purch.goods', 'purch.print',
                      'announce.view', 'mytx.view'];
        return [
            'requester' => ['Basic requester', 'Tickets, IT LMR and Purchasing LMR for their own requests', $requester],
            'dept_head' => ['Department head', "Basic requester + sees the whole department's purchase requests",
                            array_merge($requester, ['purch.view_dept', 'purch.export'])],
            'purchasing' => ['Purchasing staff', 'Handles purchase requests of the company group',
                            array_merge($requester, ['purch.view_dept', 'purch.view_group', 'purch.update', 'purch.assign_self',
                                                     'purch.bulk_update', 'purch.attach_po', 'purch.export'])],
            'purch_admin' => ['Purchasing admin', 'Purchasing staff + LMR settings and custom LMR numbers',
                            array_merge($requester, ['purch.view_dept', 'purch.view_group', 'purch.update', 'purch.assign_self',
                                                     'purch.bulk_update', 'purch.attach_po', 'purch.export', 'purch.edit_lmr_no', 'purch.settings', 'purch.view_all'])],
            'it_staff' => ['IT staff', 'Admin portal: tickets, IT LMR, inventory, desktops (no delete, no settings)',
                            array_merge($requester, ['dashboard.view', 'atickets.view_all', 'atickets.view_assigned', 'atickets.create',
                                'atickets.reply', 'atickets.update', 'aitlmr.view', 'aitlmr.create', 'aitlmr.edit', 'aitlmr.status',
                                'aitlmr.recommend', 'aitlmr.issuance', 'aitlmr.print', 'aitlmr.export', 'sla.view', 'assets.view', 'assets.create',
                                'assets.edit', 'assets.issue', 'assets.return', 'assets.qr', 'assets.export', 'assets.status', 'assets.audit', 'tx.view', 'tx.edit',
                                'tx.print', 'tx.export', 'desktops.view', 'desktops.create', 'desktops.edit', 'desktops.assign', 'desktops.qr',
                                'desktops.export', 'creds.view', 'apcinv.view', 'apcinv.scan', 'apcinv.rdp', 'users.view', 'aannounce.view'])],
            'viewer' => ['View only', 'Can see lists but cannot change anything', array_values(array_filter(array_keys(perm_keys()),
                            static fn($k) => in_array(perm_type($k), ['view'], true) && $k !== 'creds.reveal'))],
            'everything' => ['Full access', 'Every action in both portals (like an admin)',
                            array_values(array_filter(array_keys(perm_keys()), static fn($k) => strncmp($k, 'deploy.', 7) !== 0))],
        ];
    }

    /* Uri ng action (view, create, ...) */
    function perm_type(string $key): string
    {
        foreach (perm_catalog() as $portal) {
            foreach ($portal['modules'] as $mod) {
                if (isset($mod['actions'][$key])) return $mod['actions'][$key][1];
            }
        }
        return '';
    }
}

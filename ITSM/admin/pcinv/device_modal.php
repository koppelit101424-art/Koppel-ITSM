<?php
/*
 * ============================================================================
 *  PC INVENTORY - DEVICE DETAIL MODAL  (pcinv.js ang nagpupuno)
 *  ANO ITO : Header + KPI (CPU/RAM/Storage/Internet) + tabs:
 *            Overview / Storage / Hardware / Manage / Passwords
 * ============================================================================
 */
?>
<div class="pci-modal" id="pciModal" hidden>
    <div class="pci-modal-backdrop" data-pci-close></div>
    <div class="pci-modal-box" role="dialog" aria-modal="true" aria-labelledby="pciMTitle">
        <!-- Header: pangalan, status, hostname · IP · MAC -->
        <div class="pci-modal-head">
            <span class="pci-mico" id="pciMIco"><i class="fa-solid fa-desktop"></i></span>
            <div class="pci-mhead-main">
                <div class="pci-mtitle-row">
                    <h5 id="pciMTitle">Device</h5>
                    <span class="pci-status" id="pciMStatus"><span class="pci-dot" id="pciMDot"></span><span id="pciMStatusText"></span></span>
                </div>
                <div class="pci-modal-sub" id="pciMSub"></div>
                <div class="pci-mmeta" id="pciMMeta"></div>
            </div>
            <button type="button" class="pci-x" data-pci-close aria-label="Close"><i class="fa-solid fa-xmark"></i></button>
        </div>

        <!-- KPI: CPU / RAM / Storage / Internet (Koppel PC Monitor 1.3+) -->
        <div class="pci-kpis" id="pciKpis" hidden></div>

        <!-- Tabs -->
        <div class="pci-tabs" role="tablist" id="pciTabs">
            <button type="button" role="tab" class="pci-tab" data-tab="overview" aria-selected="true"><i class="fa-solid fa-circle-info"></i> Overview</button>
            <button type="button" role="tab" class="pci-tab" data-tab="storage" aria-selected="false"><i class="fa-solid fa-hard-drive"></i> Storage <span class="pci-tab-n" id="pciTabDiskN"></span></button>
            <button type="button" role="tab" class="pci-tab" data-tab="hardware" aria-selected="false"><i class="fa-solid fa-microchip"></i> Hardware</button>
            <button type="button" role="tab" class="pci-tab" data-tab="manage" aria-selected="false" hidden><i class="fa-solid fa-sliders"></i> Manage</button>
            <button type="button" role="tab" class="pci-tab" data-tab="passwords" aria-selected="false" hidden><i class="fa-solid fa-key"></i> Passwords <span class="pci-tab-n" id="pciTabCredN"></span></button>
        </div>

        <div class="pci-modal-body">
            <!-- OVERVIEW -->
            <section class="pci-pane" data-pane="overview" role="tabpanel">
                <div class="pci-cards2">
                    <div class="pci-card"><div class="pci-card-h"><i class="fa-regular fa-user"></i> Who &amp; what</div><dl class="pci-dl" id="pciOvIdent"></dl></div>
                    <div class="pci-card"><div class="pci-card-h"><i class="fa-solid fa-network-wired"></i> Network</div><dl class="pci-dl" id="pciOvNet"></dl></div>
                </div>
                <div class="pci-card pci-notes-card" id="pciOvNotes" hidden></div>
            </section>

            <!-- STORAGE -->
            <section class="pci-pane" data-pane="storage" role="tabpanel" hidden>
                <div class="pci-st-sum" id="pciStSum"></div>
                <div class="pci-drives" id="pciDrives"></div>
                <div id="pciUsb"></div>
            </section>

            <!-- HARDWARE -->
            <section class="pci-pane" data-pane="hardware" role="tabpanel" hidden>
                <div id="pciHw"></div>
            </section>

            <!-- MANAGE (edit + rename) -->
            <section class="pci-pane" data-pane="manage" role="tabpanel" hidden>
                <div class="pci-card" id="pciEditSec" hidden>
                    <div class="pci-card-h"><i class="fa-solid fa-pen-to-square"></i> Details in ITSM</div>
                    <div class="pci-form">
                        <label>Type
                            <select id="pciFType">
                                <option value="pc">PC (desktop)</option>
                                <option value="laptop">Laptop</option>
                                <option value="printer">Printer</option>
                                <option value="phone">IP phone</option>
                                <option value="server">Server</option>
                                <option value="other">Other</option>
                            </select>
                        </label>
                        <label>Display name <input type="text" id="pciFDisp" maxlength="150" placeholder="e.g. Accounting PC 3"></label>
                        <label>Hostname <input type="text" id="pciFHost" maxlength="255"></label>
                        <label>RDP port <input type="number" id="pciFPort" min="1" max="65535" value="3389"></label>
                        <label class="pci-check"><input type="checkbox" id="pciFRdp" checked> Allow RDP</label>
                        <label class="pci-full">Notes <textarea id="pciFNotes" rows="2" maxlength="500"></textarea></label>
                        <label class="pci-full">Linked asset
                            <span class="pci-link-row"><input type="text" id="pciFAsset" placeholder="Search asset by name / serial…" autocomplete="off">
                            <button type="button" class="pci-btn" id="pciAssetClear" title="Unlink">Unlink</button></span>
                            <ul class="pci-asset-list" id="pciAssetList" hidden></ul>
                        </label>
                        <div class="pci-form-foot"><button type="button" class="pci-btn pci-btn-primary" id="pciSave">Save</button></div>
                    </div>
                </div>

                <div class="pci-card" id="pciRenSec" hidden>
                    <div class="pci-card-h"><i class="fa-solid fa-i-cursor"></i> Windows computer name <small>applied by Koppel PC Monitor</small></div>
                    <div class="pci-ren-state" id="pciRenState" hidden></div>
                    <div class="pci-link-row">
                        <input type="text" id="pciRenName" maxlength="15" placeholder="New computer name (max 15)" autocomplete="off" style="text-transform:uppercase">
                        <button type="button" class="pci-btn pci-btn-primary" id="pciRenGo">Rename</button>
                        <button type="button" class="pci-btn" id="pciRenCancel" hidden>Cancel rename</button>
                    </div>
                    <small class="pci-hint">The PC renames itself on its next report and asks the user to restart. Domain PCs need a domain admin to rename (the message will say so).</small>
                </div>
            </section>

            <!-- PASSWORDS (vault) -->
            <section class="pci-pane" data-pane="passwords" role="tabpanel" hidden>
                <div id="pciCredSec" hidden>
                    <div class="pci-pane-note"><i class="fa-solid fa-lock"></i> Stored encrypted. Every reveal is logged.</div>
                    <ul class="pci-creds" id="pciCreds"></ul>
                    <button type="button" class="pci-btn pci-add" id="pciCredAdd" hidden><i class="fa-solid fa-plus"></i> Add a credential</button>
                </div>
            </section>
        </div>

        <div class="pci-modal-foot">
            <button type="button" class="pci-btn pci-btn-danger" id="pciDelete" hidden><i class="fa-regular fa-trash-can"></i> Delete</button>
            <span class="pci-foot-sp"></span>
            <a class="pci-btn pci-btn-rdp" id="pciRdp" hidden href="#" title="Like AnyDesk: you and the user see the same screen. They click Allow first and stay signed in. Type the PC's local admin password only."><i class="fa-solid fa-plug"></i> Connect RDP</a>
        </div>
    </div>
</div>

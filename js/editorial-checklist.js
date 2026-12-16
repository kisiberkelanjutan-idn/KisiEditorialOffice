(function () {
    'use strict';

    var cfg = window.KisiEditorialOfficeConfig || null;
    if (!cfg || !cfg.apiBaseUrl) {
        return;
    }

    var STAGE_SUB = Number(cfg.stageSubmissionId || 1);
    var STAGE_REV = Number(cfg.stageReviewId || 3);
    var dMap = cfg.decisionMap || {};

    var state = {
        contextKey: '',
        submissionId: 0,
        stageId: 0,
        reviewRoundId: 0,
        data: null,
        inlineCollapsed: false,
        saveTimer: null,
        saving: false,
        saveDirty: false,
        lastSyncedBlock: ''
    };

    function escapeHtml(str) {
        return String(str === null || str === undefined ? '' : str)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#39;');
    }

    function showToast(msg) {
        var el = document.getElementById('keo-toast');
        if (!el) {
            el = document.createElement('div');
            el.id = 'keo-toast';
            el.className = 'keo-toast';
            document.body.appendChild(el);
        }
        el.textContent = msg;
        el.classList.add('keo-show');
        clearTimeout(el._hideTimer);
        el._hideTimer = setTimeout(function () {
            el.classList.remove('keo-show');
        }, 2800);
    }

    function isSubmissionFilesTitle(text) {
        var norm = String(text || '').replace(/\s+/g, ' ').trim().toLowerCase();
        return norm === 'submission files'
            || norm === 'berkas pengajuan'
            || norm === 'file pengajuan'
            || norm === 'berkas naskah';
    }

    function isReviewFilesTitle(text) {
        var norm = String(text || '').replace(/\s+/g, ' ').trim().toLowerCase();
        return norm === 'files for review'
            || norm === 'berkas untuk review'
            || norm === 'file untuk review'
            || norm === 'berkas review';
    }

    function findTargetFilesBlock(stageId) {
        if (stageId !== STAGE_SUB && stageId !== STAGE_REV) {
            return null;
        }
        var primaryItems = document.querySelector('[data-cy="workflow-primary-items"]');
        if (!primaryItems) {
            return null;
        }
        var children = primaryItems.children;
        for (var i = 0; i < children.length; i++) {
            var child = children[i];
            if (!child || child.id === 'keo-workflow-card') {
                continue;
            }
            var headings = child.querySelectorAll('h3, h4, .text-lg-bold');
            for (var j = 0; j < headings.length; j++) {
                var txt = headings[j].textContent || '';
                if (stageId === STAGE_SUB && isSubmissionFilesTitle(txt)) {
                    return child;
                }
                if (stageId === STAGE_REV && isReviewFilesTitle(txt)) {
                    return child;
                }
            }
        }
        return null;
    }

    function detectStageAndRoundFromDom() {
        var search = window.location.search || '';
        var detectedRound = 0;

        var mRnd = search.match(/[?&]reviewRoundId=(\d+)/);
        if (mRnd) {
            detectedRound = Number(mRnd[1]);
        }

        // 1. OJS 3.5 canonical URL parameter: workflowMenuKey=workflow_<stageId>[_<reviewRoundId>]
        var mMenuKey = search.match(/[?&]workflowMenuKey=([^&#]+)/i);
        if (mMenuKey) {
            var menuKey = decodeURIComponent(mMenuKey[1] || '');
            if (/^workflow_1(?:_|$)/i.test(menuKey)) {
                return { stageId: STAGE_SUB, reviewRoundId: 0 };
            }
            var mRevMenu = menuKey.match(/^workflow_3(?:_(\d+))?$/i);
            if (mRevMenu) {
                if (mRevMenu[1]) {
                    detectedRound = Number(mRevMenu[1]);
                }
                return { stageId: STAGE_REV, reviewRoundId: detectedRound };
            }
            // Publication tabs (publication_*), Copyediting (workflow_4), Production (workflow_5), etc.: strictly hidden
            return { stageId: 0, reviewRoundId: 0 };
        }

        // 2. Explicit stageId query parameter
        var mStage = search.match(/[?&]stageId=(\d+)/);
        if (mStage) {
            var explicitStage = Number(mStage[1]);
            if (explicitStage === STAGE_SUB) {
                return { stageId: STAGE_SUB, reviewRoundId: 0 };
            }
            if (explicitStage === STAGE_REV) {
                return { stageId: STAGE_REV, reviewRoundId: detectedRound };
            }
            return { stageId: 0, reviewRoundId: 0 };
        }

        // 3. OJS 3.5 Workflow Modal heading ("Workflow: Submission" / "Workflow: Review (Round 1)")
        var dialogHeadings = document.querySelectorAll('[role="dialog"] h1, [role="dialog"] h2, .pkpWorkflow h1, .pkpWorkflow h2');
        for (var h = 0; h < dialogHeadings.length; h++) {
            var hTxt = (dialogHeadings[h].textContent || '').trim().toLowerCase();
            if (/^\s*publication\s*:/.test(hTxt) || /\b(copyediting|production|penyuntingan|produksi)\b/.test(hTxt)) {
                return { stageId: 0, reviewRoundId: 0 };
            }
            if (/workflow\s*:/.test(hTxt)) {
                if (/\b(review|penilaian|penelaahan)\b/.test(hTxt)) {
                    return { stageId: STAGE_REV, reviewRoundId: detectedRound };
                }
                if (/\b(submission|pengajuan)\b/.test(hTxt)) {
                    return { stageId: STAGE_SUB, reviewRoundId: 0 };
                }
            }
        }

        // 4. Fallback strictly to matching primary Files section when neither heading nor workflowMenuKey narrowed it
        if (findTargetFilesBlock(STAGE_REV)) {
            return { stageId: STAGE_REV, reviewRoundId: detectedRound };
        }
        if (findTargetFilesBlock(STAGE_SUB)) {
            return { stageId: STAGE_SUB, reviewRoundId: 0 };
        }

        return { stageId: 0, reviewRoundId: 0 };
    }

    function detectOjsContext() {
        var path = window.location.pathname || '';
        var search = window.location.search || '';

        // Strictly show only in Step Submission & Step Review inside the Editorial Workflow modal/view
        // (never on decision/record, author mySubmissions, authorDashboard, or reviewer reviewAssignments pages)
        if (/\/(?:decision\/record\/|authorDashboard|dashboard\/mySubmissions|dashboard\/reviewAssignments)/i.test(path)) {
            return {
                submissionId: 0,
                stageId: 0,
                reviewRoundId: 0
            };
        }

        var mWfSearch = search.match(/[?&](?:workflowSubmissionId|submissionId)=(\d+)/);
        var mWfPath = path.match(/\/workflow\/(?:index|access|submission|review)\/(\d+)/i);
        var wfSubId = mWfSearch ? Number(mWfSearch[1]) : (mWfPath ? Number(mWfPath[1]) : 0);

        if (wfSubId > 0) {
            var wfDom = detectStageAndRoundFromDom();
            if (wfDom.stageId === STAGE_SUB || wfDom.stageId === STAGE_REV) {
                return {
                    submissionId: wfSubId,
                    stageId: wfDom.stageId,
                    reviewRoundId: wfDom.reviewRoundId
                };
            }
        }

        return {
            submissionId: 0,
            stageId: 0,
            reviewRoundId: 0
        };
    }

    function buildUrl(op, params) {
        var base = (cfg.endpoints && cfg.endpoints[op])
            ? String(cfg.endpoints[op])
            : (String(cfg.apiBaseUrl).replace(/\/+$/, '') + '/' + op);
        var sep = base.indexOf('?') === -1 ? '?' : '&';
        var qs = Object.keys(params || {})
            .filter(function (k) { return params[k] !== null && params[k] !== undefined && params[k] !== ''; })
            .map(function (k) { return encodeURIComponent(k) + '=' + encodeURIComponent(String(params[k])); })
            .join('&');
        return base + (qs ? (sep + qs) : '');
    }

    function resolveCsrfToken() {
        if (cfg && cfg.csrfToken) {
            return String(cfg.csrfToken);
        }
        var meta = document.querySelector('meta[name="csrf-token"]');
        if (meta && meta.getAttribute('content')) {
            return String(meta.getAttribute('content'));
        }
        if (window.pkp && window.pkp.currentUser && window.pkp.currentUser.csrfToken) {
            return String(window.pkp.currentUser.csrfToken);
        }
        return '';
    }

    function isStageActiveInSettings(stageId) {
        if (stageId === STAGE_SUB) {
            return !!cfg.enableSubmissionStage;
        }
        if (stageId === STAGE_REV) {
            return !!cfg.enableReviewStage;
        }
        return false;
    }

    function fetchChecklistState(ctx, showFeedback) {
        var url = buildUrl('getState', {
            submissionId: ctx.submissionId,
            stageId: ctx.stageId,
            reviewRoundId: ctx.reviewRoundId
        });

        return fetch(url, { credentials: 'same-origin', cache: 'no-store' })
            .then(function (r) { return r.json(); })
            .then(function (data) {
                if (!data || !data.ok) {
                    if (showFeedback) {
                        showToast((data && data.error) ? data.error : 'Gagal memuat ulang data ceklist.');
                    }
                    return null;
                }
                if (data.stage_id) {
                    state.stageId = Number(data.stage_id);
                }
                state.data = data;
                state.reviewRoundId = Number(data.review_round_id || ctx.reviewRoundId || 0);
                state.saveDirty = false;
                initSyncedBlockBaseline();
                renderUi();
                if (showFeedback) {
                    showToast('🔄 Ceklist & riwayat terbaru dari tim editor berhasil dimuat.');
                }
                return data;
            })
            .catch(function () {
                if (showFeedback) {
                    showToast('Gagal memuat ulang ceklist karena gangguan jaringan.');
                }
                return null;
            });
    }

    function setSaveStatus(mode, text) {
        var el = document.getElementById('keo-save-status');
        if (!el) {
            return;
        }
        el.textContent = text || '';
        el.className = 'keo-save-status'
            + (mode === 'saving' ? ' keo-saving' : (mode === 'error' ? ' keo-save-error' : ''));
    }

    function buildSyncedChecklistNotesText() {
        if (!state.data) {
            return '';
        }
        var items = Array.isArray(state.data.items) ? state.data.items : [];
        var checkedMap = state.data.checked || {};
        var lines = [];
        items.forEach(function (it) {
            var key = String(it.key || '');
            var entry = checkedMap[key];
            var note = entry && entry.note ? String(entry.note).trim() : '';
            if (note !== '') {
                lines.push('- ' + String(it.title || key) + ': ' + note);
            }
        });
        return lines.join('\n');
    }

    function initSyncedBlockBaseline() {
        if (!state.data) {
            state.lastSyncedBlock = '';
            return;
        }
        var block = buildSyncedChecklistNotesText();
        var currentNote = String(state.data.editor_note || '');
        if (currentNote.trim() === '' && block !== '') {
            state.data.editor_note = block;
            state.lastSyncedBlock = block;
            return;
        }
        state.lastSyncedBlock = (block !== '' && currentNote.indexOf(block) !== -1) ? block : '';
    }

    function syncItemNotesToSummary(container) {
        if (!state.data) {
            return;
        }
        var newBlock = buildSyncedChecklistNotesText();
        var currentSummary = String(state.data.editor_note || '');
        var prevBlock = String(state.lastSyncedBlock || '');
        var updatedSummary = '';

        if (prevBlock !== '' && currentSummary.indexOf(prevBlock) !== -1) {
            updatedSummary = currentSummary
                .replace(prevBlock, newBlock)
                .replace(/\n{3,}/g, '\n\n')
                .trim();
        } else if (currentSummary.trim() === '') {
            updatedSummary = newBlock;
        } else {
            updatedSummary = newBlock !== ''
                ? (currentSummary.trim() + '\n\n' + newBlock)
                : currentSummary.trim();
        }

        state.lastSyncedBlock = newBlock;
        state.data.editor_note = updatedSummary;

        var scope = container || document.getElementById('keo-workflow-card');
        var sumTa = scope ? scope.querySelector('#keo-editor-summary-note') : document.getElementById('keo-editor-summary-note');
        if (sumTa && sumTa.value !== updatedSummary) {
            sumTa.value = updatedSummary;
        }
    }

    function buildFallbackNotesFromChecklistSelection() {
        if (!state.data) {
            return '';
        }
        var items = Array.isArray(state.data.items) ? state.data.items : [];
        var checkedMap = state.data.checked || {};
        var anyTouched = false;
        var unmetLines = [];
        var checkedLines = [];

        items.forEach(function (it) {
            var key = String(it.key || '');
            var entry = checkedMap[key] || {};
            var title = String(it.title || key);
            var note = entry.note ? String(entry.note).trim() : '';
            if (entry.checked) {
                anyTouched = true;
                checkedLines.push('- [Terpenuhi] ' + title + (note ? (': ' + note) : ''));
            } else {
                var hint = note || String(it.feedback_snippet || 'Perlu dilengkapi/diperbaiki.');
                unmetLines.push('- [Perlu Perbaikan] ' + title + ': ' + hint);
            }
        });

        if (!anyTouched) {
            return '';
        }
        if (unmetLines.length > 0) {
            return unmetLines.join('\n');
        }
        return 'Seluruh butir kelengkapan dasar telah terpenuhi:\n' + checkedLines.join('\n');
    }

    function queueSaveDraft() {
        state.saveDirty = true;
        setSaveStatus('saving', 'Menyimpan...');
        clearTimeout(state.saveTimer);
        state.saveTimer = setTimeout(saveDraftNow, 350);
    }

    function flushPendingSave() {
        clearTimeout(state.saveTimer);
        state.saveTimer = null;
        if (state.saveDirty) {
            return saveDraftNow();
        }
        return Promise.resolve(null);
    }

    function saveDraftNow() {
        if (!state.data || state.submissionId <= 0 || !state.stageId) {
            return Promise.resolve(null);
        }
        state.saving = true;
        state.saveDirty = false;
        setSaveStatus('saving', 'Menyimpan...');
        var url = buildUrl('saveState', {});
        var csrfToken = resolveCsrfToken();
        return fetch(url, {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'Content-Type': 'application/json',
                'X-Csrf-Token': csrfToken
            },
            body: JSON.stringify({
                csrfToken: csrfToken,
                submissionId: state.submissionId,
                stageId: state.stageId,
                reviewRoundId: state.reviewRoundId,
                checked: state.data.checked || {},
                editor_note: state.data.editor_note || ''
            })
        })
            .then(function (r) {
                return r.json().catch(function () { return null; }).then(function (json) {
                    if (!r.ok) {
                        return { ok: false, error: (json && json.error) ? json.error : ('HTTP ' + r.status) };
                    }
                    return json;
                });
            })
            .then(function (res) {
                state.saving = false;
                if (res && res.ok) {
                    if (res.review_round_id) {
                        state.reviewRoundId = Number(res.review_round_id);
                    }
                    state.data.checked = res.checked || state.data.checked;
                    if (res.item_editor_names && typeof res.item_editor_names === 'object') {
                        state.data.item_editor_names = res.item_editor_names;
                    }
                    if (res.last_updated_by_id) {
                        state.data.last_updated_by_id = Number(res.last_updated_by_id);
                    }
                    if (typeof res.last_updated_by_name === 'string') {
                        state.data.last_updated_by_name = res.last_updated_by_name;
                    }
                    state.data.readiness = res.readiness || state.data.readiness;
                    state.data.updated_at = res.saved_at || state.data.updated_at;
                    if (Array.isArray(res.history)) {
                        state.data.history = res.history;
                    }
                    if (res.previous_item_notes && typeof res.previous_item_notes === 'object') {
                        state.data.previous_item_notes = res.previous_item_notes;
                    }
                    updateReadinessBadges();
                    updateCollabStripDom();
                    if (res.handover_archived || Array.isArray(res.history)) {
                        refreshHistorySectionDom();
                    }
                    if (res.handover_archived) {
                        showToast('👥 Versi ceklist editor sebelumnya otomatis diarsipkan ke Riwayat Ceklist.');
                    }
                    setSaveStatus('saved', '✓ Tersimpan');
                } else {
                    state.saveDirty = true;
                    setSaveStatus('error', 'Gagal menyimpan');
                    showToast((res && res.error) ? res.error : 'Gagal menyimpan daftar ceklist. Periksa koneksi Anda.');
                }
                return res;
            })
            .catch(function () {
                state.saving = false;
                state.saveDirty = true;
                setSaveStatus('error', 'Gagal menyimpan');
                showToast('Gagal menyimpan daftar ceklist karena gangguan jaringan.');
                return null;
            });
    }

    function insertFeedbackText(text) {
        var clean = String(text || '').trim();
        if (!clean) {
            return;
        }

        // 1. Try TinyMCE editor on OJS 3.5 Decision page
        if (window.tinymce && Array.isArray(window.tinymce.editors) && window.tinymce.editors.length > 0) {
            var activeEditor = window.tinymce.editors[0];
            if (activeEditor && typeof activeEditor.getContent === 'function' && typeof activeEditor.setContent === 'function') {
                var current = activeEditor.getContent() || '';
                var addition = '<p>' + escapeHtml(clean) + '</p>';
                activeEditor.setContent(current ? (current + '\n' + addition) : addition);
                if (typeof activeEditor.fire === 'function') {
                    activeEditor.fire('change');
                }
                showToast('Saran pembinaan ditambahkan ke kotak komentar keputusan.');
                return;
            }
        }

        // 2. Try visible textarea inside Decision form
        var ta = document.querySelector('form textarea:not(.keo-textarea)');
        if (ta) {
            ta.value = ta.value ? (ta.value.trim() + '\n\n' + clean) : clean;
            ta.dispatchEvent(new Event('input', { bubbles: true }));
            ta.dispatchEvent(new Event('change', { bubbles: true }));
            showToast('Saran pembinaan ditambahkan ke kotak komentar.');
            return;
        }

        // 3. Fallback: copy to clipboard
        if (navigator.clipboard && typeof navigator.clipboard.writeText === 'function') {
            navigator.clipboard.writeText(clean).then(function () {
                showToast('Saran pembinaan disalin ke clipboard.');
            }).catch(function () {
                showToast('Salin manual: ' + clean);
            });
        } else {
            showToast('Saran pembinaan siap: ' + clean);
        }
    }

    function formatHistoryDate(rawDate) {
        var str = String(rawDate || '').trim();
        if (!str) {
            return '';
        }
        var normalized = str.indexOf('T') === -1 ? str.replace(' ', 'T') : str;
        var dt = new Date(normalized);
        if (isNaN(dt.getTime())) {
            return str;
        }
        var months = ['Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des'];
        var dd = String(dt.getDate()).padStart(2, '0');
        var mon = months[dt.getMonth()] || '';
        var yyyy = dt.getFullYear();
        var hh = String(dt.getHours()).padStart(2, '0');
        var mm = String(dt.getMinutes()).padStart(2, '0');
        return dd + ' ' + mon + ' ' + yyyy + ', ' + hh + ':' + mm;
    }

    function recordChecklistSnapshot(eventType, showNotice) {
        if (!state.data || state.submissionId <= 0 || !state.stageId) {
            return Promise.resolve(null);
        }
        clearTimeout(state.saveTimer);
        state.saveTimer = null;
        state.saveDirty = false;
        setSaveStatus('saving', 'Menyimpan riwayat...');

        var url = buildUrl('recordSnapshot', {});
        var csrfToken = resolveCsrfToken();
        return fetch(url, {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'Content-Type': 'application/json',
                'X-Csrf-Token': csrfToken
            },
            body: JSON.stringify({
                csrfToken: csrfToken,
                submissionId: state.submissionId,
                stageId: state.stageId,
                reviewRoundId: state.reviewRoundId,
                event_type: eventType || 'sent_to_author',
                checked: state.data.checked || {},
                editor_note: state.data.editor_note || ''
            })
        })
            .then(function (r) {
                return r.json().catch(function () { return null; }).then(function (json) {
                    if (!r.ok) {
                        return { ok: false, error: (json && json.error) ? json.error : ('HTTP ' + r.status) };
                    }
                    return json;
                });
            })
            .then(function (res) {
                if (res && res.ok) {
                    if (res.review_round_id) {
                        state.reviewRoundId = Number(res.review_round_id);
                    }
                    state.data.checked = res.checked || state.data.checked;
                    if (res.item_editor_names && typeof res.item_editor_names === 'object') {
                        state.data.item_editor_names = res.item_editor_names;
                    }
                    if (res.last_updated_by_id) {
                        state.data.last_updated_by_id = Number(res.last_updated_by_id);
                    }
                    if (typeof res.last_updated_by_name === 'string') {
                        state.data.last_updated_by_name = res.last_updated_by_name;
                    }
                    state.data.readiness = res.readiness || state.data.readiness;
                    state.data.updated_at = res.saved_at || state.data.updated_at;
                    if (Array.isArray(res.history)) {
                        state.data.history = res.history;
                    }
                    if (res.previous_item_notes && typeof res.previous_item_notes === 'object') {
                        state.data.previous_item_notes = res.previous_item_notes;
                    }
                    updateReadinessBadges();
                    updateCollabStripDom();
                    refreshHistorySectionDom();
                    setSaveStatus('saved', '✓ Riwayat tersimpan');
                    if (showNotice) {
                        showToast(res.logged ? '📌 Snapshot ceklist & catatan berhasil disimpan ke Riwayat.' : '✓ Ceklist sudah tersimpan pada riwayat terbaru.');
                    }
                } else {
                    setSaveStatus('error', 'Gagal menyimpan riwayat');
                    if (showNotice) {
                        showToast((res && res.error) ? res.error : 'Gagal menyimpan riwayat ceklist.');
                    }
                }
                return res;
            })
            .catch(function () {
                setSaveStatus('error', 'Gagal menyimpan riwayat');
                if (showNotice) {
                    showToast('Gagal menyimpan riwayat ceklist karena gangguan jaringan.');
                }
                return null;
            });
    }

    function buildCollabStripHtml(data) {
        var lastByName = String((data && data.last_updated_by_name) || '').trim();
        var lastById = Number((data && data.last_updated_by_id) || 0);
        var currentUid = Number((data && data.current_user_id) || 0);
        var whenTxt = formatHistoryDate(data && data.updated_at);
        if (!lastByName && !whenTxt) {
            return '';
        }
        var isColleague = (lastById > 0 && currentUid > 0 && lastById !== currentUid);
        var html = '<div class="keo-collab-strip' + (isColleague ? ' keo-collab-colleague' : '') + '">';
        html += '<span>' + (isColleague ? '👥' : '👤') + ' Terakhir diperbarui oleh <strong>' + escapeHtml(lastByName || 'Tim Editor') + '</strong>' + (whenTxt ? (' &middot; ' + escapeHtml(whenTxt)) : '') + '</span>';
        html += '<span class="keo-collab-tag">Dibagikan ke seluruh tim editor</span>';
        html += '</div>';
        return html;
    }

    function updateCollabStripDom() {
        var el = document.getElementById('keo-collab-strip-wrap');
        if (!el || !state.data) {
            return;
        }
        var html = buildCollabStripHtml(state.data);
        el.innerHTML = html;
        el.style.display = html ? 'block' : 'none';
    }

    function buildHistorySectionHtml(data) {
        var history = Array.isArray(data && data.history) ? data.history : [];
        var lastByName = String((data && data.last_updated_by_name) || '').trim();
        var lastById = Number((data && data.last_updated_by_id) || 0);
        var currentUid = Number((data && data.current_user_id) || 0);
        var isColleagueActive = (lastById > 0 && currentUid > 0 && lastById !== currentUid);

        if (history.length === 0) {
            if (!isColleagueActive) {
                return '';
            }
            var whenColleague = formatHistoryDate(data && data.updated_at);
            return '<div class="keo-history-header">' +
                '<div class="keo-history-header-title"><strong>🕘 Riwayat Ceklist Bersama Tim Editor</strong></div>' +
                '<div class="keo-history-shared-note">👥 Ceklist aktif di atas terakhir diisi oleh <strong>' + escapeHtml(lastByName || 'Editor sebelumnya') + '</strong>' + (whenColleague ? (' (' + escapeHtml(whenColleague) + ')') : '') + '. Jika Anda memperbarui ceklist ini, versi dari editor sebelumnya akan otomatis diarsipkan di bagian Riwayat ini agar tetap dapat dilihat seluruh tim editor.</div>' +
                '</div>';
        }

        var out = '<div class="keo-history-header">';
        out += '<div class="keo-history-header-title"><strong>🕘 Riwayat Ceklist Sebelumnya</strong> <span class="keo-badge keo-badge-std">' + history.length + ' catatan</span> <span class="keo-badge keo-hist-badge-shared">👥 Terbuka bagi seluruh editor</span></div>';
        out += '<div class="keo-history-header-sub">Seluruh editor yang bertugas pada naskah ini dapat melihat langsung butir yang sebelumnya diberi catatan tanpa perlu membuka kolom Discussion.</div>';
        out += '</div>';

        out += '<div class="keo-history-list">';
        history.forEach(function (h, idx) {
            var isOpen = (idx === 0);
            var eventType = String(h.event_type || '');
            var eventIcon = eventType === 'sent_to_author'
                ? '✉️'
                : (eventType === 'decision'
                    ? '⚖️'
                    : (eventType === 'editor_handover' ? '👥' : (eventType === 'stage_draft' ? '📋' : '📌')));
            var eventBadgeCls = eventType === 'sent_to_author'
                ? 'keo-hist-badge-sent'
                : (eventType === 'decision'
                    ? 'keo-hist-badge-decision'
                    : (eventType === 'editor_handover' ? 'keo-hist-badge-handover' : 'keo-hist-badge-stage'));
            var notedItems = Array.isArray(h.noted_items) ? h.noted_items : [];
            var allItems = Array.isArray(h.items) ? h.items : [];
            var coreChecked = Number(h.core_checked || 0);
            var coreTotal = Number(h.core_total || 0);
            var formattedDate = formatHistoryDate(h.updated_at);
            var editorName = String(h.editor_name || '').trim();
            var cardId = 'keo-hist-card-' + idx;

            out += '<div class="keo-history-card' + (isOpen ? ' keo-history-open' : '') + '" id="' + cardId + '">';
            out += '<button type="button" class="keo-history-card-toggle" data-keo-toggle-history="' + cardId + '" aria-expanded="' + (isOpen ? 'true' : 'false') + '">';
            out += '<div class="keo-history-meta-left">';
            out += '<span class="keo-badge ' + eventBadgeCls + '">' + eventIcon + ' ' + escapeHtml(h.event_label || 'Riwayat Ceklist') + '</span>';
            out += '<span class="keo-badge keo-badge-std">' + escapeHtml(h.stage_label || '') + '</span>';
            if (editorName) {
                out += '<span class="keo-badge keo-hist-badge-editor">👤 ' + escapeHtml(editorName) + '</span>';
            }
            if (coreTotal > 0) {
                out += '<span class="keo-badge ' + (coreChecked >= coreTotal ? 'keo-badge-ok' : 'keo-badge-warn') + '">CORE ' + coreChecked + '/' + coreTotal + '</span>';
            }
            if (notedItems.length > 0) {
                out += '<span class="keo-badge keo-badge-rec">📝 ' + notedItems.length + ' butir bercatatan</span>';
            }
            out += '</div>';
            out += '<div class="keo-history-meta-right">';
            if (formattedDate) {
                out += '<span>' + escapeHtml(formattedDate) + '</span>';
            }
            out += '<span class="keo-history-chevron">' + (isOpen ? '▾' : '▸') + '</span>';
            out += '</div>';
            out += '</button>';

            out += '<div class="keo-history-card-body">';

            if (notedItems.length > 0) {
                out += '<div class="keo-history-subhead">Butir yang Diberi Catatan:</div>';
                out += '<ul class="keo-history-notes-list">';
                notedItems.forEach(function (ni) {
                    out += '<li class="keo-history-note-item">';
                    out += '<div class="keo-history-note-title"><span>' + (ni.checked ? '☑️' : '⬜') + '</span><strong>' + escapeHtml(ni.title || ni.key || '') + '</strong></div>';
                    out += '<div class="keo-history-note-text">' + escapeHtml(ni.note || '') + '</div>';
                    out += '</li>';
                });
                out += '</ul>';
            }

            var rawSummary = String(h.editor_note || '').trim();
            var generatedBullets = notedItems.map(function (ni) {
                return '- ' + String(ni.title || ni.key || '') + ': ' + String(ni.note || '').trim();
            }).join('\n').trim();
            if (rawSummary !== '' && (notedItems.length === 0 || rawSummary !== generatedBullets)) {
                out += '<div class="keo-history-subhead">Catatan Keputusan Editor:</div>';
                out += '<div class="keo-history-summary-note">' + escapeHtml(rawSummary) + '</div>';
            } else if (notedItems.length === 0 && rawSummary === '') {
                out += '<div class="keo-history-empty-note">Tidak ada catatan teks pada riwayat ini (hanya status centang ceklist).</div>';
            }

            if (allItems.length > 0) {
                var detailId = 'keo-hist-all-' + idx;
                out += '<div class="keo-history-all-wrap">';
                out += '<button type="button" class="keo-btn-mini" data-keo-toggle-hist-items="' + detailId + '">Lihat status semua ' + allItems.length + ' butir ▾</button>';
                out += '<ul class="keo-history-all-list" id="' + detailId + '">';
                allItems.forEach(function (ai) {
                    out += '<li class="keo-history-all-item ' + (ai.checked ? 'is-checked' : 'is-unchecked') + '">';
                    out += '<span>' + (ai.checked ? '✅' : '⬜') + '</span>';
                    out += '<span>' + escapeHtml(ai.title || ai.key || '') + '</span>';
                    out += '</li>';
                });
                out += '</ul>';
                out += '</div>';
            }

            out += '</div>';
            out += '</div>';
        });
        out += '</div>';

        return out;
    }

    function bindHistoryInteractions(scope) {
        if (!scope) {
            return;
        }
        scope.querySelectorAll('[data-keo-toggle-history]').forEach(function (btn) {
            btn.addEventListener('click', function () {
                var cardId = btn.getAttribute('data-keo-toggle-history');
                var card = scope.querySelector('#' + cardId);
                if (!card) {
                    return;
                }
                var isNowOpen = card.classList.toggle('keo-history-open');
                btn.setAttribute('aria-expanded', isNowOpen ? 'true' : 'false');
                var chev = btn.querySelector('.keo-history-chevron');
                if (chev) {
                    chev.textContent = isNowOpen ? '▾' : '▸';
                }
            });
        });

        scope.querySelectorAll('[data-keo-toggle-hist-items]').forEach(function (btn) {
            btn.addEventListener('click', function () {
                var targetId = btn.getAttribute('data-keo-toggle-hist-items');
                var listEl = scope.querySelector('#' + targetId);
                if (!listEl) {
                    return;
                }
                var open = listEl.classList.toggle('keo-open');
                var baseTxt = btn.textContent.replace(/[▾▴]\s*$/, '').trim();
                btn.textContent = baseTxt + (open ? ' ▴' : ' ▾');
            });
        });
    }

    function refreshHistorySectionDom() {
        var card = document.getElementById('keo-workflow-card');
        if (!card || !state.data) {
            return;
        }
        var section = card.querySelector('#keo-history-section');
        if (!section) {
            return;
        }
        var histHtml = buildHistorySectionHtml(state.data);
        section.innerHTML = histHtml;
        section.style.display = histHtml ? 'block' : 'none';
        bindHistoryInteractions(section);

        var jumpBtn = card.querySelector('#keo-jump-history');
        var histCount = Array.isArray(state.data.history) ? state.data.history.length : 0;
        if (jumpBtn) {
            if (histCount > 0) {
                jumpBtn.style.display = 'inline-flex';
                jumpBtn.textContent = '🕘 Riwayat Sebelumnya (' + histCount + ')';
            } else {
                jumpBtn.style.display = 'none';
            }
        }
    }

    function buildChecklistBodyHtml(data) {
        var items = Array.isArray(data.items) ? data.items : [];
        var checkedMap = data.checked || {};
        var prevNotesMap = data.previous_item_notes || {};
        var itemEditorNames = data.item_editor_names || {};
        var currentUid = Number(data.current_user_id || 0);
        var auto = data.auto_check || {};
        var readiness = data.readiness || {};
        var history = Array.isArray(data.history) ? data.history : [];

        var coreItems = items.filter(function (it) { return it.tier !== 'recommended'; });
        var recItems = items.filter(function (it) { return it.tier === 'recommended'; });

        var isHardGate = (data.enforcement_mode === 'hard_gate');

        var readyBadgeClass = (readiness.missing_core && readiness.missing_core.length === 0)
            ? 'keo-badge keo-badge-ok'
            : 'keo-badge keo-badge-warn';

        var coreChecked = Number(readiness.core_checked || 0);
        var coreTotal = Number(readiness.core_total || 0);
        var corePct = coreTotal > 0 ? Math.round((coreChecked / coreTotal) * 100) : 100;

        var html = '';

        html += '<div class="keo-status-strip">';
        html += '<div class="keo-status-strip-row">';
        html += '<div><strong>CORE:</strong> <span id="keo-core-counter" class="' + readyBadgeClass + '">' +
            coreChecked + '/' + coreTotal + ' (' + corePct + '%)</span>';
        if (recItems.length > 0) {
            html += ' &middot; <strong>GOLD STANDARD:</strong> <span id="keo-rec-counter" class="keo-badge keo-badge-rec">' +
                Number(readiness.recommended_checked || 0) + '/' + Number(readiness.recommended_total || 0) + '</span>';
        }
        html += '</div>';
        html += '<div style="display:flex;align-items:center;gap:6px;flex-wrap:wrap;">';
        html += '<button type="button" class="keo-btn-mini keo-btn-history-jump" id="keo-jump-history" style="' + (history.length > 0 ? 'display:inline-flex;' : 'display:none;') + '">🕘 Riwayat Sebelumnya (' + history.length + ')</button>';
        if (isHardGate) {
            html += '<div class="keo-badge keo-badge-std">Hard Gate (Wajib CORE)</div>';
        }
        html += '</div>';
        html += '</div>';
        html += '<div class="keo-progress-track keo-progress-track-light"><div class="keo-progress-fill" id="keo-strip-progress-fill" style="width:' + corePct + '%;"></div></div>';
        var collabHtml = buildCollabStripHtml(data);
        html += '<div id="keo-collab-strip-wrap" style="' + (collabHtml ? 'display:block;' : 'display:none;') + '">' + collabHtml + '</div>';
        html += '</div>';

        // Auto-check signals & category template guidance
        html += '<div class="keo-autocheck-box">';
        html += '<div class="keo-autocheck-title">🔎 Indikator ' + escapeHtml(auto.article_category || 'Artikel') + '</div>';
        if (auto.category_template_hint) {
            html += '<div class="keo-hint-banner">' + escapeHtml(auto.category_template_hint) + '</div>';
        }
        var signals = Array.isArray(auto.signals) ? auto.signals : [];
        if (signals.length > 0) {
            html += '<ul class="keo-signal-list">';
            signals.forEach(function (sig) {
                html += '<li class="keo-signal-item"><span>' + (sig.ok ? '✅' : '⚠️') + '</span><span>' + escapeHtml(sig.label) + '</span></li>';
            });
            html += '</ul>';
        }
        html += '</div>';

        function renderGroup(groupItems, headingTitle, tierBadgeClass, tierLabel) {
            if (groupItems.length === 0) {
                return '';
            }
            var out = '<div class="keo-tier-heading"><span>' + escapeHtml(headingTitle) + '</span>' +
                (tierLabel ? ('<span class="keo-badge ' + tierBadgeClass + '">' + escapeHtml(tierLabel) + '</span>') : '') +
                '</div>';
            groupItems.forEach(function (it) {
                var key = String(it.key || '');
                var entry = checkedMap[key] || {};
                var isChecked = !!entry.checked;
                var noteVal = String(entry.note || '');
                var prevItem = prevNotesMap[key] || null;
                var prevNoteText = prevItem && prevItem.note ? String(prevItem.note).trim() : '';
                var itemEditorId = Number(entry.updated_by || 0);
                var itemEditorName = String(itemEditorNames[key] || '').trim();
                var itemUpdatedAt = formatHistoryDate(entry.updated_at);
                out += '<div class="keo-item-card' + (isChecked ? ' keo-item-checked' : '') + '" data-keo-item="' + escapeHtml(key) + '">';
                out += '<div class="keo-item-row">';
                out += '<input type="checkbox" id="keo-chk-' + escapeHtml(key) + '" data-keo-chk="' + escapeHtml(key) + '"' + (isChecked ? ' checked' : '') + ' />';
                out += '<div class="keo-item-content">';
                out += '<label class="keo-item-title" for="keo-chk-' + escapeHtml(key) + '">' + escapeHtml(it.title || '') + '</label>';
                if (it.description) {
                    out += '<div class="keo-item-desc">' + escapeHtml(it.description) + '</div>';
                }
                if ((isChecked || noteVal.trim() !== '') && itemEditorName !== '' && itemEditorId > 0 && currentUid > 0 && itemEditorId !== currentUid) {
                    out += '<div class="keo-item-author-meta">✍️ Diisi oleh <strong>' + escapeHtml(itemEditorName) + '</strong>' + (itemUpdatedAt ? (' &middot; ' + escapeHtml(itemUpdatedAt)) : '') + '</div>';
                }
                if (prevNoteText !== '') {
                    var prevWhen = formatHistoryDate(prevItem.updated_at);
                    var prevMeta = [prevItem.stage_label || '', prevItem.editor_name || '', prevWhen].filter(Boolean).join(' · ');
                    if (noteVal.trim() !== prevNoteText) {
                        out += '<div class="keo-prev-item-note">';
                        out += '<span class="keo-prev-item-note-label">🕘 Catatan sebelumnya' + (prevMeta ? (' (' + escapeHtml(prevMeta) + ')') : '') + ':</span> ';
                        out += '<span class="keo-prev-item-note-text">' + escapeHtml(prevNoteText) + '</span>';
                        out += '</div>';
                    } else {
                        out += '<div class="keo-prev-item-note keo-prev-item-note-compact">';
                        out += '<span class="keo-prev-item-note-label">🕘 Tercatat di riwayat sebelumnya' + (prevMeta ? (' (' + escapeHtml(prevMeta) + ')') : '') + '</span>';
                        out += '</div>';
                    }
                }
                out += '<div class="keo-item-actions">';
                if (it.feedback_snippet) {
                    out += '<button type="button" class="keo-btn-mini" data-keo-copy-snippet="' + escapeHtml(key) + '">📋 Salin Saran Pembinaan</button>';
                }
                out += '<button type="button" class="keo-btn-mini" data-keo-toggle-note="' + escapeHtml(key) + '">' + (noteVal ? '📝 Catatan (terisi)' : '📝 Catatan') + '</button>';
                out += '</div>';
                out += '<div class="keo-item-note-wrap' + (noteVal ? ' keo-open' : '') + '" id="keo-note-wrap-' + escapeHtml(key) + '">';
                out += '<textarea class="keo-textarea" rows="2" placeholder="Catatan internal editor untuk butir ini..." data-keo-item-note="' + escapeHtml(key) + '">' + escapeHtml(noteVal) + '</textarea>';
                out += '</div>';
                out += '</div></div></div>';
            });
            return out;
        }

        html += renderGroup(coreItems, 'CORE', '', '');
        html += renderGroup(recItems, 'GOLD STANDARD', '', '');

        html += '<div class="keo-summary-box">';
        html += '<div style="display:flex;justify-content:space-between;align-items:center;gap:8px;margin-bottom:6px;flex-wrap:wrap;">';
        html += '<div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">';
        html += '<strong style="font-size:12.5px;">Catatan Keputusan Internal Editor</strong>';
        html += '<span id="keo-save-status" class="keo-save-status">' + (data.updated_at ? '✓ Tersimpan' : '') + '</span>';
        html += '</div>';
        html += '<div style="display:flex;align-items:center;gap:6px;flex-wrap:wrap;">';
        html += '<button type="button" class="keo-btn-mini" id="keo-save-snapshot-btn" title="Arsipkan status ceklist &amp; catatan saat ini ke Riwayat Ceklist">📌 Simpan ke Riwayat</button>';
        html += '<button type="button" class="keo-btn-send-author" id="keo-send-to-author">✉️ Kirim Catatan kepada Penulis</button>';
        html += '</div>';
        html += '</div>';
        html += '<textarea class="keo-textarea" id="keo-editor-summary-note" rows="4" placeholder="Ringkasan pertimbangan editor (otomatis tersinkron dari catatan butir ceklist; dapat ditambah/diedit manual)...">' + escapeHtml(data.editor_note || '') + '</textarea>';
        html += '</div>';

        var historyHtml = buildHistorySectionHtml(data);
        html += '<div id="keo-history-section" class="keo-history-section" style="' + (historyHtml ? 'display:block;' : 'display:none;') + '">' + historyHtml + '</div>';

        return html;
    }

    function bindChecklistInteractions(container) {
        if (!container || !state.data) {
            return;
        }
        var items = Array.isArray(state.data.items) ? state.data.items : [];
        var byKey = {};
        items.forEach(function (it) { byKey[it.key] = it; });

        container.querySelectorAll('[data-keo-chk]').forEach(function (chk) {
            chk.addEventListener('change', function () {
                var key = chk.getAttribute('data-keo-chk');
                if (!state.data.checked) {
                    state.data.checked = {};
                }
                var prev = state.data.checked[key] || {};
                state.data.checked[key] = {
                    checked: !!chk.checked,
                    note: prev.note || '',
                    updated_at: new Date().toISOString()
                };
                var card = chk.closest('.keo-item-card');
                if (card) {
                    card.classList.toggle('keo-item-checked', !!chk.checked);
                    if (chk.checked) {
                        card.classList.remove('keo-item-highlight');
                    }
                }
                recomputeLocalReadiness();
                queueSaveDraft();
            });
        });

        container.querySelectorAll('[data-keo-toggle-note]').forEach(function (btn) {
            btn.addEventListener('click', function () {
                var key = btn.getAttribute('data-keo-toggle-note');
                var wrap = container.querySelector('#keo-note-wrap-' + key);
                if (wrap) {
                    wrap.classList.toggle('keo-open');
                    if (wrap.classList.contains('keo-open')) {
                        var noteTa = wrap.querySelector('textarea');
                        if (noteTa) {
                            noteTa.focus();
                        }
                    }
                }
            });
        });

        container.querySelectorAll('[data-keo-item-note]').forEach(function (ta) {
            ta.addEventListener('input', function () {
                var key = ta.getAttribute('data-keo-item-note');
                if (!state.data.checked) {
                    state.data.checked = {};
                }
                var prev = state.data.checked[key] || {};
                state.data.checked[key] = {
                    checked: !!prev.checked,
                    note: ta.value,
                    updated_at: new Date().toISOString()
                };
                var toggleBtn = container.querySelector('[data-keo-toggle-note="' + key + '"]');
                if (toggleBtn) {
                    toggleBtn.textContent = String(ta.value || '').trim() ? '📝 Catatan (terisi)' : '📝 Catatan';
                }
                syncItemNotesToSummary(container);
                queueSaveDraft();
            });
            ta.addEventListener('blur', function () {
                flushPendingSave();
            });
        });

        container.querySelectorAll('[data-keo-copy-snippet]').forEach(function (btn) {
            btn.addEventListener('click', function () {
                var key = btn.getAttribute('data-keo-copy-snippet');
                var item = byKey[key];
                if (item && item.feedback_snippet) {
                    insertFeedbackText(item.feedback_snippet);
                }
            });
        });

        var sendAuthorBtn = container.querySelector('#keo-send-to-author');
        if (sendAuthorBtn) {
            sendAuthorBtn.addEventListener('click', function () {
                openDiscussionWithEditorNotes(container, sendAuthorBtn);
            });
        }

        var saveSnapBtn = container.querySelector('#keo-save-snapshot-btn');
        if (saveSnapBtn) {
            saveSnapBtn.addEventListener('click', function () {
                syncItemNotesToSummary(container);
                recordChecklistSnapshot('manual_snapshot', true);
            });
        }

        var jumpHistBtn = container.querySelector('#keo-jump-history');
        if (jumpHistBtn) {
            jumpHistBtn.addEventListener('click', function () {
                var sec = container.querySelector('#keo-history-section');
                if (sec && typeof sec.scrollIntoView === 'function') {
                    sec.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
                }
            });
        }

        bindHistoryInteractions(container.querySelector('#keo-history-section'));

        var sumTa = container.querySelector('#keo-editor-summary-note');
        if (sumTa) {
            sumTa.addEventListener('input', function () {
                state.data.editor_note = sumTa.value;
                queueSaveDraft();
            });
            sumTa.addEventListener('blur', function () {
                flushPendingSave();
            });
        }
    }

    function formatNotesHtmlForTinyMce(plainText) {
        return String(plainText || '')
            .replace(/\r\n/g, '\n')
            .split(/\n{2,}/)
            .map(function (paragraph) {
                return '<p>' + escapeHtml(paragraph).replace(/\n/g, '<br>') + '</p>';
            })
            .join('');
    }

    function buildDiscussionSubject() {
        return 'Editor Notes, Needs Attention';
    }

    function buildDiscussionMessageBody(notesText) {
        return 'Dear Corresponding Authors\n\n'
            + 'Thank you for submitting your manuscript to our journal. Following the editorial assessment, several comments and recommendations have been provided that require your attention before the manuscript can proceed to the next stage of the publication process.\n\n'
            + String(notesText || '').trim() + '\n\n'
            + 'regards,\nEditor';
    }

    function findAddDiscussionButton() {
        var primaryItems = document.querySelector('[data-cy="workflow-primary-items"]');
        if (!primaryItems) {
            return null;
        }
        return primaryItems.querySelector('[id^="component-grid-queries-queriesgrid-"] a.pkp_linkaction_addQuery')
            || primaryItems.querySelector('a.pkp_linkaction_addQuery')
            || primaryItems.querySelector('a[href*="add-query"]');
    }

    function findTinyMceEditorForTextarea(commentTa) {
        var tm = window.tinymce || window.tinyMCE || null;
        if (!tm || !commentTa) {
            return null;
        }
        var ed = null;
        if (commentTa.id && typeof tm.get === 'function') {
            ed = tm.get(commentTa.id);
        }
        if (!ed && Array.isArray(tm.editors)) {
            for (var i = 0; i < tm.editors.length; i++) {
                var candidate = tm.editors[i];
                if (candidate && candidate.targetElm === commentTa) {
                    ed = candidate;
                    break;
                }
            }
        }
        return ed;
    }

    function syncDiscussionRichTextEditor(ed, commentTa, messageHtml) {
        if (!ed || !ed.initialized || (typeof ed.getBody === 'function' && !ed.getBody())) {
            return false;
        }
        if (typeof ed.setContent === 'function') {
            ed.setContent(messageHtml);
        }
        if (typeof ed.save === 'function') {
            ed.save();
        }
        if (commentTa && !String(commentTa.value || '').trim()) {
            commentTa.value = messageHtml;
        }
        if (typeof ed.setDirty === 'function') {
            ed.setDirty(true);
        }
        if (typeof ed.fire === 'function') {
            ed.fire('change');
        }
        if (commentTa) {
            commentTa.dispatchEvent(new Event('input', { bubbles: true }));
            commentTa.dispatchEvent(new Event('change', { bubbles: true }));
        }
        return true;
    }

    function populateOjsDiscussionForm(formEl, subjectText, messagePlain, messageHtml) {
        if (!formEl) {
            return;
        }

        // 1. Check all participant checkboxes in the list
        formEl.querySelectorAll('input[type="checkbox"][name="users[]"]').forEach(function (chk) {
            if (!chk.checked) {
                chk.checked = true;
                chk.dispatchEvent(new Event('change', { bubbles: true }));
            }
        });

        // 2. Keep "choose a predefined message..." empty without triggering template AJAX overwrite when already empty
        var tplSelect = formEl.querySelector('select#template, select[name="template"]');
        if (tplSelect && tplSelect.value !== '') {
            tplSelect.value = '';
            tplSelect.selectedIndex = 0;
        }

        // 3. Populate Subject
        var subjInput = formEl.querySelector('input[name="subject"]');
        if (subjInput) {
            subjInput.value = subjectText;
            subjInput.dispatchEvent(new Event('input', { bubbles: true }));
            subjInput.dispatchEvent(new Event('change', { bubbles: true }));
        }

        // 4. Populate Message (underlying textarea + async-initialized TinyMCE 7 editor)
        var commentTa = formEl.querySelector('textarea[name="comment"]');
        if (commentTa) {
            commentTa.value = messageHtml;
            commentTa.dispatchEvent(new Event('input', { bubbles: true }));
            commentTa.dispatchEvent(new Event('change', { bubbles: true }));

            var tries = 0;
            var maxTries = 60;
            var initHooked = false;
            var applyToTinyMce = function () {
                var ed = findTinyMceEditorForTextarea(commentTa);
                if (!ed) {
                    return false;
                }
                if (syncDiscussionRichTextEditor(ed, commentTa, messageHtml)) {
                    return true;
                }
                if (!initHooked && typeof ed.once === 'function') {
                    initHooked = true;
                    ed.once('init', function () {
                        syncDiscussionRichTextEditor(ed, commentTa, messageHtml);
                    });
                }
                return false;
            };

            if (!applyToTinyMce()) {
                var mceTimer = setInterval(function () {
                    tries++;
                    if (applyToTinyMce() || tries >= maxTries) {
                        clearInterval(mceTimer);
                    }
                }, 100);
            }

            // Guarantee TinyMCE -> textarea synchronization right before OJS validates/submits queryForm
            if (!formEl.getAttribute('data-keo-query-bound')) {
                formEl.setAttribute('data-keo-query-bound', '1');
                var ensureSyncedBeforeSubmit = function () {
                    var liveEd = findTinyMceEditorForTextarea(commentTa);
                    if (liveEd && liveEd.initialized && typeof liveEd.save === 'function') {
                        liveEd.save();
                    }
                    var tm = window.tinymce || window.tinyMCE || null;
                    if (tm && typeof tm.triggerSave === 'function') {
                        tm.triggerSave();
                    }
                    if (!String(commentTa.value || '').trim()) {
                        commentTa.value = messageHtml;
                    }
                };
                formEl.addEventListener('submit', ensureSyncedBeforeSubmit, true);
                formEl.querySelectorAll('.submitFormButton, button[type="submit"], button[id^="submitFormButton"]').forEach(function (submitBtn) {
                    submitBtn.addEventListener('click', ensureSyncedBeforeSubmit, true);
                });
            }
        }
    }

    function openDiscussionWithEditorNotes(container, triggerBtn) {
        syncItemNotesToSummary(container);
        var noteText = String((state.data && state.data.editor_note) || '').trim();
        if (noteText === '') {
            var generatedFromChecklist = buildFallbackNotesFromChecklistSelection();
            if (generatedFromChecklist !== '') {
                noteText = generatedFromChecklist;
                state.data.editor_note = generatedFromChecklist;
                var scope = container || document.getElementById('keo-workflow-card');
                var summaryBox = scope ? scope.querySelector('#keo-editor-summary-note') : document.getElementById('keo-editor-summary-note');
                if (summaryBox) {
                    summaryBox.value = generatedFromChecklist;
                }
                queueSaveDraft();
            }
        }

        if (noteText === '') {
            showToast('Centang butir ceklist atau isi Catatan Keputusan Internal Editor terlebih dahulu.');
            var sumTa = (container || document).querySelector('#keo-editor-summary-note');
            if (sumTa) {
                sumTa.focus();
            }
            return;
        }

        var addBtn = findAddDiscussionButton();
        if (!addBtn) {
            showToast('Tombol Add discussion tidak ditemukan pada tahap workflow ini.');
            return;
        }

        if (triggerBtn) {
            triggerBtn.disabled = true;
        }

        var existingForms = Array.prototype.slice.call(document.querySelectorAll('form#queryForm'));
        var subjectText = buildDiscussionSubject();
        var messagePlain = buildDiscussionMessageBody(noteText);
        var messageHtml = formatNotesHtmlForTinyMce(messagePlain);

        recordChecklistSnapshot('sent_to_author', false).finally(function () {
            var liveAddBtn = findAddDiscussionButton() || addBtn;
            if (!liveAddBtn) {
                if (triggerBtn) {
                    triggerBtn.disabled = false;
                }
                showToast('Tombol Add discussion tidak ditemukan pada tahap workflow ini.');
                return;
            }
            liveAddBtn.click();

            var elapsed = 0;
            var pollMs = 120;
            var timeoutMs = 12000;
            var waitTimer = setInterval(function () {
                elapsed += pollMs;
                var allForms = document.querySelectorAll('form#queryForm');
                var newForm = null;
                for (var i = allForms.length - 1; i >= 0; i--) {
                    if (existingForms.indexOf(allForms[i]) === -1) {
                        newForm = allForms[i];
                        break;
                    }
                }
                if (!newForm && allForms.length > 0 && elapsed > 300) {
                    newForm = allForms[allForms.length - 1];
                }

                if (newForm) {
                    var hasUsersOrSubject = newForm.querySelector('input[name="subject"]')
                        || newForm.querySelector('input[type="checkbox"][name="users[]"]');
                    if (hasUsersOrSubject) {
                        clearInterval(waitTimer);
                        populateOjsDiscussionForm(newForm, subjectText, messagePlain, messageHtml);
                        if (triggerBtn) {
                            triggerBtn.disabled = false;
                        }
                        showToast('Form Add discussion terisi. Periksa daftar participants & pesan lalu klik OK untuk mengirim.');
                        return;
                    }
                }

                if (elapsed >= timeoutMs) {
                    clearInterval(waitTimer);
                    if (triggerBtn) {
                        triggerBtn.disabled = false;
                    }
                    showToast('Modal Add discussion lambat merespons. Silakan isi catatan manual jika belum terisi.');
                }
            }, pollMs);
        });
    }

    function recomputeLocalReadiness() {
        if (!state.data) {
            return;
        }
        var items = Array.isArray(state.data.items) ? state.data.items : [];
        var checkedMap = state.data.checked || {};
        var coreTotal = 0, coreChecked = 0, recTotal = 0, recChecked = 0;
        var missingCore = [];

        items.forEach(function (it) {
            var isChk = !!(checkedMap[it.key] && checkedMap[it.key].checked);
            if (it.tier === 'recommended') {
                recTotal++;
                if (isChk) recChecked++;
            } else {
                coreTotal++;
                if (isChk) {
                    coreChecked++;
                } else {
                    missingCore.push({ key: it.key, title: it.title });
                }
            }
        });

        if (!state.data.readiness) {
            state.data.readiness = {};
        }
        state.data.readiness.core_total = coreTotal;
        state.data.readiness.core_checked = coreChecked;
        state.data.readiness.recommended_total = recTotal;
        state.data.readiness.recommended_checked = recChecked;
        state.data.readiness.total_items = coreTotal + recTotal;
        state.data.readiness.total_checked = coreChecked + recChecked;
        state.data.readiness.missing_core = missingCore;

        var isPositive = !!state.data.readiness.is_positive_decision;
        if (isPositive && missingCore.length > 0) {
            if (state.data.enforcement_mode === 'hard_gate') {
                state.data.readiness.can_proceed = false;
                state.data.readiness.needs_confirmation = false;
            } else {
                state.data.readiness.can_proceed = true;
                state.data.readiness.needs_confirmation = true;
            }
        } else {
            state.data.readiness.can_proceed = true;
            state.data.readiness.needs_confirmation = false;
        }

        updateReadinessBadges();
    }

    function updateReadinessBadges() {
        if (!state.data) {
            return;
        }
        var r = state.data.readiness || {};
        var coreChecked = Number(r.core_checked || 0);
        var coreTotal = Number(r.core_total || 0);
        var corePct = coreTotal > 0 ? Math.round((coreChecked / coreTotal) * 100) : 100;

        var coreEl = document.getElementById('keo-core-counter');
        if (coreEl) {
            coreEl.textContent = coreChecked + '/' + coreTotal + ' (' + corePct + '%)';
            coreEl.className = 'keo-badge ' + ((r.missing_core && r.missing_core.length === 0) ? 'keo-badge-ok' : 'keo-badge-warn');
        }
        var recEl = document.getElementById('keo-rec-counter');
        if (recEl) {
            recEl.textContent = Number(r.recommended_checked || 0) + '/' + Number(r.recommended_total || 0);
        }
        var drawerPct = document.getElementById('keo-drawer-progress-label');
        if (drawerPct) {
            drawerPct.textContent = coreChecked + '/' + coreTotal + ' CORE Terpenuhi (' + corePct + '%)';
        }
        ['keo-strip-progress-fill'].forEach(function (fillId) {
            var fillEl = document.getElementById(fillId);
            if (fillEl) {
                fillEl.style.width = corePct + '%';
            }
        });
        var hdrBadge = document.getElementById('keo-core-header-badge');
        if (hdrBadge) {
            hdrBadge.textContent = 'CORE ' + coreChecked + '/' + coreTotal + ' (' + corePct + '%)';
        }
    }

    function removeExistingUi() {
        ['keo-workflow-card', 'keo-pill-trigger', 'keo-drawer-backdrop', 'keo-drawer', 'keo-inline-card', 'keo-action-box'].forEach(function (id) {
            var el = document.getElementById(id);
            if (el && el.parentNode) {
                el.parentNode.removeChild(el);
            }
        });
    }

    function renderUi() {
        removeExistingUi();
        if (
            !state.data
            || !state.data.stage_enabled
            || (state.stageId !== STAGE_SUB && state.stageId !== STAGE_REV)
            || !isStageActiveInSettings(state.stageId)
        ) {
            return;
        }

        var filesBlock = findTargetFilesBlock(state.stageId);
        if (!filesBlock || !filesBlock.parentNode) {
            return;
        }

        var stageLabel = (state.stageId === STAGE_REV)
            ? ('Step Review' + (state.data.auto_check && state.data.auto_check.review_round_number ? ' · Putaran ' + state.data.auto_check.review_round_number : ''))
            : 'Step Submission';

        renderWorkflowChecklistCard(stageLabel, filesBlock);
    }

    function renderWorkflowChecklistCard(stageLabel, filesBlock) {
        var r = state.data.readiness || {};
        var coreChecked = Number(r.core_checked || 0);
        var coreTotal = Number(r.core_total || 0);
        var corePct = coreTotal > 0 ? Math.round((coreChecked / coreTotal) * 100) : 100;

        var card = document.createElement('div');
        card.id = 'keo-workflow-card';
        card.className = 'keo-inline-card keo-workflow-card' + (state.inlineCollapsed ? ' keo-collapsed' : '');

        var header = document.createElement('div');
        header.className = 'keo-inline-header';
        header.innerHTML =
            '<div>' +
            '<strong style="font-size:14px;">📋 Daftar Ceklist Kelengkapan</strong>' +
            ' <span style="font-size:12px;opacity:0.88;">(' + escapeHtml(stageLabel) + ' · #' + Number(state.submissionId) + ')</span>' +
            '</div>' +
            '<div class="keo-inline-header-actions">' +
            '<span id="keo-core-header-badge" class="keo-pill-badge">CORE ' + coreChecked + '/' + coreTotal + ' (' + corePct + '%)</span>' +
            '<button type="button" class="keo-btn-mini keo-header-toggle-btn" id="keo-refresh-btn" title="Muat ulang catatan &amp; riwayat terbaru dari editor lain">🔄 Segarkan</button>' +
            '<button type="button" class="keo-btn-mini keo-header-toggle-btn" id="keo-toggle-inline">' +
            (state.inlineCollapsed ? 'Tampilkan Ceklist' : 'Sembunyikan') +
            '</button>' +
            '</div>';

        var body = document.createElement('div');
        body.className = 'keo-inline-body';
        body.innerHTML = buildChecklistBodyHtml(state.data);

        card.appendChild(header);
        card.appendChild(body);
        filesBlock.parentNode.insertBefore(card, filesBlock.nextSibling);

        // Keep input, keyboard, and focus events inside #keo-workflow-card isolated from parent Reka UI / Vue dialog handlers
        ['pointerdown', 'mousedown', 'focusin', 'focusout', 'keydown', 'keyup', 'keypress', 'input', 'change'].forEach(function (evtName) {
            card.addEventListener(evtName, function (ev) {
                ev.stopPropagation();
            }, false);
        });

        var refreshBtn = header.querySelector('#keo-refresh-btn');
        if (refreshBtn) {
            refreshBtn.addEventListener('click', function () {
                if (state.submissionId <= 0 || !state.stageId) {
                    return;
                }
                refreshBtn.disabled = true;
                flushPendingSave().finally(function () {
                    fetchChecklistState({
                        submissionId: state.submissionId,
                        stageId: state.stageId,
                        reviewRoundId: state.reviewRoundId
                    }, true).finally(function () {
                        refreshBtn.disabled = false;
                    });
                });
            });
        }

        var toggleBtn = header.querySelector('#keo-toggle-inline');
        if (toggleBtn) {
            toggleBtn.addEventListener('click', function () {
                state.inlineCollapsed = !state.inlineCollapsed;
                card.classList.toggle('keo-collapsed', state.inlineCollapsed);
                toggleBtn.textContent = state.inlineCollapsed ? 'Tampilkan Ceklist' : 'Sembunyikan';
            });
        }

        bindChecklistInteractions(body);
    }

    function syncContextAndLoad() {
        var ctx = detectOjsContext();
        if (
            !ctx.submissionId
            || (ctx.stageId !== STAGE_SUB && ctx.stageId !== STAGE_REV)
            || !isStageActiveInSettings(ctx.stageId)
        ) {
            if (state.contextKey !== '' || document.getElementById('keo-workflow-card')) {
                flushPendingSave();
                state.contextKey = '';
                state.submissionId = 0;
                state.stageId = 0;
                state.reviewRoundId = 0;
                state.lastSyncedBlock = '';
                state.data = null;
                removeExistingUi();
            }
            return;
        }

        var nextKey = [ctx.submissionId, ctx.stageId, ctx.reviewRoundId].join(':');
        if (nextKey === state.contextKey) {
            if (state.data && state.data.stage_enabled) {
                var targetAnchor = findTargetFilesBlock(state.stageId);
                var existingCard = document.getElementById('keo-workflow-card');
                if (targetAnchor && (!existingCard || existingCard.previousElementSibling !== targetAnchor)) {
                    renderUi();
                } else if (!targetAnchor && existingCard) {
                    removeExistingUi();
                }
            }
            return;
        }

        flushPendingSave();
        state.contextKey = nextKey;
        state.submissionId = ctx.submissionId;
        state.stageId = ctx.stageId;
        state.reviewRoundId = ctx.reviewRoundId;

        fetchChecklistState(ctx);
    }

    function isInsideKeoOverlay(node) {
        if (!node || !node.closest) {
            return false;
        }
        return !!node.closest('#keo-workflow-card, #keo-confirm-overlay, #keo-toast, #keo-inline-card');
    }

    function installRekaUiIsolationShield() {
        if (window._keoIsolationShieldInstalled) {
            return;
        }
        window._keoIsolationShieldInstalled = true;

        // Protect overlays appended to document.body (toast/confirm) from Reka UI FocusScope / DismissableLayer on window
        ['pointerdown', 'mousedown', 'focusin', 'focus'].forEach(function (evtName) {
            window.addEventListener(evtName, function (ev) {
                if (ev.target && ev.target.closest && ev.target.closest('#keo-confirm-overlay, #keo-toast')) {
                    ev.stopPropagation();
                }
            }, true);
        });

        ['focusout', 'blur'].forEach(function (evtName) {
            window.addEventListener(evtName, function (ev) {
                if (
                    document.getElementById('keo-confirm-overlay')
                    || isInsideKeoOverlay(ev.target)
                    || isInsideKeoOverlay(ev.relatedTarget)
                ) {
                    ev.stopPropagation();
                }
            }, true);
        });

        var bubbleStopRoot = document.body || document.documentElement;
        if (bubbleStopRoot) {
            ['keydown', 'keyup', 'keypress', 'input'].forEach(function (evtName) {
                bubbleStopRoot.addEventListener(evtName, function (ev) {
                    if (isInsideKeoOverlay(ev.target)) {
                        ev.stopPropagation();
                    }
                }, false);
            });
        }
    }

    function boot() {
        installRekaUiIsolationShield();
        syncContextAndLoad();

        // Watch Vue 3 SPA navigation and stage tab switches
        var observer = new MutationObserver(function () {
            clearTimeout(observer._debounce);
            observer._debounce = setTimeout(syncContextAndLoad, 220);
        });
        if (document.body) {
            observer.observe(document.body, { childList: true, subtree: true });
        }

        window.addEventListener('popstate', syncContextAndLoad);
        window.addEventListener('pagehide', flushPendingSave);
        window.addEventListener('beforeunload', flushPendingSave);
        setInterval(syncContextAndLoad, 1500);
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', boot);
    } else {
        boot();
    }
})();

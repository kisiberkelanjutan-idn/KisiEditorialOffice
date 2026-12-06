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
        saving: false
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

        // Strictly show only in Step Submission & Step Review inside the Editorial Workflow modal/view (not /decision/record or other pages)
        if (/\/decision\/record\//i.test(path)) {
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

    function isStageActiveInSettings(stageId) {
        if (stageId === STAGE_SUB) {
            return !!cfg.enableSubmissionStage;
        }
        if (stageId === STAGE_REV) {
            return !!cfg.enableReviewStage;
        }
        return false;
    }

    function fetchChecklistState(ctx) {
        var url = buildUrl('getState', {
            submissionId: ctx.submissionId,
            stageId: ctx.stageId,
            reviewRoundId: ctx.reviewRoundId
        });

        fetch(url, { credentials: 'same-origin' })
            .then(function (r) { return r.json(); })
            .then(function (data) {
                if (!data || !data.ok) {
                    return;
                }
                if (data.stage_id) {
                    state.stageId = Number(data.stage_id);
                }
                state.data = data;
                state.reviewRoundId = Number(data.review_round_id || ctx.reviewRoundId || 0);
                renderUi();
            })
            .catch(function () {});
    }

    function queueSaveDraft() {
        clearTimeout(state.saveTimer);
        state.saveTimer = setTimeout(saveDraftNow, 350);
    }

    function saveDraftNow() {
        if (!state.data || state.submissionId <= 0 || !state.stageId) {
            return Promise.resolve(null);
        }
        state.saving = true;
        var url = buildUrl('saveState', {});
        return fetch(url, {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'Content-Type': 'application/json',
                'X-Csrf-Token': String(cfg.csrfToken || '')
            },
            body: JSON.stringify({
                csrfToken: String(cfg.csrfToken || ''),
                submissionId: state.submissionId,
                stageId: state.stageId,
                reviewRoundId: state.reviewRoundId,
                checked: state.data.checked || {},
                editor_note: state.data.editor_note || ''
            })
        })
            .then(function (r) { return r.json(); })
            .then(function (res) {
                state.saving = false;
                if (res && res.ok) {
                    state.data.checked = res.checked || state.data.checked;
                    state.data.readiness = res.readiness || state.data.readiness;
                    state.data.updated_at = res.saved_at || state.data.updated_at;
                    updateReadinessBadges();
                }
                return res;
            })
            .catch(function () {
                state.saving = false;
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

    function buildChecklistBodyHtml(data) {
        var items = Array.isArray(data.items) ? data.items : [];
        var checkedMap = data.checked || {};
        var auto = data.auto_check || {};
        var readiness = data.readiness || {};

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
        if (isHardGate) {
            html += '<div class="keo-badge keo-badge-std">Hard Gate (Wajib CORE)</div>';
        }
        html += '</div>';
        html += '<div class="keo-progress-track keo-progress-track-light"><div class="keo-progress-fill" id="keo-strip-progress-fill" style="width:' + corePct + '%;"></div></div>';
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
                out += '<div class="keo-item-card' + (isChecked ? ' keo-item-checked' : '') + '" data-keo-item="' + escapeHtml(key) + '">';
                out += '<div class="keo-item-row">';
                out += '<input type="checkbox" id="keo-chk-' + escapeHtml(key) + '" data-keo-chk="' + escapeHtml(key) + '"' + (isChecked ? ' checked' : '') + ' />';
                out += '<div class="keo-item-content">';
                out += '<label class="keo-item-title" for="keo-chk-' + escapeHtml(key) + '">' + escapeHtml(it.title || '') + '</label>';
                if (it.description) {
                    out += '<div class="keo-item-desc">' + escapeHtml(it.description) + '</div>';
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
        html += '<strong style="font-size:12.5px;">Catatan Keputusan Internal Editor</strong>';
        html += '<button type="button" class="keo-btn-mini" id="keo-copy-all-missing">📋 Salin Saran Butir Belum Terpenuhi</button>';
        html += '</div>';
        html += '<textarea class="keo-textarea" id="keo-editor-summary-note" rows="2" placeholder="Ringkasan pertimbangan editor (hanya terlihat oleh tim editor)...">' + escapeHtml(data.editor_note || '') + '</textarea>';
        html += '</div>';

        var history = Array.isArray(data.history) ? data.history : [];
        if (history.length > 0) {
            html += '<div style="margin-top:10px;font-size:11.5px;color:#475569;"><strong>Riwayat Daftar Ceklist Kelengkapan Sebelumnya:</strong> ' + history.length + ' catatan audit tersimpan.</div>';
        }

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
                queueSaveDraft();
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

        var copyMissingBtn = container.querySelector('#keo-copy-all-missing');
        if (copyMissingBtn) {
            copyMissingBtn.addEventListener('click', function () {
                var checkedMap = state.data.checked || {};
                var snippets = [];
                items.forEach(function (it) {
                    if (!checkedMap[it.key] || !checkedMap[it.key].checked) {
                        if (it.feedback_snippet) {
                            snippets.push('- ' + it.feedback_snippet);
                        }
                    }
                });
                if (snippets.length === 0) {
                    showToast('Seluruh butir ceklist sudah tercentang.');
                    return;
                }
                insertFeedbackText('Berikut beberapa catatan pembinaan untuk penyempurnaan naskah Anda:\n' + snippets.join('\n'));
            });
        }

        var sumTa = container.querySelector('#keo-editor-summary-note');
        if (sumTa) {
            sumTa.addEventListener('input', function () {
                state.data.editor_note = sumTa.value;
                queueSaveDraft();
            });
        }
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
                state.contextKey = '';
                state.submissionId = 0;
                state.stageId = 0;
                state.reviewRoundId = 0;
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
        setInterval(syncContextAndLoad, 1500);
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', boot);
    } else {
        boot();
    }
})();

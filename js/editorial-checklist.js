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
        decisionType: null,
        isDecisionPage: false,
        data: null,
        drawerOpen: false,
        inlineCollapsed: false,
        saveTimer: null,
        saving: false,
        bypassConfirmOnce: false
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

    function inferStageFromDecision(decisionCode) {
        if (!decisionCode) {
            return 0;
        }
        var subDecisions = [
            Number(dMap.EXTERNAL_REVIEW),
            Number(dMap.SKIP_EXTERNAL_REVIEW),
            Number(dMap.INITIAL_DECLINE),
            Number(dMap.REVERT_INITIAL_DECLINE)
        ];
        if (subDecisions.indexOf(decisionCode) !== -1) {
            return STAGE_SUB;
        }
        var revDecisions = [
            Number(dMap.ACCEPT),
            Number(dMap.PENDING_REVISIONS),
            Number(dMap.RESUBMIT),
            Number(dMap.DECLINE),
            Number(dMap.NEW_EXTERNAL_ROUND),
            Number(dMap.REVERT_DECLINE)
        ];
        if (revDecisions.indexOf(decisionCode) !== -1) {
            return STAGE_REV;
        }
        return 0;
    }

    function detectStageAndRoundFromDom() {
        var search = window.location.search || '';
        var detectedStage = 0;
        var detectedRound = 0;

        // 1. OJS 3.5 canonical URL parameter: workflowMenuKey=workflow_<stageId>[_<reviewRoundId>]
        var mMenu = search.match(/[?&]workflowMenuKey=workflow_(\d+)(?:_(\d+))?/);
        if (mMenu) {
            detectedStage = Number(mMenu[1]);
            if (mMenu[2]) {
                detectedRound = Number(mMenu[2]);
            }
            return { stageId: detectedStage, reviewRoundId: detectedRound };
        }

        // 2. Explicit query parameters
        var mStage = search.match(/[?&]stageId=(\d+)/);
        if (mStage) {
            detectedStage = Number(mStage[1]);
        }
        var mRnd = search.match(/[?&]reviewRoundId=(\d+)/);
        if (mRnd) {
            detectedRound = Number(mRnd[1]);
        }
        if (detectedStage > 0) {
            return { stageId: detectedStage, reviewRoundId: detectedRound };
        }

        // 3. OJS 3.5 Workflow Modal heading ("Workflow: Submission" / "Workflow: Review (Round 1)")
        var dialogHeadings = document.querySelectorAll('[role="dialog"] h1, [role="dialog"] h2, .pkpWorkflow h1, .pkpWorkflow h2');
        for (var h = 0; h < dialogHeadings.length; h++) {
            var hTxt = (dialogHeadings[h].textContent || '').trim().toLowerCase();
            if (/workflow\s*:/.test(hTxt)) {
                if (/\b(copyediting|production|penyuntingan|produksi)\b/.test(hTxt)) {
                    return { stageId: 4, reviewRoundId: 0 };
                }
                if (/\b(review|penilaian|penelaahan)\b/.test(hTxt)) {
                    return { stageId: STAGE_REV, reviewRoundId: detectedRound };
                }
                if (/\b(submission|pengajuan)\b/.test(hTxt)) {
                    return { stageId: STAGE_SUB, reviewRoundId: 0 };
                }
            }
        }

        // 4. OJS 3.5 PrimeVue workflow action buttons ([data-cy="workflow-action-items"])
        var actionBox = document.querySelector('[data-cy="workflow-action-items"]');
        if (actionBox) {
            var actTxt = (actionBox.textContent || '').trim();
            if (/\b(Request Revisions|Accept Submission|Create New Review Round|Minta Revisi|Terima Naskah)\b/i.test(actTxt)) {
                return { stageId: STAGE_REV, reviewRoundId: detectedRound };
            }
            if (/\b(Send for Review|Accept and Skip Review|Kirim untuk Review|Kirim ke Review)\b/i.test(actTxt)) {
                return { stageId: STAGE_SUB, reviewRoundId: 0 };
            }
            if (/\b(Send to Production|Schedule for Publication)\b/i.test(actTxt)) {
                return { stageId: 4, reviewRoundId: 0 };
            }
        }

        return { stageId: 0, reviewRoundId: detectedRound };
    }

    function detectOjsContext() {
        var path = window.location.pathname || '';
        var search = window.location.search || '';

        // 1. Decision record page: /decision/record/{submissionId}?decision={code}
        var mDec = path.match(/\/decision\/record\/(\d+)/);
        if (mDec) {
            var subId = Number(mDec[1]);
            var mCode = search.match(/[?&]decision=(\d+)/);
            var decCode = mCode ? Number(mCode[1]) : null;
            var domInfo = detectStageAndRoundFromDom();
            var stage = domInfo.stageId || inferStageFromDecision(decCode);
            return {
                submissionId: subId,
                stageId: stage,
                reviewRoundId: domInfo.reviewRoundId,
                decisionType: decCode,
                isDecisionPage: true
            };
        }

        // 2. Editorial dashboard modal (?workflowSubmissionId=110) or /workflow/access/110
        var mWfSearch = search.match(/[?&](?:workflowSubmissionId|submissionId)=(\d+)/);
        var mWfPath = path.match(/\/workflow\/(?:index|access)\/(\d+)/);
        var wfSubId = mWfSearch ? Number(mWfSearch[1]) : (mWfPath ? Number(mWfPath[1]) : 0);

        if (wfSubId > 0) {
            var wfDom = detectStageAndRoundFromDom();
            return {
                submissionId: wfSubId,
                stageId: wfDom.stageId,
                reviewRoundId: wfDom.reviewRoundId,
                decisionType: null,
                isDecisionPage: false
            };
        }

        return {
            submissionId: 0,
            stageId: 0,
            reviewRoundId: 0,
            decisionType: null,
            isDecisionPage: false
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
            reviewRoundId: ctx.reviewRoundId,
            decision: ctx.decisionType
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
                decision: state.decisionType,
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
        ['keo-drawer-progress-fill', 'keo-strip-progress-fill', 'keo-action-progress-fill'].forEach(function (fillId) {
            var fillEl = document.getElementById(fillId);
            if (fillEl) {
                fillEl.style.width = corePct + '%';
            }
        });
        var pillBadge = document.getElementById('keo-pill-badge');
        if (pillBadge) {
            pillBadge.textContent = Number(r.total_checked || 0) + '/' + Number(r.total_items || 0);
        }
        var boxBadge = document.getElementById('keo-action-box-badge');
        if (boxBadge) {
            boxBadge.textContent = 'CORE ' + coreChecked + '/' + coreTotal + ' (' + corePct + '%)';
        }
    }

    function removeExistingUi() {
        ['keo-pill-trigger', 'keo-drawer-backdrop', 'keo-drawer', 'keo-inline-card', 'keo-action-box'].forEach(function (id) {
            var el = document.getElementById(id);
            if (el && el.parentNode) {
                el.parentNode.removeChild(el);
            }
        });
    }

    function renderUi() {
        removeExistingUi();
        if (!state.data || !state.data.stage_enabled) {
            return;
        }

        var stageLabel = (state.stageId === STAGE_REV)
            ? ('Step Review' + (state.data.auto_check && state.data.auto_check.review_round_number ? ' · Putaran ' + state.data.auto_check.review_round_number : ''))
            : 'Step Submission';

        if (state.isDecisionPage) {
            renderInlineDecisionCard(stageLabel);
            attachDecisionSubmitGuard();
        } else {
            renderWorkflowDrawerUi(stageLabel);
        }
    }

    function renderInlineDecisionCard(stageLabel) {
        var host = document.querySelector('.pkpDecision, main .app__main, main, #main-content, .pkp_structure_main');
        if (!host) {
            return;
        }

        var card = document.createElement('div');
        card.id = 'keo-inline-card';
        card.className = 'keo-inline-card' + (state.inlineCollapsed ? ' keo-collapsed' : '');

        var header = document.createElement('div');
        header.className = 'keo-inline-header';
        header.innerHTML = '<div><strong style="font-size:14px;">📋 Daftar Ceklist Kelengkapan</strong>' +
            ' <span style="font-size:12px;opacity:0.88;">(' + escapeHtml(stageLabel) + ' · #' + Number(state.submissionId) + ')</span></div>' +
            '<button type="button" class="keo-btn-mini" id="keo-toggle-inline">' + (state.inlineCollapsed ? 'Tampilkan Ceklist' : 'Sembunyikan') + '</button>';

        var body = document.createElement('div');
        body.className = 'keo-inline-body';
        body.innerHTML = buildChecklistBodyHtml(state.data);

        card.appendChild(header);
        card.appendChild(body);
        host.insertBefore(card, host.firstChild);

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

    function renderWorkflowDrawerUi(stageLabel) {
        var r = state.data.readiness || {};
        var coreChecked = Number(r.core_checked || 0);
        var coreTotal = Number(r.core_total || 0);
        var corePct = coreTotal > 0 ? Math.round((coreChecked / coreTotal) * 100) : 100;

        // 1. Smart-Docking: Mount inside OJS 3.5 Workflow Decision Panel or header actions when available
        var actionContainer = document.querySelector('[data-cy="workflow-action-items"]');
        var actionBox = null;
        if (actionContainer) {
            actionBox = document.createElement('div');
            actionBox.id = 'keo-action-box';
            actionBox.className = 'keo-action-box';
            actionBox.innerHTML = '<div class="keo-action-box-title">' +
                '<span>📋 Daftar Ceklist Kelengkapan</span>' +
                '<span id="keo-action-box-badge" class="keo-badge keo-badge-core">CORE ' + coreChecked + '/' + coreTotal + ' (' + corePct + '%)</span>' +
                '</div>' +
                '<div class="keo-action-box-sub">Panduan ' + escapeHtml(stageLabel) + ' sebelum memilih keputusan di bawah.</div>' +
                '<div class="keo-progress-track keo-progress-track-light" style="margin-bottom:8px;"><div class="keo-progress-fill" id="keo-action-progress-fill" style="width:' + corePct + '%;"></div></div>' +
                '<button type="button" class="keo-action-open-btn" id="keo-action-open-btn">Buka Daftar Ceklist Kelengkapan</button>';
            actionContainer.insertBefore(actionBox, actionContainer.firstChild);
        }

        // 2. Fallback floating quick-access pill only when docked action container is absent
        var pill = null;
        if (!actionBox) {
            pill = document.createElement('button');
            pill.type = 'button';
            pill.id = 'keo-pill-trigger';
            pill.className = 'keo-pill-trigger';
            pill.innerHTML = '<span>📋 Daftar Ceklist Kelengkapan · ' + escapeHtml(stageLabel) + '</span>' +
                '<span class="keo-pill-badge" id="keo-pill-badge">' + Number(r.total_checked || 0) + '/' + Number(r.total_items || 0) + '</span>';
        }

        var backdrop = document.createElement('div');
        backdrop.id = 'keo-drawer-backdrop';
        backdrop.className = 'keo-drawer-backdrop' + (state.drawerOpen ? ' keo-open' : '');

        var drawer = document.createElement('div');
        drawer.id = 'keo-drawer';
        drawer.className = 'keo-drawer' + (state.drawerOpen ? ' keo-open' : '');
        drawer.setAttribute('tabindex', '-1');
        drawer.setAttribute('role', 'dialog');
        drawer.setAttribute('aria-modal', 'true');
        drawer.setAttribute('aria-label', 'Daftar Ceklist Kelengkapan');

        drawer.innerHTML = '<div class="keo-drawer-header">' +
            '<div style="flex:1 1 auto;min-width:0;"><h3 class="keo-drawer-title">📋 Daftar Ceklist Kelengkapan</h3>' +
            '<div class="keo-drawer-sub">' + escapeHtml(stageLabel) + ' · Naskah #' + Number(state.submissionId) + '</div>' +
            '<div class="keo-drawer-progress">' +
            '<div class="keo-drawer-progress-meta"><span id="keo-drawer-progress-label">' + coreChecked + '/' + coreTotal + ' CORE Terpenuhi (' + corePct + '%)</span></div>' +
            '<div class="keo-progress-track"><div class="keo-progress-fill" id="keo-drawer-progress-fill" style="width:' + corePct + '%;"></div></div>' +
            '</div></div>' +
            '<button type="button" class="keo-close-btn" id="keo-close-drawer" aria-label="Tutup">&times;</button>' +
            '</div>' +
            '<div class="keo-drawer-body" id="keo-drawer-body">' + buildChecklistBodyHtml(state.data) + '</div>';

        if (pill) {
            document.body.appendChild(pill);
        }
        document.body.appendChild(backdrop);
        document.body.appendChild(drawer);

        function setOpen(open) {
            state.drawerOpen = open;
            backdrop.classList.toggle('keo-open', open);
            drawer.classList.toggle('keo-open', open);
            if (open) {
                try {
                    drawer.focus({ preventScroll: true });
                } catch (e) {
                    drawer.focus();
                }
            }
        }

        if (actionBox) {
            var openBtn = actionBox.querySelector('#keo-action-open-btn');
            if (openBtn) {
                openBtn.addEventListener('click', function () { setOpen(true); });
            }
        }
        if (pill) {
            pill.addEventListener('click', function () { setOpen(!state.drawerOpen); });
        }
        backdrop.addEventListener('click', function () { setOpen(false); });
        var closeBtn = drawer.querySelector('#keo-close-drawer');
        if (closeBtn) {
            closeBtn.addEventListener('click', function () { setOpen(false); });
        }

        bindChecklistInteractions(drawer.querySelector('#keo-drawer-body'));
    }

    function showSoftGuidanceModal(missingCore, onConfirmProceed, onReview) {
        var existing = document.getElementById('keo-confirm-overlay');
        if (existing && existing.parentNode) {
            existing.parentNode.removeChild(existing);
        }

        var overlay = document.createElement('div');
        overlay.id = 'keo-confirm-overlay';
        overlay.className = 'keo-confirm-overlay';

        var listHtml = missingCore.map(function (it) {
            return '<li>' + escapeHtml(it.title) + '</li>';
        }).join('');

        overlay.innerHTML = '<div class="keo-confirm-box">' +
            '<h4>⚠️ Konfirmasi Daftar Ceklist Kelengkapan</h4>' +
            '<p style="font-size:13px;color:#334155;margin:0;">Masih terdapat <strong>' + missingCore.length + ' butir CORE</strong> yang belum dicentang:</p>' +
            '<ul>' + listHtml + '</ul>' +
            '<p style="font-size:12px;color:#64748b;margin:0;">Sesuai kebijakan pembinaan jurnal, Anda tetap dapat melanjutkan keputusan atas diskresi editor atau meninjau ceklist terlebih dahulu.</p>' +
            '<div class="keo-confirm-actions">' +
            '<button type="button" class="keo-btn-mini" id="keo-confirm-review">Periksa Ceklist</button>' +
            '<button type="button" class="keo-btn-primary" id="keo-confirm-proceed">Tetap Lanjutkan Keputusan</button>' +
            '</div></div>';

        document.body.appendChild(overlay);

        overlay.querySelector('#keo-confirm-review').addEventListener('click', function () {
            overlay.parentNode.removeChild(overlay);
            onReview();
        });
        overlay.querySelector('#keo-confirm-proceed').addEventListener('click', function () {
            overlay.parentNode.removeChild(overlay);
            onConfirmProceed();
        });
    }

    function attachDecisionSubmitGuard() {
        if (document._keoDecisionGuardBound) {
            return;
        }
        document._keoDecisionGuardBound = true;

        document.addEventListener('click', function (ev) {
            if (!state.isDecisionPage || !state.data || state.bypassConfirmOnce) {
                state.bypassConfirmOnce = false;
                return;
            }
            var target = ev.target && ev.target.closest ? ev.target.closest('button') : null;
            if (!target || target.closest('#keo-inline-card') || target.closest('#keo-confirm-overlay')) {
                return;
            }
            var txt = (target.textContent || '').trim().toLowerCase();
            var isRecordBtn = target.type === 'submit'
                || target.classList.contains('pkpDecision__submit')
                || /\b(record decision|catat keputusan|simpan keputusan)\b/.test(txt);

            if (!isRecordBtn) {
                return;
            }

            recomputeLocalReadiness();
            var readiness = state.data.readiness || {};
            var missing = Array.isArray(readiness.missing_core) ? readiness.missing_core : [];

            if (readiness.can_proceed === false && missing.length > 0) {
                ev.preventDefault();
                ev.stopPropagation();
                state.inlineCollapsed = false;
                var card = document.getElementById('keo-inline-card');
                if (card) {
                    card.classList.remove('keo-collapsed');
                    card.scrollIntoView({ behavior: 'smooth', block: 'start' });
                }
                missing.forEach(function (m) {
                    var el = document.querySelector('[data-keo-item="' + m.key + '"]');
                    if (el) { el.classList.add('keo-item-highlight'); }
                });
                showToast('Hard Gate aktif: lengkapi ' + missing.length + ' CORE sebelum melanjutkan keputusan.');
                return;
            }

            if (readiness.needs_confirmation && missing.length > 0) {
                ev.preventDefault();
                ev.stopPropagation();
                showSoftGuidanceModal(
                    missing,
                    function () {
                        saveDraftNow().then(function () {
                            state.bypassConfirmOnce = true;
                            target.click();
                        });
                    },
                    function () {
                        state.inlineCollapsed = false;
                        var card = document.getElementById('keo-inline-card');
                        if (card) {
                            card.classList.remove('keo-collapsed');
                            card.scrollIntoView({ behavior: 'smooth', block: 'start' });
                        }
                        missing.forEach(function (m) {
                            var el = document.querySelector('[data-keo-item="' + m.key + '"]');
                            if (el) { el.classList.add('keo-item-highlight'); }
                        });
                    }
                );
            } else {
                saveDraftNow();
            }
        }, true);
    }

    function syncContextAndLoad() {
        var ctx = detectOjsContext();
        if (!ctx.submissionId) {
            if (state.contextKey !== '') {
                state.contextKey = '';
                state.submissionId = 0;
                state.stageId = 0;
                state.data = null;
                removeExistingUi();
            }
            return;
        }

        // If stageId was explicitly detected as Copyediting/Production (4 or 5), hide checklist cleanly.
        if (ctx.stageId > 0 && !isStageActiveInSettings(ctx.stageId)) {
            if (state.contextKey !== '') {
                state.contextKey = '';
                state.submissionId = 0;
                state.stageId = 0;
                state.data = null;
                removeExistingUi();
            }
            return;
        }

        // Ensure actionBox is re-attached if Vue re-rendered [data-cy="workflow-action-items"]
        if (!ctx.isDecisionPage && state.data && state.data.stage_enabled && !document.getElementById('keo-action-box') && document.querySelector('[data-cy="workflow-action-items"]')) {
            renderUi();
        }

        var nextKey = [ctx.submissionId, ctx.stageId, ctx.reviewRoundId, ctx.decisionType || '', ctx.isDecisionPage ? 1 : 0].join(':');
        if (nextKey === state.contextKey) {
            return;
        }

        state.contextKey = nextKey;
        state.submissionId = ctx.submissionId;
        state.stageId = ctx.stageId;
        state.reviewRoundId = ctx.reviewRoundId;
        state.decisionType = ctx.decisionType;
        state.isDecisionPage = ctx.isDecisionPage;

        fetchChecklistState(ctx);
    }

    function isInsideKeoOverlay(node) {
        if (!node || !node.closest) {
            return false;
        }
        return !!node.closest('#keo-drawer, #keo-drawer-backdrop, #keo-pill-trigger, #keo-confirm-overlay, #keo-toast, #keo-inline-card');
    }

    function isKeoModalActive() {
        if (state.drawerOpen) {
            return true;
        }
        return !!document.getElementById('keo-confirm-overlay');
    }

    function installRekaUiIsolationShield() {
        if (window._keoIsolationShieldInstalled) {
            return;
        }
        window._keoIsolationShieldInstalled = true;

        // Prevent Reka UI DismissableLayer / FocusScope (which traps focus in #v-* modals
        // and sets pointer-events:none on body) from stealing focus back out of KEO inputs.
        ['pointerdown', 'mousedown', 'focusin', 'focus'].forEach(function (evtName) {
            window.addEventListener(evtName, function (ev) {
                if (isInsideKeoOverlay(ev.target)) {
                    ev.stopPropagation();
                }
            }, true);
        });

        // When focus leaves an OJS Reka UI modal to enter a KEO textarea/control, focusout/blur
        // fires on the *OJS* element (with relatedTarget inside KEO). We must stop that too so
        // Reka UI FocusScope does not bounce focus back to the background modal.
        ['focusout', 'blur'].forEach(function (evtName) {
            window.addEventListener(evtName, function (ev) {
                if (isKeoModalActive() || isInsideKeoOverlay(ev.target) || isInsideKeoOverlay(ev.relatedTarget)) {
                    ev.stopPropagation();
                }
            }, true);
        });

        // Stop keyboard/input events inside KEO overlays during bubble phase on document.body
        // (after target textarea & KEO handlers run, before reaching Reka UI listeners on document).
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

        // Lock background scrolling when wheel/touch occurs on the backdrop, and keep wheel inside drawer isolated.
        ['wheel', 'touchmove'].forEach(function (evtName) {
            window.addEventListener(evtName, function (ev) {
                if (!state.drawerOpen) {
                    return;
                }
                if (ev.target && ev.target.closest && ev.target.closest('#keo-drawer-backdrop')) {
                    ev.preventDefault();
                    ev.stopPropagation();
                    return;
                }
                if (ev.target && ev.target.closest && ev.target.closest('#keo-drawer')) {
                    ev.stopPropagation();
                }
            }, { capture: true, passive: false });
        });

        window.addEventListener('keydown', function (ev) {
            if (state.drawerOpen && ev.key === 'Escape') {
                ev.preventDefault();
                ev.stopPropagation();
                var drawer = document.getElementById('keo-drawer');
                var backdrop = document.getElementById('keo-drawer-backdrop');
                state.drawerOpen = false;
                if (drawer) drawer.classList.remove('keo-open');
                if (backdrop) backdrop.classList.remove('keo-open');
            }
        }, true);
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

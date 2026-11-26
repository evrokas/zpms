/* Appointment schedule (/schedule): draws one location's week from the JSON in
 * #schedule-data, lets staff drag on it to choose a time, asks the server
 * what that choice would do (POST /schedule/check -- the rules live in
 * web/schedule.php, never here) and saves it. (The weekly pattern and travel
 * times are edited in Settings: web/js/schedule-setup.js.) All wording comes from window.zpmsText (sched*). */
(function () {
    'use strict';

    var dataEl = document.getElementById('schedule-data');
    var gridEl = document.getElementById('sched-grid');
    if (!dataEl || !gridEl) return;

    var M = JSON.parse(dataEl.textContent);
    var T = window.zpmsText || {};
    var panelEl = document.getElementById('sched-panel');
    var STEP = M.step;
    var ROWS = (M.dayEnd - M.dayStart) / STEP;
    var DAYS = M.days.length;
    var tool = 'book';
    var sel = null;          // {d, r0, r1}
    var drag = null;         // {d, anchor}
    var note = '';
    var allLocations = false;
    var useOverride = false;
    var checkSeq = 0;
    var result = null;       // last /schedule/check answer for the current selection
    var message = null;      // {cls, text} shown after a failed save

    var locName = {};
    M.locations.forEach(function (l) { locName[l.code] = l.name; });

    function txt(key, vars) {
        var s = T[key] || key;
        Object.keys(vars || {}).forEach(function (k) { s = s.split('@' + k).join(String(vars[k])); });
        return s;
    }
    function pad(n) { return (n < 10 ? '0' : '') + n; }
    function hm(min) { return pad(Math.floor(min / 60)) + ':' + pad(min % 60); }
    function rowMin(r) { return M.dayStart + r * STEP; }
    function csrf() { var m = document.querySelector('meta[name="csrf-token"]'); return m ? m.content : ''; }
    function el(tag, cls, text) {
        var e = document.createElement(tag);
        if (cls) e.className = cls;
        if (text !== undefined) e.textContent = text;
        return e;
    }

    function post(url, data) {
        var body = new URLSearchParams();
        Object.keys(data).forEach(function (k) { body.append(k, data[k]); });
        return fetch(url, { method: 'POST', headers: { 'X-CSRF-Token': csrf(), 'Accept': 'application/json' }, body: body, credentials: 'same-origin' })
            .then(function (r) { return r.json().catch(function () { return { ok: false, error: 'server' }; }); })
            .catch(function () { return { ok: false, error: 'network' }; });
    }

    // ---------------------------------------------------------- the grid

    var cells = [];   // cells[d][r] = {block, idx} or null
    function buildCells() {
        cells = M.days.map(function (day) {
            var col = new Array(ROWS).fill(null);
            day.blocks.forEach(function (b) {
                for (var m = b.start, i = 0; m < b.end; m += STEP, i++) {
                    var r = (m - M.dayStart) / STEP;
                    if (r >= 0 && r < ROWS && !(b.type === 'seen' && col[r] && (col[r].block.type === 'resv' || col[r].block.type === 'hold'))) col[r] = { block: b, idx: i };
                }
            });
            return col;
        });
    }

    function blockLabel(c) {
        var b = c.block;
        if (c.idx === 1 && b.note && (b.type === 'resv' || b.type === 'hold' || b.type === 'surgery' || b.type === 'seen')) return b.note;
        if (c.idx !== 0) return '';
        switch (b.type) {
            case 'avail': return txt('schedAvailable');
            case 'hold': return txt('schedReserved');
            case 'surgery': return txt('schedSurgery');
            case 'shadow': return b.ref === 'surgery' ? txt('schedSurgeryAt', { location: locName[b.label] || b.label }) : txt('schedBookingAt', { location: locName[b.label] || b.label });
            case 'seen':
                var si = b.info || {};
                return (b.label === 'surgery' ? txt('schedSurgery') + ' · ' : '') + (si.patient ? txt('schedPatient', { id: si.patient }) : txt('schedPendingLabel'));
            case 'resv':
                var info = M.refs[b.ref] || {};
                var who = info.patient ? txt('schedPatient', { id: info.patient }) : (info.pending ? txt('schedPendingLabel') : txt('schedBooked'));
                return (b.label === 'surgery' ? txt('schedSurgery') + ' · ' : '') + who;
        }
        return '';
    }

    function cellClass(c) {
        if (!c) return '';
        if (c.block.type === 'resv') return c.block.label === 'surgery' ? 'resv opsurg' : 'resv';
        if (c.block.type === 'seen') return c.block.label === 'surgery' ? 'resv opsurg seen' : 'resv seen';
        return c.block.type === 'avail' ? 'avail' : c.block.type;
    }

    function isPast(d) { return M.days[d].date < M.today; }

    // Where bookings were cancelled this week (only when "show cancelled" is on).
    function releasedAt(d, m) {
        var list = (M.cancelled || {})[M.days[d].date] || [];
        for (var i = 0; i < list.length; i++) if (m >= list[i].start && m < list[i].end) return list[i];
        return null;
    }

    function allowed(d, r) {
        if (isPast(d)) return false;
        var c = cells[d][r];
        if (tool === 'book') return !!c && c.block.type === 'avail';
        if (!c) return tool !== 'clear';
        return c.block.type === 'avail' || c.block.type === 'hold' || c.block.type === 'surgery';
    }

    var RH = 18;   // px per 15-minute row (schedule.css: .sched-grid .s / .t)

    function rowsTop(r) { return r * RH; }
    function ov(cls, r0, r1, inner, extra) {
        return '<div class="ov ' + cls + '" style="top:' + rowsTop(r0) + 'px;height:' + ((r1 - r0 + 1) * RH - 1) + 'px"' + (extra || '') + '>' + inner + '</div>';
    }
    function hd(title, icon, time) {
        return '<div class="hd"><b>' + (icon ? '<i class="bx ' + icon + '"></i>' : '') + escapeHtml(title) + '</b>' + (time ? '<span>' + time + '</span>' : '') + '</div>';
    }
    function noteLine(note) { return note ? '<span class="n">' + escapeHtml(note) + '</span>' : ''; }

    // The cards and labels drawn over one day's cells: one per run of cells that share a block.
    function overlays(d) {
        var out = [], col = cells[d], r = 0;
        while (r < ROWS) {
            var c = col[r];
            if (!c) { r++; continue; }
            var r1 = r;
            while (r1 + 1 < ROWS && col[r1 + 1] && col[r1 + 1].block === c.block) r1++;
            var b = c.block, time = hm(rowMin(r)) + '–' + hm(rowMin(r1) + STEP);
            var surgery = b.label === 'surgery';
            switch (b.type) {
                case 'resv':
                    var info = M.refs[b.ref] || {};
                    var who = info.patient ? txt('schedPatient', { id: info.patient }) : (info.pending ? txt('schedPendingLabel') : txt('schedBooked'));
                    out.push(ov('card resv' + (surgery ? ' opsurg' : ''), r, r1, hd(who, surgery ? 'bx-plus-medical' : '', time) + noteLine(b.note)));
                    break;
                case 'seen':
                    var si = b.info || {};
                    var whoSeen = si.patient ? txt('schedPatient', { id: si.patient }) : txt('schedPendingLabel');
                    out.push(ov('card seen' + (surgery ? ' opsurg' : ''), r, r1, hd(whoSeen, 'bx-folder', time) + noteLine(b.note)));
                    break;
                case 'hold':
                    out.push(ov('card hold', r, r1, hd(txt('schedReserved'), 'bx-lock-alt', time) + noteLine(b.note)));
                    break;
                case 'avail':
                    // Once per stretch of free time: not again under each booking inside it.
                    var prev = r > 0 ? col[r - 1] : null;
                    if (!prev || ['resv', 'seen', 'hold', 'avail'].indexOf(prev.block.type) < 0) out.push(ov('lbl avail', r, r1, escapeHtml(txt('schedAvailable'))));
                    break;
                case 'surgery':
                    out.push(ov('lbl surgery', r, r1, hd(txt('schedSurgery') + ' · ' + time, 'bx-plus-medical') + noteLine(b.note)));
                    break;
                case 'shadow':
                    var where = locName[b.label] || b.label;
                    var what = b.ref === 'surgery' ? txt('schedSurgeryAt', { location: where }) : txt('schedBookingAt', { location: where });
                    out.push(ov('lbl shadow', r, r1, hd(what, 'bx-car') + '<span class="n">' + time + '</span>'));
                    break;
            }
            r = r1 + 1;
        }
        // Where bookings were cancelled (only when "show cancelled" is on), on free time.
        ((M.cancelled || {})[M.days[d].date] || []).forEach(function (x) {
            var a = (x.start - M.dayStart) / STEP, z = (x.end - M.dayStart) / STEP - 1;
            if (a < 0 || z >= ROWS) return;
            var under = col[a];
            if (!under || under.block.type === 'avail') out.push(ov('rel', a, z, escapeHtml(txt('schedCancelledShort'))));
        });
        if (sel && sel.d === d) {
            out.push(ov('sel t-' + tool, sel.r0, sel.r1, '<span class="n">' + hm(rowMin(sel.r0)) + '–' + hm(rowMin(sel.r1) + STEP) + ' · ' + escapeHtml(txt('schedTool_' + tool)) + '</span>'));
        }
        if (M.days[d].date === M.today && M.nowMin >= M.dayStart && M.nowMin < M.dayEnd) {
            out.push('<div class="now" style="top:' + ((M.nowMin - M.dayStart) / STEP * RH) + 'px"></div>');
        }
        return out.join('');
    }

    function renderGrid() {
        var h = '<div class="h tc"><i class="bx bx-time-five"></i></div>';
        M.days.forEach(function (day, d) {
            h += '<div class="h' + (day.date === M.today ? ' today' : '') + (isPast(d) ? ' past' : '') + '">' + day.weekday + '<small>' + day.short + '</small></div>';
        });
        var times = [];
        for (var r = 0; r < ROWS; r++) {
            var m = rowMin(r);
            times.push('<div class="t' + (m % 60 === 0 ? ' hr' : '') + '">' + (m % 30 === 0 ? hm(m) : '') + '</div>');
        }
        h += '<div class="tcol">' + times.join('') + '</div>';
        for (var d = 0; d < DAYS; d++) {
            var col = [];
            for (var r2 = 0; r2 < ROWS; r2++) {
                var m2 = rowMin(r2), c = cells[d][r2];
                var cls = 's ' + cellClass(c);
                var title = c ? [blockLabel({ block: c.block, idx: 0 }), c.block.note].filter(Boolean).join(' · ') : '';
                if (isPast(d)) cls += ' past';
                if (m2 % 60 === 0) cls += ' hr0';
                var rel = releasedAt(d, m2);
                if (rel && (!c || c.block.type === 'avail')) { cls += ' released'; title = (title ? title + ' · ' : '') + txt('schedCancelledHere'); }
                if (sel && sel.d === d && r2 >= sel.r0 && r2 <= sel.r1) cls += ' sel t-' + tool;
                col.push('<div class="' + cls + '" data-d="' + d + '" data-r="' + r2 + '"' + (title ? ' title="' + escapeHtml(title) + '"' : '') + '></div>');
            }
            h += '<div class="dcol' + (M.days[d].date === M.today ? ' today' : '') + (isPast(d) ? ' past' : '') + '">' + col.join('') + overlays(d) + '</div>';
        }
        gridEl.innerHTML = h;
    }

    function escapeHtml(s) {
        return String(s).replace(/[&<>"]/g, function (ch) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[ch]; });
    }

    function cellAt(x, y) {
        var e = document.elementFromPoint(x, y);
        while (e && e !== gridEl && !(e.dataset && e.dataset.r !== undefined)) e = e.parentNode;
        return e && e.dataset && e.dataset.r !== undefined ? { d: +e.dataset.d, r: +e.dataset.r } : null;
    }

    function extend(anchor, target, d) {
        var dir = target >= anchor ? 1 : -1, end = anchor;
        for (var r = anchor; dir > 0 ? r <= target : r >= target; r += dir) {
            if (!allowed(d, r)) break;
            end = r;
        }
        return { r0: Math.min(anchor, end), r1: Math.max(anchor, end) };
    }

    gridEl.addEventListener('pointerdown', function (ev) {
        var c = cellAt(ev.clientX, ev.clientY);
        if (!c) return;
        if (sel && sel.d === c.d && (c.r === sel.r0 || c.r === sel.r1)) {
            drag = { d: c.d, anchor: c.r === sel.r0 ? sel.r1 : sel.r0 };
        } else {
            if (!allowed(c.d, c.r)) { flash(c); return; }
            drag = { d: c.d, anchor: c.r };
            sel = { d: c.d, r0: c.r, r1: c.r };
            note = ''; useOverride = false; message = null;
        }
        try { gridEl.setPointerCapture(ev.pointerId); } catch (e) { /* not supported */ }
        gridEl.classList.add('dragging');
        ev.preventDefault();
        renderGrid(); renderPanel(true);
    });
    gridEl.addEventListener('pointermove', function (ev) {
        if (!drag) return;
        var c = cellAt(ev.clientX, ev.clientY);
        if (!c || c.d !== drag.d) return;
        var e = extend(drag.anchor, c.r, drag.d);
        if (sel.r0 !== e.r0 || sel.r1 !== e.r1) {
            sel = { d: drag.d, r0: e.r0, r1: e.r1 };
            renderGrid(); renderPanel(true);
        }
    });
    function endDrag() {
        if (!drag) return;
        drag = null;
        gridEl.classList.remove('dragging');
        runCheck();
    }
    gridEl.addEventListener('pointerup', endDrag);
    gridEl.addEventListener('pointercancel', endDrag);

    function flash(c) {
        var e = gridEl.querySelector('[data-d="' + c.d + '"][data-r="' + c.r + '"]');
        if (e) { e.style.outline = '2px solid #e49aa3'; e.style.outlineOffset = '-2px'; setTimeout(function () { e.style.outline = ''; }, 350); }
        message = { cls: 'bad', text: txt('schedNothingHere') };
        renderPanel(false);
    }

    // ------------------------------------------------------- the panel

    function selTimes() { return { start: hm(rowMin(sel.r0)), end: hm(rowMin(sel.r1) + STEP) }; }

    function runCheck() {
        if (!sel) return;
        var seq = ++checkSeq, t = selTimes();
        result = null;
        renderPanel(true);
        post(M.urls.check, { loc: M.location, date: M.days[sel.d].date, start: t.start, end: t.end, mode: tool }).then(function (res) {
            if (seq !== checkSeq) return;
            result = res;
            renderPanel(false);
        });
    }

    function problemText(p) {
        var v = {
            location: locName[p.location] || p.location || '', start: p.start || '', end: p.end || '', minutes: p.minutes || '',
            time: p.at || '', note: p.note || '', date: p.date || '',
        };
        if (p.code === 'gap') return txt(p.side === 'before' ? 'schedP_gap_before' : 'schedP_gap_after', { minutes: p.minutes });
        return txt('schedP_' + p.code, v);
    }

    function addMsg(box, cls, text) { box.appendChild(el('p', 'sched-msg ' + cls, text)); }

    var TOOL_ICON = { book: 'bx-calendar-plus', available: 'bx-door-open', surgery: 'bx-plus-medical', hold: 'bx-lock-alt', clear: 'bx-reset' };
    function icon(name) { var i = el('i', 'bx ' + name); i.setAttribute('aria-hidden', 'true'); return i; }
    function section(title) { var s = el('section'); s.appendChild(el('p', 'sp-h', title)); return s; }

    var statusSlot = null;   // the "availability check" section, redrawn as the note is typed

    function renderPanel(checking) {
        panelEl.innerHTML = '';
        panelEl.className = 'sched-card sched-panel t-' + tool + (sel ? ' has-sel' : '');
        statusSlot = null;
        if (!sel) {
            panelEl.appendChild(el('p', 'hint', tool === 'book' ? txt('schedHintBook') : txt('schedHintEdit')));
            if (message) { var box0 = el('div', 'sched-msgs'); addMsg(box0, message.cls, message.text); panelEl.appendChild(box0); }
            return;
        }
        var t = selTimes(), len = (sel.r1 - sel.r0 + 1) * STEP;
        var needNote = tool === 'surgery' || tool === 'hold';
        var grid = el('div', 'sp-grid');

        // 1. what is selected
        var s1 = section(txt('schedSelected'));
        var badge = el('span', 'sp-badge'); badge.appendChild(icon(TOOL_ICON[tool])); badge.appendChild(document.createTextNode(txt('schedTool_' + tool)));
        s1.appendChild(badge);
        s1.appendChild(el('p', 'sp-when', M.days[sel.d].weekday + ' ' + M.days[sel.d].short + ' · ' + t.start + ' – ' + t.end));
        s1.appendChild(el('p', 'sp-meta', txt('schedMinutesAt', { minutes: len, location: locName[M.location] || M.location })));
        var nudges = el('div', 'sp-nudge');
        nudges.appendChild(button(txt('schedEarlier'), function () { nudge(-1, 0); }));
        nudges.appendChild(button(txt('schedLater'), function () { nudge(0, 1); }));
        s1.appendChild(nudges);
        grid.appendChild(s1);

        // 2. note or reason
        var s2 = section(txt('schedDetails'));
        if (tool !== 'clear') {
            var field = el('div', 'sp-field');
            var lab = el('label', null, needNote ? txt('schedReasonRequired') : txt('schedNoteOptional'));
            var inp = el('input'); inp.type = 'text'; inp.maxLength = 255; inp.value = note; inp.id = 'sched-note';
            lab.htmlFor = inp.id;
            if (needNote) inp.className = 'req';
            inp.placeholder = tool === 'book' ? txt('schedNotePlaceholder') : (needNote ? txt('schedReasonPlaceholder') : '');
            var cnt = el('div', 'sp-cnt', note.length + ' / 255');
            inp.addEventListener('input', function () { note = inp.value; cnt.textContent = note.length + ' / 255'; drawStatus(false); updateButtons(); });
            field.appendChild(lab); field.appendChild(inp); field.appendChild(cnt);
            s2.appendChild(field);
        } else {
            s2.appendChild(el('p', 'sp-meta', txt('schedNoNoteClear')));
        }
        if (tool === 'hold') {
            var lab2 = el('label', 'sched-check'), cb = el('input'); cb.type = 'checkbox'; cb.checked = allLocations;
            cb.addEventListener('change', function () { allLocations = cb.checked; });
            lab2.appendChild(cb); lab2.appendChild(document.createTextNode(' ' + txt('schedAllLocations')));
            s2.appendChild(lab2);
        }
        grid.appendChild(s2);

        // 3. what the server said
        statusSlot = section(txt('schedCheckHead'));
        grid.appendChild(statusSlot);
        panelEl.appendChild(grid);
        drawStatus(checking);

        var acts = el('div', 'sp-acts');
        acts.appendChild(el('span', 'tip', txt('schedHandlesTip')));
        acts.appendChild(button(txt('cancel'), function () { sel = null; result = null; message = null; renderGrid(); renderPanel(false); }));
        var go = button(tool === 'book' ? txt('schedBook', t) : txt('schedSave', t), save, 'pri');
        go.insertBefore(icon(tool === 'book' ? 'bx-calendar-plus' : 'bx-save'), go.firstChild);
        go.id = 'sched-go';
        acts.appendChild(go);
        panelEl.appendChild(acts);
        updateButtons();
    }

    function status(cls, ic, title, lines) {
        var box = el('div', 'sp-status ' + cls);
        box.appendChild(icon(ic));
        var body = el('div');
        body.appendChild(el('b', null, title));
        (lines || []).forEach(function (l) { body.appendChild(el('p', null, l)); });
        box.appendChild(body);
        return { box: box, body: body };
    }

    // The availability-check section: checking, failed, not allowed, a warning, a missing reason, or passed.
    function drawStatus(checking) {
        if (!statusSlot) return;
        while (statusSlot.children.length > 1) statusSlot.removeChild(statusSlot.lastChild);
        var needNote = tool === 'surgery' || tool === 'hold';
        var hard = 0, shadow = 0, warn = [], bad = [];
        if (message) statusSlot.appendChild(status('bad', 'bx-error-circle', message.text).box);
        if (checking || !result) {
            statusSlot.appendChild(status('wait', 'bx-loader-alt', txt('schedChecking')).box);
        } else if (!result.ok) {
            statusSlot.appendChild(status('bad', 'bx-error-circle', txt('schedFailed')).box);
        } else {
            result.problems.forEach(function (p) {
                if (p.level === 'hard') hard++;
                if (p.level === 'shadow') shadow++;
                (p.level === 'warn' ? warn : bad).push(problemText(p));
            });
            if (hard || shadow) {
                var st = status('bad', 'bx-block', txt('schedStatusBad'), bad.concat(warn));
                statusSlot.appendChild(st.box);
                if (shadow && !hard) {
                    var ovr = el('div', 'sp-override');
                    var lk = el('span', 'lk'); lk.appendChild(icon('bx-shield-quarter')); lk.appendChild(document.createTextNode(txt('schedDoctorOnly')));
                    ovr.appendChild(lk);
                    if (result.can_override) {
                        var lab3 = el('label'), cb3 = el('input'); cb3.type = 'checkbox'; cb3.checked = useOverride;
                        cb3.addEventListener('change', function () { useOverride = cb3.checked; updateButtons(); });
                        lab3.appendChild(cb3); lab3.appendChild(document.createTextNode(txt('schedOverride')));
                        ovr.appendChild(lab3);
                    } else {
                        ovr.appendChild(el('span', null, txt('schedOnlyDoctor')));
                    }
                    statusSlot.appendChild(ovr);
                }
            } else if (needNote && note.trim() === '') {
                statusSlot.appendChild(status('wait', 'bx-edit', txt('schedReasonMissing'), [txt('schedReasonMissingText')]).box);
            } else if (warn.length) {
                var sw = status('warn', 'bx-error', txt('schedStatusWarn'), warn);
                if (result.suggestions && result.suggestions.length) {
                    sw.body.appendChild(el('p', null, txt('schedSuggestions')));
                    var sg = el('div', 'sched-suggest');
                    result.suggestions.forEach(function (s) {
                        var b = el('button', null, '★ ' + s.start + '–' + s.end + ' · ' + txt('schedSugg_' + s.reason));
                        b.type = 'button';
                        b.addEventListener('click', function () {
                            sel = { d: sel.d, r0: (toMin(s.start) - M.dayStart) / STEP, r1: (toMin(s.end) - M.dayStart) / STEP - 1 };
                            renderGrid(); runCheck();
                        });
                        sg.appendChild(b);
                    });
                    sw.body.appendChild(sg);
                }
                statusSlot.appendChild(sw.box);
            } else {
                statusSlot.appendChild(status('ok', 'bx-check-circle', txt('schedStatusOk'), [tool === 'book' ? txt('schedNoGaps') : txt('schedNothingInWay')]).box);
            }
        }
        panelEl._state = { needNote: needNote, hard: hard, shadow: shadow };
    }

    function toMin(s) { var p = s.split(':'); return +p[0] * 60 + +p[1]; }

    function button(label, fn, cls) {
        var b = el('button', 'sched-btn' + (cls ? ' ' + cls : ''), label);
        b.type = 'button'; b.addEventListener('click', fn);
        return b;
    }

    function updateButtons() {
        var go = document.getElementById('sched-go');
        var st = panelEl._state;
        if (!go || !st) return;
        var ok = !!result && result.ok && !st.hard && (!st.shadow || (result.can_override && useOverride)) && (!st.needNote || note.trim() !== '');
        go.disabled = !ok;
    }

    function nudge(dStart, dEnd) {
        var r0 = sel.r0 + dStart, r1 = sel.r1 + dEnd;
        if (r0 < 0 || r1 >= ROWS) return;
        var ok = true;
        for (var r = r0; r <= r1; r++) if (!allowed(sel.d, r) && (r < sel.r0 || r > sel.r1)) ok = false;
        if (!ok) { message = { cls: 'bad', text: txt('schedNothingHere') }; renderPanel(false); return; }
        message = null;
        sel = { d: sel.d, r0: r0, r1: r1 };
        renderGrid(); runCheck();
    }

    function save() {
        var t = selTimes(), date = M.days[sel.d].date;
        if (tool === 'book') {
            var q = new URLSearchParams({ loc: M.location, date: date, start: t.start, end: t.end, note: note.trim() });
            if (useOverride) q.set('shadow_override', '1');
            window.location.href = M.newAppointmentUrl + '?' + q.toString();
            return;
        }
        var go = document.getElementById('sched-go');
        if (go) go.disabled = true;
        post(M.urls.override, { loc: M.location, date: date, start: t.start, end: t.end, kind: tool, note: note.trim(), all_locations: allLocations ? 1 : '' }).then(function (res) {
            if (res.ok) { window.location.reload(); return; }
            message = { cls: 'bad', text: failText(res) };
            renderPanel(false);
        });
    }

    function failText(res) {
        if (res.error === 'stranded' && res.stranded) return txt('schedStranded') + ' ' + res.stranded.map(strandedText).join('; ');
        if (res.error === 'conflict' && res.problems) return res.problems.map(problemText).join(' ');
        if (res.error === 'note_required') return txt('schedReasonRequired');
        if (res.error === 'past') return txt('schedPast');
        if (res.error === 'network') return txt('schedNetwork');
        return txt('schedFailed');
    }
    function strandedText(s) {
        return s.date.split('-').reverse().join('/') + ' ' + s.start + '–' + s.end + ' ' + (locName[s.location] || s.location);
    }

    // tools
    var toolButtons = document.querySelectorAll('#sched-tools [data-tool]');
    toolButtons.forEach(function (b) {
        b.addEventListener('click', function () {
            tool = b.dataset.tool;
            toolButtons.forEach(function (x) { x.classList.toggle('on', x === b); x.setAttribute('aria-pressed', x === b ? 'true' : 'false'); });
            var instr = document.getElementById('sched-instr');
            if (instr) { instr.className = 'sched-instr t-' + tool; instr.lastElementChild.textContent = b.dataset.instr || ''; }
            sel = null; result = null; message = null; note = ''; useOverride = false;
            renderGrid(); renderPanel(false);
        });
    });

    document.querySelectorAll('.sched-dialog [data-close]').forEach(function (b) {
        b.addEventListener('click', function () { b.closest('dialog').close(); });
    });

    var tabsEl = document.getElementById('sched-tabs'), moreEl = document.getElementById('sched-tabs-more');
    if (tabsEl && moreEl) {
        var syncMore = function () { moreEl.hidden = tabsEl.scrollWidth <= tabsEl.clientWidth + 1; };
        moreEl.addEventListener('click', function () {
            var atEnd = tabsEl.scrollLeft + tabsEl.clientWidth >= tabsEl.scrollWidth - 2;
            tabsEl.scrollBy({ left: atEnd ? -tabsEl.scrollWidth : tabsEl.clientWidth * 0.7, behavior: 'smooth' });
        });
        window.addEventListener('resize', syncMore);
        var on = tabsEl.querySelector('a.on');
        if (on && on.offsetLeft + on.offsetWidth > tabsEl.clientWidth) tabsEl.scrollLeft = on.offsetLeft - 8;
        syncMore();
    }

    buildCells();
    renderGrid();
    renderPanel(false);
    // Start the view at the first thing of the week rather than at 07:00.
    var first = ROWS;
    for (var d0 = 0; d0 < DAYS; d0++) for (var r0 = 0; r0 < ROWS; r0++) if (cells[d0][r0] && cells[d0][r0].block.type !== 'shadow') { first = Math.min(first, r0); break; }
    if (first < ROWS) gridEl.parentNode.scrollTop = Math.max(0, (first - 2) * 18);
})();

define(['mage/translate'], function ($t) {
    'use strict';

    const maxRateBytes = 12 * 1024 * 1024;
    const maxRateRows = 100000;
    const maxLibraryBytes = 256 * 1024;
    const pageLength = 25;
    const absent = '—';
    const encoder = new TextEncoder();
    const zoneExample = 'zone,country,region,postcode,exclude\n'
        + 'new_england,US,MA,*,0\nnew_england,US,MA,02108,1\n';
    const scenarioExample = 'name,country,region,postcode,weight,qty,subtotal,group,free,expected_method,max_price\n'
        + 'Massachusetts standard,US,MA,01001,2,1,60,0,0,ground,7.00\n'
        + 'Massachusetts threshold,US,MA,01001,2,1,75,0,0,ground,0.00\n'
        + 'Alaska surcharge,US,AK,99501,2,1,75,0,0,ground,18.00\n'
        + 'Ontario delivery,CA,ON,K1A 0B1,2,1,60,0,0,courier,8.00\n';

    function phrase(message, ...values) {
        return message.replace(/%(\d+)/g, (placeholder, index) => values[Number(index) - 1] ?? placeholder);
    }

    function add(parent, tagName, content, className) {
        const node = document.createElement(tagName);
        node.textContent = content ?? absent;
        if (className) {
            node.className = className;
        }
        parent.append(node);
        return node;
    }

    function insertEmpty(body, columns, message) {
        const cell = add(body.insertRow(), 'td', message, 'rates-empty');
        cell.colSpan = columns;
    }

    function button(parent, label, action, id, ariaLabel = label) {
        const control = add(parent, 'button', label, 'action-tertiary');
        control.type = 'button';
        control.dataset.action = action;
        control.dataset.id = id;
        control.setAttribute('aria-label', ariaLabel);
        return control;
    }

    function encodeCell(value) {
        const text = String(value ?? '');
        return /[",\r\n]/.test(text) ? '"' + text.replace(/"/g, '""') + '"' : text;
    }

    function reportCell(value) {
        const text = String(value ?? '');
        return encodeCell(/^[\s]*[=+@-]|^[\t\r\n]/.test(text) ? "'" + text : text);
    }

    function download(name, csv) {
        const url = URL.createObjectURL(new Blob([csv], {type: 'text/csv;charset=utf-8'}));
        const link = document.createElement('a');
        link.download = name;
        link.href = url;
        document.body.append(link);
        link.click();
        link.remove();
        window.setTimeout(() => URL.revokeObjectURL(url), 1000);
    }

    function decodeRow(line) {
        if (!line.includes('"')) {
            return line.split(',');
        }
        if (!/^(?:"(?:[^"]|"")*"|[^",]*)(?:,(?:"(?:[^"]|"")*"|[^",]*))*$/.test(line)) {
            return [];
        }
        return Array.from((',' + line).matchAll(/,("(?:[^"]|"")*"|[^",]*)/g), function (match) {
            return match[1].startsWith('"') ? match[1].slice(1, -1).replace(/""/g, '"') : match[1];
        });
    }

    function scanRates(csv, keys) {
        const rows = [];
        const errors = [];
        if (!csv.trim()) {
            return {rows, errors};
        }
        const records = csv.matchAll(/([^\r\n]*)(\r\n|\n|\r|$)/g);
        const first = records.next().value;
        const header = first[1].length <= 1027
            ? decodeRow(first[1].replace(/^\uFEFF/, '')).map((field) => field.trim())
            : [];
        if (header.length !== keys.length || !keys.every((name, index) => name === header[index])) {
            errors.push({row: 1, message: $t('Keep the KramKit CSV header and column order.'), source: first[1]});
            return {rows, errors};
        }
        let row = 1;
        for (const match of records) {
            const [record, line] = match;
            row += 1;
            if (!line || (line.length <= 1024 && /^ *$/.test(line))) {
                continue;
            }
            if (rows.length === maxRateRows) {
                errors.push({row, message: $t('Use at most 100,000 rate rules.')});
                break;
            }
            if (line.length > 1024 || /[\u0000-\u001f\u007f]/.test(line) || encoder.encode(line).length > 1024) {
                errors.push({row, message: $t('Use up to 1,024 bytes per row and remove control characters.'), source: line});
            } else {
                const values = decodeRow(line);
                if (values.length !== keys.length) {
                    errors.push({row, message: $t('Use all 19 columns and valid CSV quoting.'), source: line});
                } else {
                    rows.push({start: match.index, end: match.index + record.length, length: line.length, row, values});
                }
            }
            if (errors.length >= 100) {
                break;
            }
        }
        return {rows, errors, separator: first[2]};
    }

    function invalid(message, errors = []) {
        return Object.assign(new Error(message), {details: errors});
    }

    return function (config, element) {
        const roles = Object.fromEntries(Array.from(element.querySelectorAll('[data-role]'), (node) => [
            node.dataset.role, node
        ]));
        const action = (name) => element.querySelector('[data-action="' + name + '"]');
        const header = element.dataset.header;
        const keys = header.split(',');
        const key = Object.fromEntries(keys.map((name, index) => [name, index]));
        const formFields = keys.map((name) => roles.editor.elements.namedItem(name));
        const resultLabels = {
            added: $t('Added'),
            lost: $t('Lost'),
            increased: $t('Price increased'),
            decreased: $t('Price decreased'),
            unchanged: $t('Unchanged'),
            unavailable: $t('Unavailable')
        };
        const revisionLabels = {draft: $t('Draft'), approved: $t('Approved'), published: $t('Published')};
        const state = {
            store: roles.store.value,
            data: null,
            revisionId: 0,
            copying: false,
            csv: '',
            document: scanRates('', keys),
            dirty: false,
            editor: null,
            errors: [],
            busy: false,
            retry: null,
            matches: [],
            page: 0,
            report: null,
            reportRows: [],
            reportPage: 0
        };
        let searchTimer;

        const selectedRevision = () => state.data.history.find((item) => Number(item.id) === state.revisionId);
        const editable = () => state.data?.can_edit && (!state.revisionId || state.copying) && !state.retry;
        const pending = () => state.dirty || state.editor?.dirty;
        const needsRefresh = (revision) => Number(revision?.base_generation) !== Number(state.data.generation);

        function preventLeave(event) {
            event.preventDefault();
            event.returnValue = true;
        }

        function syncPending() {
            if (pending()) {
                window.addEventListener('beforeunload', preventLeave);
            } else {
                window.removeEventListener('beforeunload', preventLeave);
            }
        }

        function confirmDiscard() {
            return !pending() || window.confirm($t('Discard your unsaved workspace changes?'));
        }

        function note(message, level = 'notice', focus = false) {
            roles.message.textContent = message;
            roles.message.className = 'message message-' + level;
            roles.message.hidden = !message;
            if (focus && message) {
                roles.message.focus();
            }
        }

        function showErrors(error) {
            state.errors = Array.isArray(error.details) ? error.details : [];
            roles.rejects.hidden = state.errors.length === 0;
            roles['error-list'].replaceChildren();
            state.errors.slice(0, 10).forEach(function (detail) {
                const message = detail.row
                    ? phrase($t('Row %1. %2'), detail.row, detail.message)
                    : detail.message;
                add(roles['error-list'], 'li', message);
            });
            if (state.errors.length > 10) {
                add(roles['error-list'], 'li', phrase($t('%1 more in the rejects CSV.'), state.errors.length - 10));
            }
        }

        async function request(operation, fields = {}, store = state.store) {
            const body = new URLSearchParams({form_key: element.dataset.formKey, store_id: store, operation, ...fields});
            let response;
            try {
                const raw = await fetch(element.dataset.url, {
                    method: 'POST',
                    credentials: 'same-origin',
                    mode: 'same-origin',
                    cache: 'no-store',
                    headers: {'X-Requested-With': 'XMLHttpRequest'},
                    body
                });
                response = await raw.json();
            } catch (error) {
                throw invalid($t('Could not contact the workspace. Check your Admin session and reload the store view.'));
            }
            if (!response.success) {
                throw invalid(response.message || $t('The workspace could not complete the request.'), response.errors);
            }
            return response;
        }

        function updateContext() {
            const revision = selectedRevision();
            const active = Number(state.data.active_id);
            roles['scope-summary'].hidden = false;
            roles.active.textContent = active ? phrase($t('Revision #%1'), active) : $t('Configured table');
            if (editable()) {
                roles.viewing.textContent = pending()
                    ? $t('Unsaved draft')
                    : $t('Active rates');
            } else if (revision) {
                roles.viewing.textContent = phrase($t('#%1 · %2'), revision.id, revision.label);
            } else {
                roles.viewing.textContent = $t('Active rates');
            }
            if (state.retry) {
                roles.viewing.textContent = $t('Reload required');
            }
        }

        function updateActions() {
            action('reload').disabled = state.busy || !state.store;
            roles.store.disabled = state.busy || roles.store.options.length === 0;
            roles.workspace.inert = state.busy || Boolean(state.retry);
            element.setAttribute('aria-busy', String(state.busy));
            if (!state.data) {
                return;
            }
            const canEdit = editable();
            const revision = selectedRevision();
            const reviewing = revision && !state.copying;
            const stale = reviewing && needsRefresh(revision);
            const current = Boolean(revision) && Number(revision.id) === Number(state.data.active_id);
            roles.save.hidden = !canEdit;
            roles.review.hidden = canEdit || !reviewing;
            roles.zones.readOnly = roles.scenarios.readOnly = !canEdit;
            roles['scenario-example'].hidden = Boolean(roles.scenarios.value.trim());
            roles['import-fields'].hidden = !canEdit;
            roles['revision-bar'].hidden = roles.save.hidden && roles.review.hidden;
            element.querySelectorAll('[data-needs-edit]').forEach(function (control) {
                control.disabled = !canEdit;
            });
            action('add').disabled = !canEdit || state.document.errors.length > 0;
            action('active').disabled = state.revisionId === 0 && !state.copying;
            action('copy').disabled = !reviewing || !state.data.can_edit;
            action('copy').hidden = !state.data.can_edit;
            action('approve').disabled = !reviewing || stale || revision.status !== 'draft';
            action('approve').hidden = !state.data.can_review;
            action('publish').disabled = !reviewing || stale || revision.status !== 'approved';
            action('publish').hidden = !state.data.can_publish;
            action('compare').disabled = !reviewing || Boolean(state.retry);
            action('report').disabled = !state.report;
            if (reviewing) {
                const status = current ? $t('Active') : revisionLabels[revision.status] ?? revision.status;
                roles['review-status'].textContent = phrase($t('Revision #%1 · %2'), revision.id, status);
                if (stale && revision.status !== 'published') {
                    roles['review-status'].textContent += ' ' + $t('Active rates changed. Copy this revision to a new draft.');
                }
            }
            updateContext();
        }

        async function run(callback) {
            if (state.busy) {
                return;
            }
            state.busy = true;
            showErrors({});
            updateActions();
            try {
                await callback();
            } catch (error) {
                showErrors(error);
                const message = state.retry
                    ? $t('The revision action completed. Reload to get the latest store view state.')
                    : error.message;
                note(message, 'error', true);
            } finally {
                state.busy = false;
                updateActions();
            }
        }

        function renderPager(prefix, rows, page, size) {
            const start = page * size;
            roles[prefix + '-count'].textContent = rows.length
                ? phrase($t('%1–%2 of %3'), start + 1, Math.min(rows.length, start + size), rows.length)
                : $t('0 results');
            action(prefix + '-prev').disabled = page === 0;
            action(prefix + '-next').disabled = start + size >= rows.length;
            return rows.slice(start, start + size);
        }

        function renderRates() {
            const body = roles['rates-body'];
            const rows = renderPager('rates', state.matches, state.page, Number(roles['page-size'].value));
            const malformed = state.document.errors.length > 0;
            roles['grid-error'].hidden = !malformed;
            roles['grid-error'].textContent = malformed
                ? $t('The stored CSV has invalid rows. Export it for recovery or import a corrected file.')
                : '';
            body.replaceChildren();
            if (!rows.length) {
                insertEmpty(body, 8, roles.search.value.trim() ? $t('No matching rate rules.') : $t('No rate rules.'));
            }
            const chargeLabels = {
                per_item: $t('Per item %1'),
                per_weight: $t('Per weight %1'),
                percent: $t('%1% of subtotal'),
                minimum: $t('Min %1'),
                maximum: $t('Max %1')
            };
            const rangeLabels = {weight: $t('Weight %1'), qty: $t('Qty %1'), subtotal: $t('Subtotal %1')};
            rows.forEach(function (entry) {
                const values = entry.values;
                const field = (name) => values[key[name]].trim();
                const row = body.insertRow();
                add(row, 'td', entry.row);
                const method = add(row, 'td', '');
                add(method, 'strong', field('title') || absent);
                add(method, 'div', field('method') || absent, 'rates-muted');
                add(row, 'td', ['country', 'region', 'postcode'].map((name) => field(name) || '*').join(' / '));
                add(row, 'td', field('group') || '*');
                const ranges = add(row, 'td', '');
                Object.entries(rangeLabels).forEach(function ([name, label]) {
                    const lower = field('min_' + name);
                    const upper = field('max_' + name);
                    if (lower || upper) {
                        add(ranges, 'div', phrase(label, (lower || '0') + '–' + (upper || '∞')));
                    }
                });
                if (!ranges.childElementCount) {
                    ranges.textContent = absent;
                }
                const charge = add(row, 'td', phrase($t('Base %1'), field('base') || absent));
                Object.entries(chargeLabels).forEach(function ([name, label]) {
                    if (field(name) && (name === 'maximum' || Number(field(name)) !== 0)) {
                        add(charge, 'div', phrase(label, field(name)), 'rates-muted');
                    }
                });
                add(row, 'td', field('priority') || '0');
                const controls = add(row, 'td', '', 'rates-row-actions');
                if (editable() && !malformed) {
                    button(controls, $t('Edit'), 'edit', entry.start, phrase($t('Edit CSV row %1'), entry.row));
                    button(controls, $t('Delete'), 'delete', entry.start, phrase($t('Delete CSV row %1'), entry.row));
                } else {
                    controls.textContent = absent;
                }
            });
        }

        function applySearch(resetPage = true) {
            window.clearTimeout(searchTimer);
            const query = roles.search.value.trim().toLocaleLowerCase();
            state.matches = query
                ? state.document.rows.filter((row) => row.values.join(' ').toLocaleLowerCase().includes(query))
                : state.document.rows;
            state.page = resetPage ? 0 : Math.min(
                state.page,
                Math.max(0, Math.ceil(state.matches.length / Number(roles['page-size'].value)) - 1)
            );
            renderRates();
        }

        function renderHistory() {
            const body = roles['history-body'];
            body.replaceChildren();
            if (state.data.history.length === 0) {
                insertEmpty(body, 6, $t('There are no saved revisions for this store view.'));
            }
            state.data.history.forEach(function (revision) {
                const id = Number(revision.id);
                const row = body.insertRow();
                if (id === state.revisionId && !state.copying) {
                    row.classList.add('rates-selected');
                }
                add(row, 'td', '#' + id);
                add(row, 'td', revision.label);
                add(row, 'td', id === Number(state.data.active_id)
                    ? $t('Active') : revisionLabels[revision.status] ?? revision.status);
                add(row, 'td', revision.created_at);
                add(row, 'td', revision.author);
                const controls = add(row, 'td', '', 'rates-row-actions');
                button(controls, $t('View'), 'view', id, phrase($t('View revision #%1'), id));
                if (state.data.can_edit && revision.status === 'published' && id !== Number(state.data.active_id)) {
                    button(controls, $t('Restore as draft'), 'restore', id, phrase($t('Restore revision #%1 as a draft'), id));
                }
            });
        }

        function closeEditor(restoreFocus = false) {
            const trigger = state.editor?.trigger;
            roles.editor.hidden = true;
            state.editor = null;
            syncPending();
            if (restoreFocus && trigger) {
                (trigger.isConnected ? trigger : roles.search).focus();
            }
        }

        function openEditor(index, trigger) {
            if (!editable() || state.document.errors.length
                || (state.editor?.dirty && !window.confirm($t('Discard the pending rate row edits?')))
            ) {
                return;
            }
            const entry = state.document.rows.find((item) => item.start === index);
            const defaults = {method: '', title: '', country: '*', region: '*', postcode: '*', group: '*', base: '0'};
            state.editor = {entry, trigger, dirty: false};
            formFields.forEach((field, fieldIndex) => {
                field.value = entry ? entry.values[fieldIndex] : defaults[field.name] ?? '';
            });
            roles['editor-title'].textContent = entry
                ? phrase($t('Edit CSV row %1'), entry.row)
                : $t('Add rate rule');
            roles['editor-error'].hidden = true;
            roles.editor.hidden = false;
            syncPending();
            formFields[0].focus();
        }

        function replaceRates(csv) {
            const document = scanRates(csv, keys);
            if (document.errors.length) {
                throw invalid($t('Correct the CSV format and try again.'), document.errors);
            }
            if (csv !== state.csv) {
                state.csv = csv;
                state.document = document;
                state.dirty = true;
                syncPending();
            }
            showErrors({});
            applySearch(false);
            updateActions();
        }

        function editRate(event) {
            event.preventDefault();
            if (!editable() || !state.editor) {
                return;
            }
            const values = formFields.map((field) => field.value);
            const line = values.map(encodeCell).join(',');
            const entry = state.editor.entry;
            const separator = state.document.separator || '\n';
            let csv;
            if (entry) {
                if (entry.values.every((value, index) => value === values[index])) {
                    closeEditor(true);
                    updateContext();
                    return;
                }
                csv = state.csv.slice(0, entry.start) + line + state.csv.slice(entry.start + entry.length);
            } else if (!state.csv.trim()) {
                csv = header + separator + line + separator;
            } else {
                csv = /[\r\n]$/.test(state.csv) ? state.csv + line + separator : state.csv + separator + line;
            }
            try {
                if (encoder.encode(csv).length > maxRateBytes) {
                    throw invalid($t('Use a rates CSV up to 12 MiB.'));
                }
                replaceRates(csv);
                closeEditor(true);
                updateContext();
                note($t('Rate staged. Save the draft to validate it.'));
            } catch (error) {
                roles['editor-error'].hidden = false;
                roles['editor-error'].textContent = error.details?.[0]?.message || error.message;
            }
        }

        function deleteRate(index) {
            const entry = state.document.rows.find((item) => item.start === index);
            if (!editable() || !entry || !window.confirm(phrase($t('Remove CSV row %1 from the draft?'), entry.row))) {
                return;
            }
            if (state.editor?.dirty && !window.confirm($t('Discard the pending rate row edits?'))) {
                return;
            }
            closeEditor();
            replaceRates(state.document.rows.length === 1 ? '' : state.csv.slice(0, index) + state.csv.slice(entry.end));
            roles.search.focus();
            note($t('Rate removed from the workspace. Save the draft to validate the change.'));
        }

        function showReport() {
            const changes = state.report?.changes ?? [];
            const filter = roles['compare-filter'].value;
            state.reportRows = filter ? changes.filter((row) => row.status === filter) : changes;
            state.reportPage = 0;
            renderReportPage();
        }

        function renderReportPage() {
            const body = roles['comparison-body'];
            body.replaceChildren();
            const rows = renderPager('comparison', state.reportRows, state.reportPage, pageLength);
            if (!rows.length) {
                insertEmpty(body, 7, $t('No comparison results for this selection.'));
            }
            rows.forEach(function (change) {
                const row = body.insertRow();
                add(row, 'td', change.scenario);
                add(row, 'td', change.method || absent);
                add(row, 'td', change.before);
                add(row, 'td', change.after);
                const status = add(row, 'td', resultLabels[change.status] ?? change.status);
                if (change.status === 'lost' || change.status === 'increased') {
                    status.classList.add('rates-attention');
                }
                add(row, 'td', (change.before_row || absent) + ' → ' + (change.row || absent));
                add(row, 'td', change.reason || absent);
            });
        }

        function setReport(report) {
            state.report = report;
            roles.report.hidden = !report;
            if (!report) {
                roles['comparison-body'].replaceChildren();
                state.reportRows = [];
                return;
            }
            roles['report-title'].textContent = phrase(
                $t('Revision #%1 compared with %2'),
                state.revisionId,
                report.active_id ? phrase($t('Revision #%1'), report.active_id) : $t('Configured table')
            );
            const summaryLabels = {
                scenarios: $t('Scenarios'),
                failures: $t('Failed expectations'),
                new_free: $t('New free services'),
                ...resultLabels
            };
            roles.summary.replaceChildren();
            Object.entries(summaryLabels).forEach(function ([keyName, label]) {
                if (Object.hasOwn(report.summary, keyName)) {
                    const item = add(roles.summary, 'div', '');
                    add(item, 'dt', label);
                    add(item, 'dd', report.summary[keyName]);
                }
            });
            roles.warnings.hidden = report.warnings.length === 0;
            roles['warning-list'].replaceChildren();
            report.warnings.forEach((warning) => add(roles['warning-list'], 'li', warning));
            roles['compare-filter'].value = '';
            showReport();
        }

        function exportReport() {
            const {changes, warnings, summary} = state.report;
            const lines = ['type,scenario,method,before,after,status,before_row,row,reason'];
            changes.forEach(function (change) {
                lines.push(['result', change.scenario, change.method, change.before, change.after,
                    change.status, change.before_row, change.row, change.reason].map(reportCell).join(','));
            });
            Object.entries(summary).forEach(function ([name, count]) {
                lines.push(['summary', '', '', '', count, name, '', '', ''].map(reportCell).join(','));
            });
            warnings.forEach(function (warning) {
                lines.push(['warning', '', '', '', '', '', '', '', warning].map(reportCell).join(','));
            });
            download('shipping-rate-comparison-' + state.revisionId + '.csv', lines.join('\r\n') + '\r\n');
        }

        function startCopy(revisionId) {
            state.copying = true;
            state.dirty = true;
            roles.label.value = phrase($t('Copy of revision #%1'), revisionId);
            syncPending();
            updateActions();
            applySearch();
            renderHistory();
        }

        async function load(store, revisionId = 0, copy = false) {
            const fields = revisionId ? {revision_id: revisionId} : {};
            const data = await request('load', fields, store);
            state.retry = null;
            state.store = store;
            state.data = data;
            state.revisionId = Number(revisionId);
            state.copying = false;
            state.csv = data.csv;
            state.document = scanRates(data.csv, keys);
            state.dirty = false;
            roles.store.value = store;
            roles.zones.value = data.zones;
            roles.scenarios.value = data.scenarios;
            roles.label.value = '';
            roles.search.value = '';
            roles.file.value = '';
            roles.workspace.hidden = false;
            closeEditor();
            setReport(null);
            if (copy) {
                startCopy(revisionId);
            } else {
                updateActions();
                applySearch();
                renderHistory();
            }
        }

        async function refreshAfterMutation(revisionId, message) {
            state.retry = {revisionId, message};
            state.dirty = false;
            syncPending();
            await load(state.store, revisionId);
            note(message, 'success', true);
        }

        function openRevision(revisionId, copy = false) {
            if (!confirmDiscard()) {
                return;
            }
            run(async function () {
                note($t('Loading revision…'));
                await load(state.store, revisionId, copy);
                const message = copy
                    ? phrase($t('Revision #%1 copied. Save a draft to begin the review.'), revisionId)
                    : '';
                note(message, 'notice', copy);
                if (!copy) {
                    roles.viewing.tabIndex = -1;
                    roles.viewing.focus();
                }
            });
        }

        roles.editor.addEventListener('submit', editRate);
        roles.editor.addEventListener('input', function () {
            state.editor.dirty = true;
            syncPending();
            updateContext();
        });
        roles.store.addEventListener('change', function () {
            const store = roles.store.value;
            roles.store.value = state.store;
            if (confirmDiscard()) {
                run(async function () {
                    note($t('Loading store view…'));
                    await load(store);
                    note('');
                });
            }
        });
        roles.search.addEventListener('input', function () {
            window.clearTimeout(searchTimer);
            searchTimer = window.setTimeout(applySearch, 120);
        });
        roles['page-size'].addEventListener('change', () => applySearch());
        roles['compare-filter'].addEventListener('change', showReport);
        roles.format.addEventListener('change', function () {
            const isNative = roles.format.value !== 'kramkit';
            roles['native-options'].hidden = !isNative;
            roles.method.required = roles.title.required = isNative;
        });

        [roles.zones, roles.scenarios, roles.label].forEach(function (field) {
            field.addEventListener('input', function () {
                state.dirty = true;
                syncPending();
                updateContext();
                roles['scenario-example'].hidden = Boolean(roles.scenarios.value.trim());
            });
        });

        roles['import-form'].addEventListener('submit', function (event) {
            event.preventDefault();
            const file = roles.file.files[0];
            if (!file || !editable()) {
                return;
            }
            if ((state.csv || state.editor?.dirty) && !window.confirm($t('Replace the working rates with this CSV?'))) {
                return;
            }
            run(async function () {
                note($t('Reading the selected CSV…'));
                if (file.size === 0 || file.size > maxRateBytes) {
                    throw invalid($t('Select a nonempty CSV up to 12 MiB.'));
                }
                let csv;
                try {
                    csv = new TextDecoder('utf-8', {fatal: true, ignoreBOM: true}).decode(await file.arrayBuffer());
                } catch (error) {
                    throw invalid($t('Select a valid UTF-8 CSV.'));
                }
                if (roles.format.value !== 'kramkit') {
                    const data = await request('convert', {
                        csv,
                        format: roles.format.value,
                        method: roles.method.value.trim(),
                        title: roles.title.value.trim()
                    });
                    csv = data.csv;
                }
                replaceRates(csv);
                closeEditor();
                roles.file.value = '';
                note($t('CSV imported into the workspace. Save the draft to validate it.'), 'success', true);
            });
        });

        roles.save.addEventListener('submit', function (event) {
            event.preventDefault();
            if (!editable()) {
                return;
            }
            if (state.editor?.dirty) {
                note($t('Apply or cancel the pending row edits before saving the draft.'), 'warning', true);
                return;
            }
            run(async function () {
                const label = roles.label.value.trim();
                if (!label) {
                    throw invalid($t('Enter a label for the draft.'));
                }
                if (state.document.errors.length) {
                    throw invalid($t('Correct the rate CSV before saving a draft.'), state.document.errors);
                }
                if ([roles.zones.value, roles.scenarios.value].some((csv) => encoder.encode(csv).length > maxLibraryBytes)) {
                    throw invalid($t('Use a CSV up to 256 KiB for each of the zones and scenarios libraries.'));
                }
                note($t('Validating the draft…'));
                const saved = await request('save', {
                    generation: state.data.generation,
                    label,
                    csv: state.csv,
                    zones: library('zones'),
                    scenarios: library('scenarios')
                });
                await refreshAfterMutation(saved.id, phrase($t('Draft #%1 saved. Compare it with the active rates.'), saved.id));
            });
        });

        function review(operation) {
            const id = state.revisionId;
            if (!id || state.copying) {
                return;
            }
            if (operation === 'publish' && !window.confirm(phrase(
                $t('Publish revision #%1 as the active rates for %2?'), id, roles.store.selectedOptions[0].textContent.trim()
            ))) {
                return;
            }
            run(async function () {
                note(operation === 'publish' ? $t('Publishing revision…') : $t('Reviewing revision…'));
                await request(operation, {revision_id: id, generation: state.data.generation});
                const message = operation === 'publish'
                    ? phrase($t('Revision #%1 is now active.'), id)
                    : phrase($t('Revision #%1 approved.'), id);
                await refreshAfterMutation(id, message);
            });
        }

        function loadExample(role, csv) {
            const textarea = roles[role];
            if (editable() && (!textarea.value || window.confirm($t('Replace the current CSV with the example?')))) {
                textarea.value = csv;
                textarea.dispatchEvent(new Event('input'));
                textarea.focus();
            }
        }

        function addScenario() {
            const current = roles.scenarios.value.trim();
            const header = scenarioExample.split('\n', 1)[0];
            const baseName = 'Massachusetts standard';
            let name = baseName;
            let ordinal = 2;
            while (current.includes(name + ',')) {
                name = baseName + ' ' + ordinal++;
            }
            roles.scenarios.value = (current || header) + '\n' + name + ',US,MA,01001,2,1,60,0,0,,\n';
            roles.scenarios.dispatchEvent(new Event('input'));
            roles.scenarios.focus();
        }

        function library(key) {
            const original = state.data[key] || '';
            return original.replace(/\r\n?/g, '\n') === roles[key].value ? original : roles[key].value;
        }

        const handlers = {
            reload: function () {
                if (!state.retry && !confirmDiscard()) {
                    return;
                }
                const revision = state.retry?.revisionId ?? state.revisionId;
                const message = state.retry?.message ?? '';
                run(async function () {
                    note($t('Reloading store view…'));
                    await load(state.store, revision);
                    note(message, 'success', Boolean(message));
                });
            },
            active: () => openRevision(0),
            view: (control) => openRevision(Number(control.dataset.id)),
            restore: (control) => openRevision(Number(control.dataset.id), true),
            copy: function () {
                if (state.data.can_edit && state.revisionId) {
                    startCopy(state.revisionId);
                    setReport(null);
                    note($t('Revision copied. Save a draft to begin the review.'), 'notice', true);
                }
            },
            add: (control) => openEditor(null, control),
            edit: (control) => openEditor(Number(control.dataset.id), control),
            delete: (control) => deleteRate(Number(control.dataset.id)),
            cancel: function () {
                if (!state.editor.dirty || window.confirm($t('Discard the pending rate row edits?'))) {
                    closeEditor(true);
                    updateContext();
                }
            },
            sample: () => download('shipping-rates-example.csv', element.dataset.sample),
            export: () => download('shipping-rates-store-' + state.store + '.csv', state.csv),
            rejects: function () {
                const rows = state.errors.map((item) => [item.row, item.message, item.source].map(reportCell).join(','));
                download('shipping-rate-rejects.csv', 'row,message,source\r\n' + rows.join('\r\n') + '\r\n');
            },
            'export-zones': () => download('shipping-zones-' + state.store + '.csv', library('zones')),
            'export-scenarios': () => download('shipping-scenarios-' + state.store + '.csv', library('scenarios')),
            'example-zones': () => loadExample('zones', zoneExample),
            'add-scenario': addScenario,
            'example-scenarios': () => loadExample('scenarios', scenarioExample),
            'rates-prev': function () {
                state.page -= 1;
                renderRates();
            },
            'rates-next': function () {
                state.page += 1;
                renderRates();
            },
            'comparison-prev': function () {
                state.reportPage -= 1;
                renderReportPage();
            },
            'comparison-next': function () {
                state.reportPage += 1;
                renderReportPage();
            },
            compare: function () {
                run(async function () {
                    note($t('Comparing scenario results…'));
                    setReport(await request('compare', {revision_id: state.revisionId}));
                    note('');
                }).then(function () {
                    if (state.report) {
                        roles['report-title'].focus();
                    }
                });
            },
            report: exportReport,
            approve: () => review('approve'),
            publish: () => review('publish')
        };

        element.addEventListener('click', function (event) {
            const control = event.target.closest('button[data-action]');
            if (control && !control.disabled && !state.busy) {
                handlers[control.dataset.action](control);
            }
        });

        if (state.store) {
            run(async function () {
                await load(state.store);
                note('');
            });
        }
    };
});

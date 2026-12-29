define(['mage/translate'], function ($t) {
    'use strict';

    function add(parent, tag, text) {
        const element = document.createElement(tag);
        element.textContent = text;
        parent.append(element);
        return element;
    }

    function show(output, response) {
        const reasons = {
            selected: $t('Selected'),
            matched: $t('Lower priority'),
            incomplete: $t('Needs region or postal code'),
            withheld: $t('A higher priority may apply once the address is complete'),
            country: $t('Country mismatch'),
            region: $t('Region mismatch'),
            postcode: $t('Postal code mismatch'),
            group: $t('Customer group mismatch'),
            weight: $t('Weight outside range'),
            qty: $t('Quantity outside range'),
            subtotal: $t('Subtotal outside range')
        };
        output.replaceChildren();
        if (!response.success) {
            add(output, 'p', response.message || $t('Could not evaluate the table.'));
            return;
        }

        const previous = response.previous || {};
        const draft = response.methods;
        const codes = new Set([...Object.keys(previous), ...Object.keys(draft)]);
        if (response.previous === null) {
            add(output, 'p', $t('The original table is invalid. Only draft rates can be shown.'));
        }
        if (!codes.size) {
            add(output, 'p', $t('No delivery methods matched.'));
        } else {
            const table = add(output, 'table', '');
            table.className = 'data-grid';
            const head = table.createTHead().insertRow();
            [$t('Method'), $t('Original'), $t('Draft'), $t('Draft row')].forEach(function (title) {
                add(head, 'th', title);
            });
            const body = table.createTBody();
            codes.forEach(function (code) {
                const before = Object.hasOwn(previous, code) ? previous[code] : null;
                const after = Object.hasOwn(draft, code) ? draft[code] : null;
                const row = body.insertRow();
                add(row, 'td', (after || before).title);
                add(row, 'td', before?.price ?? '—');
                add(row, 'td', after?.price ?? '—');
                add(row, 'td', after?.row ?? '—');
            });
        }
        const details = add(output, 'details', '');
        add(details, 'summary', $t('Why these rates?'));
        const list = add(details, 'ul', '');
        Object.entries(response.reasons).forEach(function ([row, reason]) {
            add(list, 'li', $t('Row %1').replace('%1', row) + ' · ' + reasons[reason]);
        });
    }

    return function (config, element) {
        const field = document.getElementById(element.dataset.field);
        const output = element.querySelector('[data-role="output"]');
        const button = element.querySelector('[data-action="preview"]');
        const file = element.querySelector('[data-role="file"]');
        const sample = element.querySelector('[data-action="sample"]');
        const original = field.defaultValue;
        let version = 0;

        function reset() {
            version += 1;
            output.replaceChildren();
            button.disabled = false;
        }

        sample.href = 'data:text/csv;charset=utf-8,' + encodeURIComponent(element.dataset.sample);
        element.addEventListener('input', reset);
        field.addEventListener('input', reset);
        file.addEventListener('change', async function () {
            const csv = file.files[0];
            file.value = '';
            if (!csv) {
                return;
            }
            reset();
            if (field.disabled || field.readOnly) {
                add(output, 'p', $t('Turn off inheritance before editing this table.'));
                return;
            }
            if (csv.size === 0 || csv.size > 60000) {
                add(output, 'p', $t('Select a nonempty CSV of at most 60,000 bytes.'));
                return;
            }
            const current = version;
            try {
                const content = new TextDecoder('utf-8', {fatal: true}).decode(await csv.arrayBuffer());
                if (version === current && !field.disabled && !field.readOnly) {
                    field.value = content;
                    field.dispatchEvent(new Event('change', {bubbles: true}));
                    add(output, 'p', $t('Draft loaded. Compare rates before saving.'));
                }
            } catch (error) {
                add(output, 'p', $t('Could not read the UTF-8 file.'));
            }
        });
        button.addEventListener('click', async function () {
            reset();
            const current = version;
            const payload = new URLSearchParams({
                form_key: window.FORM_KEY,
                draft: field.value,
                previous: original,
                free: element.querySelector('[data-role="free"]').checked ? '1' : '0'
            });
            element.querySelectorAll('[data-input]').forEach(function (input) {
                payload.set(input.dataset.input, input.value.trim());
            });
            button.disabled = true;
            try {
                const response = await fetch(element.dataset.url, {
                    method: 'POST',
                    credentials: 'same-origin',
                    mode: 'same-origin',
                    cache: 'no-store',
                    body: payload
                });
                const data = await response.json();
                if (version === current) {
                    show(output, data);
                }
            } catch (error) {
                if (version === current) {
                    add(output, 'p', $t('Could not preview rates. Refresh the page and try again.'));
                }
            } finally {
                if (version === current) {
                    button.disabled = false;
                }
            }
        });
    };
});

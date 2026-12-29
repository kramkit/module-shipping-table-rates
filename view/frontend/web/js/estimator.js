(function () {
    'use strict';

    const selectionField = /^(?:super_attribute\[[1-9]\d*\]|options\[[1-9]\d*\](?:\[[a-z_]*\])?)$/;

    function renderMethods(result, methods) {
        const list = document.createElement('ul');
        list.className = 'kramkit-rate-estimator__methods';

        for (const method of methods) {
            const row = document.createElement('li');
            const label = document.createElement('div');
            const title = document.createElement('span');
            const price = document.createElement('strong');
            title.textContent = method.title;
            price.textContent = method.price;
            label.append(title);

            if (method.description) {
                const description = document.createElement('small');
                description.textContent = method.description;
                label.append(description);
            }

            row.append(label, price);
            list.append(row);
        }

        result.replaceChildren(list);
    }

    function init(element) {
        const productForm = document.getElementById('product_addtocart_form');
        const form = element.querySelector('[data-role="estimate-form"]');
        if (!productForm || !form) {
            return;
        }

        const country = form.querySelector('[data-role="country"]');
        const postcode = form.querySelector('[data-role="postcode"]');
        const regionOptions = form.querySelector('[data-role="region-options"]');
        const regionText = form.querySelector('[data-role="region-text"]');
        const regionSelect = form.querySelector('[data-role="region-select"]');
        const regionCode = form.querySelector('[data-role="region-code"]');
        const result = element.querySelector('[data-role="result"]');
        const messages = element.dataset;
        const directory = new Map();
        let pendingEstimate = null;
        let pendingRegions = null;

        function clearEstimate() {
            pendingEstimate?.abort();
            pendingEstimate = null;
            result.replaceChildren();
        }

        function showRegions(regions) {
            regionSelect.length = 1;
            regionSelect.value = '';
            regionCode.value = '';
            for (const region of regions) {
                regionSelect.add(new Option(region.name, region.code));
            }
            regionOptions.hidden = regionSelect.disabled = regions.length === 0;
            regionText.hidden = regionCode.disabled = !country.value || regions.length > 0;
        }

        async function updateRegions() {
            pendingRegions?.abort();
            pendingRegions = null;
            clearEstimate();
            showRegions([]);
            const selectedCountry = country.value;
            if (!selectedCountry) {
                return;
            }
            if (directory.has(selectedCountry)) {
                showRegions(directory.get(selectedCountry));
                return;
            }

            regionText.hidden = regionCode.disabled = true;
            const request = new AbortController();
            pendingRegions = request;
            result.textContent = messages.regionLoading;
            try {
                const url = new URL(messages.regionsUrl, document.baseURI);
                url.searchParams.set('country', selectedCountry);
                const response = await fetch(url, {
                    credentials: 'same-origin',
                    mode: 'same-origin',
                    redirect: 'error',
                    signal: request.signal
                });
                const {regions} = await response.json();
                if (!response.ok || !Array.isArray(regions)) {
                    throw new Error('Invalid region response');
                }
                if (request === pendingRegions && country.value === selectedCountry) {
                    directory.set(selectedCountry, regions);
                    showRegions(regions);
                    result.replaceChildren();
                }
            } catch {
                if (request === pendingRegions) {
                    showRegions([]);
                    result.replaceChildren();
                }
            } finally {
                if (request === pendingRegions) {
                    pendingRegions = null;
                }
            }
        }

        function currentInputs() {
            const quantity = productForm.elements.namedItem('qty');
            const inputs = new URLSearchParams({
                product_id: messages.productId,
                qty: quantity ? quantity.value.trim() : '1',
                country: country.value,
                region: (regionSelect.disabled ? regionCode.value : regionSelect.value).trim(),
                postcode: postcode.value.trim(),
                mode: form.elements.namedItem('mode').value
            });
            for (const [name, value] of new FormData(productForm)) {
                if (selectionField.test(name) && typeof value === 'string') {
                    inputs.append(name, value);
                }
            }
            return inputs;
        }

        function productChanged(event) {
            const control = event.target;
            if (control.form === productForm && (control.name === 'qty' || selectionField.test(control.name))) {
                clearEstimate();
            }
        }

        country.addEventListener('change', updateRegions);
        form.addEventListener('input', clearEstimate);
        form.addEventListener('change', function (event) {
            if (event.target !== country) {
                clearEstimate();
            }
        });
        document.addEventListener('input', productChanged, true);
        document.addEventListener('change', productChanged, true);
        window.addEventListener('configurable-selection-changed', clearEstimate);
        window.addEventListener('update-qty-' + messages.productId, clearEstimate);
        window.addEventListener('private-content-loaded', function () {
            if (form.elements.namedItem('mode').value === 'combined') {
                clearEstimate();
            }
        });
        window.addEventListener('storage', function () {
            if (form.elements.namedItem('mode').value === 'combined') {
                clearEstimate();
            }
        });

        form.addEventListener('submit', async function (event) {
            event.preventDefault();
            if (pendingRegions) {
                result.textContent = messages.regionLoading;
                return;
            }
            clearEstimate();

            const inputs = currentInputs();
            const quantity = inputs.get('qty');
            if (!/^\d{1,10}(?:\.\d{1,4})?$/.test(quantity) || Number(quantity) <= 0 || Number(quantity) > 100000) {
                result.textContent = messages.quantity;
                return;
            }

            const formKey = productForm.elements.namedItem('form_key')?.value;
            if (!formKey) {
                result.textContent = messages.refresh;
                return;
            }

            const request = new AbortController();
            const fingerprint = inputs.toString();
            pendingEstimate = request;
            result.textContent = messages.loading;

            try {
                inputs.set('form_key', formKey);
                const response = await fetch(form.action, {
                    method: 'POST',
                    credentials: 'same-origin',
                    mode: 'same-origin',
                    redirect: 'error',
                    cache: 'no-store',
                    headers: {Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest'},
                    body: inputs,
                    signal: request.signal
                });
                const estimate = await response.json();
                if (request !== pendingEstimate) {
                    return;
                }
                if (fingerprint !== currentInputs().toString()) {
                    result.replaceChildren();
                    return;
                }
                if (!response.ok || !estimate.success || !Array.isArray(estimate.methods)) {
                    result.textContent = typeof estimate.message === 'string' && estimate.message
                        ? estimate.message
                        : messages.unavailable;
                } else if (!estimate.methods.length) {
                    result.textContent = estimate.incomplete ? messages.incomplete : messages.noMethods;
                } else {
                    renderMethods(result, estimate.methods);
                }
            } catch {
                if (request === pendingEstimate) {
                    result.textContent = messages.unavailable;
                }
            } finally {
                if (request === pendingEstimate) {
                    pendingEstimate = null;
                }
            }
        });

        window.addEventListener('pageshow', function (event) {
            if (event.persisted) {
                form.reset();
                updateRegions();
                element.open = false;
            }
        });

        updateRegions();
        element.hidden = false;
    }

    function initialize() {
        document.querySelectorAll('[data-kramkit-rate-estimator]').forEach(init);
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', initialize, {once: true});
    } else {
        initialize();
    }
})();

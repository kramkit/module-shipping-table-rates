'use strict';

const test = require('node:test');
const assert = require('node:assert/strict');
const {readFileSync} = require('node:fs');
const {resolve} = require('node:path');
const {runInNewContext} = require('node:vm');
const source = readFileSync(resolve(__dirname, '../../view/frontend/web/js/estimator.js'), 'utf8');

function control(value = '') {
    const events = {};
    return {
        value,
        children: [],
        addEventListener(name, listener) {
            (events[name] ||= []).push(listener);
        },
        fire(name, target = this) {
            return Promise.all((events[name] || []).map(fn => fn({target, preventDefault() {}})));
        },
        replaceChildren(...children) {
            this.children = children;
            this.textContent = '';
        },
        append(...children) {
            this.children.push(...children);
        }
    };
}

function fixture() {
    const requests = [];
    const roles = Object.fromEntries([
        'estimate-form', 'country', 'postcode', 'region-options', 'region-text', 'region-select', 'region-code', 'result'
    ].map(name => [name, control()]));
    const form = roles['estimate-form'];
    const result = roles.result;
    const country = roles.country;
    const product = control();
    const quantity = Object.assign(control('1'), {form: product, name: 'qty'});
    const mode = control('product');
    const region = roles['region-select'];
    region.add = option => region.append(option);
    product.elements = {namedItem: name => name === 'qty' ? quantity : control('sample-form-key')};
    form.elements = {namedItem: () => mode};
    const querySelector = selector => roles[selector.split('"')[1]];
    const element = Object.assign(control(), {
        querySelector,
        dataset: {productId: '1', loading: 'Loading', regionsUrl: '/regions', noMethods: 'No services'}
    });
    form.querySelector = querySelector;
    const document = Object.assign(control(), {
        baseURI: 'https://store.example.test/',
        getElementById: () => product,
        querySelectorAll: () => [element],
        createElement: () => control()
    });
    const window = control();
    // Keep cancelled requests deliverable to simulate an out-of-order transport.
    const fetch = (url, {signal}) => new Promise(done => requests.push({
        signal,
        reply: data => done({ok: true, json: async () => data})
    }));
    runInNewContext(source, {
        window, document, fetch, URL, URLSearchParams, AbortController,
        FormData: class extends Array { constructor() { super(); } },
        Option: class { constructor(name, code) { this.code = code; } }
    });
    return {form, country, region, quantity, result, mode, requests, document, window};
}

test('a late response cannot replace a newer selection or render labels as markup', async () => {
    const {form, quantity, document, result, requests} = fixture();
    const slow = form.fire('submit');
    quantity.value = '2';
    await document.fire('input', quantity);
    assert.equal(requests[0].signal.aborted, true);
    const current = form.fire('submit');
    requests[1].reply({success: true, methods: [{title: '<b>Ground</b>', price: '6.00'}]});
    await current;
    requests[0].reply({success: true, methods: [{title: 'Stale', price: '5.50'}]});
    await slow;
    const row = result.children[0].children[0];
    assert.equal(row.children[0].children[0].textContent, '<b>Ground</b>');
    assert.equal(row.children[1].textContent, '6.00');
});

test('a silent quantity change and a combined-cart refresh clear old results', async () => {
    const {form, result, requests, quantity, mode, window} = fixture();
    const pending = form.fire('submit');
    quantity.value = '3';
    requests[0].reply({success: true, methods: [{title: 'Stale', price: '1'}]});
    await pending;
    assert.equal(result.children.length, 0);
    mode.value = 'combined';
    const cart = form.fire('submit');
    requests[1].reply({success: true, methods: []});
    await cart;
    assert.equal(result.textContent, 'No services');
    await window.fire('private-content-loaded');
    assert.equal(result.textContent, '');
});

test('a delayed directory response cannot overwrite a new country', async () => {
    const {country, region, requests} = fixture();
    country.value = 'US';
    const first = country.fire('change');
    country.value = 'CA';
    const second = country.fire('change');
    requests[1].reply({regions: [{name: 'Ontario', code: 'ON'}]});
    await second;
    requests[0].reply({regions: [{name: 'Alaska', code: 'AK'}]});
    await first;
    assert.equal(requests[0].signal.aborted, true);
    assert.deepEqual(region.children.map(entry => entry.code), ['ON']);
});

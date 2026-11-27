const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const {JSDOM, VirtualConsole} = require('jsdom');

const app = path.join(__dirname, '../build/_h5ai');
const read = name => fs.readFileSync(path.join(app, name), 'utf8');
const readConf = name => vm.runInNewContext('(' + read('private/conf/' + name + '.json') + ')');
const requests = [];
const errors = [];
const consoleEvents = new VirtualConsole();
consoleEvents.on('jsdomError', error => errors.push(error));
const setup = {
    setup: {PUBLIC_HREF: '/_h5ai/public/', ROOT_HREF: '/', H5AI_HREF: '/_h5ai/'},
    options: readConf('options'),
    types: readConf('types'),
    theme: {},
    langs: {}
};
const custom = {
    custom: {
        header: {content: '# Header\n\n<span style="color:red">Welcome</span>', type: 'md'},
        footer: {content: '<form><input value="sample"></form><b>Footer</b>', type: 'html'}
    }
};

async function eventually(check) {
    for (let i = 0; i < 50; i++) {
        if (check()) {
            return;
        }
        await new Promise(resolve => setTimeout(resolve, 20));
    }
    throw new Error('The expected UI did not render');
}

async function test() {
    const {window} = new JSDOM(
        '<!doctype html><body id="root" class="index"><div id="fallback"><table data-folder="/" data-managed="1" data-time="0">' +
        '<tr data-time="2345" data-size="40"><td><a data-item href="/welcome.md">welcome.md</a></td></tr>' +
        '</table></div><script data-module="index"></script></body>', {
            url: 'http://localhost/',
            runScripts: 'outside-only',
            pretendToBeVisual: true,
            virtualConsole: consoleEvents,
            beforeParse(win) {
                win.HTMLCanvasElement.prototype.getContext = () => new Proxy({}, {get: () => () => 1});
                win.HTMLCanvasElement.prototype.toDataURL = () => 'data:,';
                win.XMLHttpRequest = class {
                    static DONE = 4;
                    open(method) {
                        this.method = method;
                    }
                    setRequestHeader() {}
                    send(body) {
                        if (this.method === 'GET') {
                            this.status = 200;
                            this.responseText = '# Preview\n\n<span style="color:red">Body</span>';
                            setTimeout(() => this.onload(), 0);
                            return;
                        }
                        const query = JSON.parse(body);
                        requests.push(query);
                        this.readyState = 4;
                        this.responseText = JSON.stringify(query.setup ? setup : query.custom ? custom : {items: []});
                        setTimeout(() => this.onreadystatechange(), 0);
                    }
                };
            }
        });
    try {
        const script = read('public/js/scripts.js');
        assert.doesNotMatch(script, /paypal\.com|Show your support with a donation/i);
        window.eval(script);
        await eventually(() => window.document.querySelector('#content-header h1'));
        const {document} = window;
        assert.equal(document.querySelector('#content-header h1').textContent, 'Header');
        assert.equal(document.querySelector('#content-footer b').textContent, 'Footer');
        assert.equal(document.querySelector('#content-header [style], #content-footer form, #content-footer input'), null);
        assert.equal(requests.some(query => query.items), false, 'the initial listing must use the server-rendered rows');
        const item = document.querySelector('#items a[href="/welcome.md"]');
        assert.ok(item, 'the server-rendered entry should be present in the JS view');
        item.dispatchEvent(new window.MouseEvent('click', {bubbles: true, cancelable: true}));
        await eventually(() => document.querySelector('#pv-content-txt h1'));
        assert.equal(document.querySelector('#pv-content-txt h1').textContent, 'Preview');
        assert.equal(document.querySelector('#pv-content-txt span').getAttribute('style'), null);
        assert.deepEqual(errors, []);
        console.log('The built browser bundle rendered the initial listing and sanitized both content paths.');
    } finally {
        window.close();
    }
}

test().catch(error => {
    console.error(error);
    process.exitCode = 1;
});

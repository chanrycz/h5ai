const lolight = require('lolight');
const {keys, dom} = require('../../util');
const {maxContentSize, setContentHtml} = require('../../util/content-html');
const allsettings = require('../../core/settings');
const preview = require('./preview');

const win = global.window;
const XHR = win.XMLHttpRequest;
const settings = Object.assign({
    enabled: false,
    styles: {}
}, allsettings['preview-txt']);
const preTpl = '<pre id="pv-content-txt"></pre>';
const divTpl = '<div id="pv-content-txt"></div>';

const updateGui = () => {
    const el = dom('#pv-content-txt')[0];
    if (!el) {
        return;
    }

    const container = dom('#pv-container')[0];
    el.style.height = container.offsetHeight + 'px';

    preview.setLabels([
        preview.item.label,
        preview.item.size + ' bytes'
    ]);
};

const requestTextContent = href => {
    return new Promise((resolve, reject) => {
        const xhr = new XHR();
        xhr.open('GET', href, true);
        xhr.timeout = 10000;
        xhr.onload = () => {
            if (xhr.status < 200 || xhr.status >= 300) {
                reject(new Error('Request failed'));
            } else if (xhr.responseText.length > maxContentSize) {
                reject(new Error('Content is too large to preview'));
            } else {
                resolve(xhr.responseText);
            }
        };
        xhr.onprogress = event => {
            if (event.loaded > maxContentSize || (event.lengthComputable && event.total > maxContentSize)) {
                reject(new Error('Content is too large to preview'));
                xhr.abort();
            }
        };
        xhr.onerror = xhr.ontimeout = () => reject(new Error('Request failed'));
        xhr.send();
    });
};

const load = item => {
    if (item.size > maxContentSize) {
        return Promise.resolve(dom(preTpl).text('Content is too large to preview.'));
    }
    return requestTextContent(item.absHref)
        .then(content => {
            const style = settings.styles[item.type];

            if (style === 1) {
                return dom(preTpl).text(content);
            } else if (style === 2) {
                const $preview = dom(divTpl);
                setContentHtml($preview[0], content, true);
                return $preview;
            } else if (style === 3) {
                const $code = dom('<code></code>').text(content);
                win.setTimeout(() => {
                    lolight.el($code[0]);
                }, content.length < 20000 ? 0 : 500);
                return dom(preTpl).app($code);
            }

            return dom(divTpl).text(content);
        })
        .catch(error => dom(preTpl).text(error.message));
};

const init = () => {
    if (settings.enabled) {
        preview.register(keys(settings.styles), load, updateGui);
    }
};

init();

const {each, dom} = require('../util');
const {setContentHtml} = require('../util/content-html');
const server = require('../server');
const event = require('../core/event');
const allsettings = require('../core/settings');


const settings = Object.assign({
    enabled: false
}, allsettings.custom);

const update = (data, key) => {
    const $el = dom(`#content-${key}`);

    if (data && data[key].content) {
        setContentHtml($el[0], data[key].content, data[key].type === 'md');
        $el.show();
    } else {
        $el.hide();
    }
};

const onLocationChanged = item => {
    server.request({action: 'get', custom: item.absHref}).then(response => {
        if (!item.isCurrentFolder()) {
            return;
        }
        const data = response && response.custom;
        each(['header', 'footer'], key => update(data, key));
    });
};

const init = () => {
    if (!settings.enabled) {
        return;
    }

    dom('<div id="content-header"></div>').hide().preTo('#content');
    dom('<div id="content-footer"></div>').hide().appTo('#content');

    event.sub('location.changed', onLocationChanged);
};


init();

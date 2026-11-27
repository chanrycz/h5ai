const doc = global.window.document;
const fallback = doc.querySelector('#fallback table[data-folder]');
const itemFromRow = (row, href, fetched = false) => ({
    href,
    time: Number(row.dataset.time),
    size: row.dataset.size === undefined ? null : Number(row.dataset.size),
    managed: row.dataset.managed === '1',
    fetched
});
const initialItems = fallback
    ? [itemFromRow(fallback, fallback.dataset.folder, true),
        ...Array.from(fallback.querySelectorAll('a[data-item]'), link => itemFromRow(link.closest('tr'), link.getAttribute('href')))]
    : null;

require('../view/viewmode');

require('../ext/autorefresh');
require('../ext/contextmenu');
require('../ext/crumb');
require('../ext/custom');
require('../ext/download');
require('../ext/filter');
require('../ext/google-analytics');
require('../ext/info');
require('../ext/l10n');
require('../ext/piwik-analytics');
require('../ext/preview');
require('../ext/search');
require('../ext/select');
require('../ext/sort');
require('../ext/thumbnails');
require('../ext/title');
require('../ext/tree');

require('../core/location').setLocation(doc.location.href, true, initialItems);

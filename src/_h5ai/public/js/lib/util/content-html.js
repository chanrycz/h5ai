const {marked} = require('marked');
const createDOMPurify = require('dompurify');

const purifier = createDOMPurify(global.window);
const maxContentSize = 512 * 1024;

const setContentHtml = (element, content, markdown) => {
    if (typeof content !== 'string' || content.length > maxContentSize) {
        element.textContent = 'Content is too large to preview.';
        return;
    }
    if (!purifier.isSupported) {
        element.textContent = content;
        return;
    }
    const fragment = purifier.sanitize(markdown ? marked.parse(content) : content, {
        USE_PROFILES: {html: true},
        FORBID_TAGS: ['form', 'input', 'button', 'textarea', 'select', 'style'],
        FORBID_ATTR: ['style', 'srcset'],
        SANITIZE_NAMED_PROPS: true,
        RETURN_DOM_FRAGMENT: true
    });
    element.replaceChildren(fragment);
};

module.exports = {maxContentSize, setContentHtml};

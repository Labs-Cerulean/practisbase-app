const fs = require('fs');
const path = require('path');
const vm = require('vm');

function assert(condition, message) {
    if (!condition) {
        throw new Error(message);
    }
}

function Element(tag) {
    this.tagName = String(tag).toUpperCase();
    this.nodeName = this.tagName;
    this.attributes = {};
    this.children = [];
    this.parentNode = null;
    this.style = {};
    this.disabled = false;
    this.hidden = false;
    this.value = '';
    this.type = '';
    this.id = '';
    this.form = null;
    this.files = null;
    this._text = '';
    this._html = '';
    this._listeners = { true: {}, false: {} };
    elements.push(this);
}

Object.defineProperty(Element.prototype, 'textContent', {
    get() { return this._text; },
    set(value) {
        this._text = String(value);
        this._html = String(value);
    }
});

Object.defineProperty(Element.prototype, 'innerHTML', {
    get() { return this._html; },
    set(value) {
        this._html = String(value);
        this._text = String(value).replace(/<[^>]+>/g, '');
    }
});

Element.prototype.setAttribute = function (name, value) {
    this.attributes[name] = String(value);
    if (name === 'id') this.id = String(value);
    if (name === 'type') this.type = String(value);
};

Element.prototype.getAttribute = function (name) {
    return Object.prototype.hasOwnProperty.call(this.attributes, name) ? this.attributes[name] : null;
};

Element.prototype.removeAttribute = function (name) {
    delete this.attributes[name];
};

Element.prototype.addEventListener = function (type, fn, capture) {
    const cap = capture === true;
    const bag = this._listeners[cap];
    (bag[type] || (bag[type] = [])).push(fn);
};

Element.prototype.appendChild = function (child) {
    child.parentNode = this;
    this.children.push(child);
    return child;
};

Element.prototype.focus = function () {};

function matches(el, selector) {
    const parts = selector.split(',').map((part) => part.trim());
    return parts.some((part) => {
        const attr = part.match(/^([a-z]*)\[([^\]]+)\]$/i);
        if (attr) {
            const tag = attr[1].toUpperCase();
            if (tag && el.tagName !== tag) return false;
            return Object.prototype.hasOwnProperty.call(el.attributes, attr[2]);
        }
        return el.tagName === part.toUpperCase();
    });
}

function walk(el, visit) {
    el.children.forEach((child) => {
        visit(child);
        walk(child, visit);
    });
}

Element.prototype.querySelectorAll = function (selector) {
    const found = [];
    walk(this, (child) => {
        if (matches(child, selector)) found.push(child);
    });
    return found;
};

Element.prototype.querySelector = function (selector) {
    return this.querySelectorAll(selector)[0] || null;
};

const elements = [];

function HTMLFormElement() {}
HTMLFormElement.prototype.submit = function () {
    this._nativeSubmits = (this._nativeSubmits || 0) + 1;
};

function Form() {
    Element.call(this, 'form');
}
Form.prototype = Object.create(HTMLFormElement.prototype);
Object.getOwnPropertyNames(Element.prototype).forEach((key) => {
    if (key === 'constructor') return;
    Object.defineProperty(Form.prototype, key, Object.getOwnPropertyDescriptor(Element.prototype, key));
});

const jar = {};
const document = {
    _listeners: { true: {}, false: {} },
    addEventListener: Element.prototype.addEventListener,
    createElement(tag) {
        return new Element(tag);
    },
    getElementById(id) {
        return elements.find((el) => el.id === id) || null;
    },
    querySelectorAll(selector) {
        return elements.filter((el) => matches(el, selector));
    }
};

Object.defineProperty(document, 'cookie', {
    get() {
        return Object.keys(jar).filter((name) => jar[name] !== '').map((name) => name + '=' + jar[name]).join('; ');
    },
    set(raw) {
        const pair = String(raw).split(';')[0];
        const eq = pair.indexOf('=');
        const name = pair.slice(0, eq).trim();
        const value = pair.slice(eq + 1);
        jar[name] = /max-age=0/i.test(raw) ? '' : value;
    }
});

const window = {
    _listeners: { true: {}, false: {} },
    addEventListener: Element.prototype.addEventListener,
    setTimeout,
    setInterval,
    clearInterval,
    clearTimeout,
    document
};

function runList(target, type, event, capture) {
    const list = ((target._listeners[capture] && target._listeners[capture][type]) || []).slice();
    for (let i = 0; i < list.length; i++) {
        list[i].call(target, event);
        if (event.stopImm) return;
    }
}

function makeEvent(type, target) {
    return {
        type,
        target,
        defaultPrevented: false,
        stopImm: false,
        preventDefault() { this.defaultPrevented = true; },
        stopPropagation() { this.stopped = true; },
        stopImmediatePropagation() { this.stopped = true; this.stopImm = true; }
    };
}

function dispatchSubmit(form, submitter) {
    const event = makeEvent('submit', form);
    event.submitter = submitter || null;
    runList(window, 'submit', event, true);
    if (event.stopped) return event;
    if (typeof form.onsubmit === 'function') {
        const result = form.onsubmit(event);
        if (result === false) event.preventDefault();
    }
    runList(form, 'submit', event, false);
    if (event.stopped) return event;
    runList(window, 'submit', event, false);
    return event;
}

function ownerForm(control) {
    if (control.form) return control.form;
    const id = control.getAttribute('form');
    return id ? document.getElementById(id) : null;
}

function click(button) {
    const event = makeEvent('click', button);
    runList(document, 'click', event, true);
    if (event.defaultPrevented || event.stopped) return event;
    const form = ownerForm(button);
    if (!form) return event;
    return dispatchSubmit(form, button);
}

global.window = window;
global.document = document;
global.HTMLFormElement = HTMLFormElement;

vm.runInThisContext(fs.readFileSync(path.join(__dirname, '../../public/js/submit-guard.js'), 'utf8'));

function field(id, tag) {
    const el = new Element(tag || 'input');
    el.setAttribute('id', id);
    return el;
}

async function main() {
    const form = new Form();
    form.setAttribute('id', 'directorReimbursementForm');
    form.setAttribute('data-max-bytes', '8388608');
    form.setAttribute('data-max-label', '8MB');

    const amount = field('reimbursementAmount');
    amount.form = form;
    form.appendChild(amount);

    const total = field('reimbursementTotal', 'div');
    form.appendChild(total);

    const file = field('reimbursementFile');
    file.files = [];
    file.form = form;
    form.appendChild(file);

    const notice = field('reimbursementClientError', 'div');
    notice.hidden = true;
    form.appendChild(notice);

    const button = field('reimbursementSubmit', 'button');
    button.setAttribute('type', 'submit');
    button.textContent = 'Post reimbursement';
    button.form = form;
    form.appendChild(button);

    const blade = fs.readFileSync(
        path.join(__dirname, '../../resources/views/company/expenses-director-reimbursement.blade.php'),
        'utf8'
    );
    const script = blade.match(/<script>([\s\S]*?)<\/script>/);
    assert(script, 'the reimbursement page has a script');
    assert(!script[1].includes("setAttribute('data-pb-submitting'"), 'the page does not cancel its own post');
    vm.runInThisContext(script[1]);

    file.files = [{ name: 'exact.pdf', size: 8388608 }];
    const exact = click(button);
    assert(exact.type === 'submit' && exact.defaultPrevented === false, 'an 8MB PDF is posted');
    await new Promise((resolve) => setTimeout(resolve, 0));
    assert(button.textContent === 'Posting\u2026', 'the button shows Posting while the request is in flight');
    assert(form.getAttribute('data-pb-submitting') === '1', 'the form is locked for the in-flight post');
    const during = click(button);
    assert(during.type === 'click' && during.defaultPrevented === true, 'a second click does not post again');

    window.pbSubmitGuard.release(form);
    assert(button.textContent === 'Post reimbursement', 'the button is ready after the request finishes');
    assert(button.disabled === false, 'the button can be used again');

    file.files = [{ name: 'over.pdf', size: 8388609 }];
    const over = click(button);
    assert(over.type === 'submit' && over.defaultPrevented === true, 'a PDF over 8MB is not posted');
    assert(notice.textContent === 'The PDF is larger than 8MB.', 'the page says the PDF is over 8MB');
    assert(notice.hidden === false, 'the size error is visible');
    assert(button.textContent === 'Post reimbursement', 'the button leaves Posting when the file is rejected');
    assert(button.disabled === false, 'a rejected file does not disable the button');
    assert(form.getAttribute('data-pb-submitting') === null, 'a rejected file does not lock the form');

    file.files = [{ name: 'sheet.pdf', size: 2728932 }];
    const sheet = click(button);
    assert(sheet.type === 'submit' && sheet.defaultPrevented === false, 'the office sheet PDF is posted');
    assert(notice.textContent === '', 'a file under the cap clears the size error');
    await new Promise((resolve) => setTimeout(resolve, 0));
    assert(button.textContent === 'Posting\u2026', 'the sheet post shows Posting');
    const second = click(button);
    assert(second.type === 'click' && second.defaultPrevented === true, 'a second click does not create another post');

    window.pbSubmitGuard.release(form);
    console.log('reimbursement form ok');
}

main().catch((error) => {
    console.error(error);
    process.exit(1);
});

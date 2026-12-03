(function () {
    'use strict';

    var root = document.querySelector('.rgyw');
    if (!root || !window.rgyWipay || !window.fetch || !window.FormData) {
        return;
    }

    var form = root.querySelector('.rgyw-form');
    var text = window.rgyWipay.text;
    var sections = Array.prototype.slice.call(root.querySelectorAll('.rgyw-section'));
    var links = Array.prototype.slice.call(root.querySelectorAll('.rgyw-nav a'));
    var submit = part('submit');
    var message = part('message');
    var saving = null;
    var hideTimer = 0;

    function part(name) {
        return root.querySelector('[data-rgyw="' + name + '"]');
    }

    function each(selector, callback) {
        Array.prototype.forEach.call(root.querySelectorAll(selector), callback);
    }

    function field(name) {
        return root.querySelector('[data-field="' + name + '"]');
    }

    /* Sections */

    function show(id, focus) {
        var known = sections.some(function (section) { return section.id === id; });
        id = known ? id : 'overview';
        sections.forEach(function (section) { section.hidden = section.id !== id; });
        links.forEach(function (link) {
            if (link.hash === '#' + id) {
                link.setAttribute('aria-current', 'true');
                link.parentNode.scrollTo({ left: link.offsetLeft - 16 });
            } else {
                link.removeAttribute('aria-current');
            }
        });
        if (focus) {
            document.getElementById(id + '-title').focus({ preventScroll: true });
            window.scrollTo(0, 0);
        }
    }

    root.addEventListener('click', function (event) {
        var link = event.target.closest('a[href^="#"]');
        if (!link) {
            return;
        }
        event.preventDefault();
        if (link.hash !== window.location.hash) {
            window.history.pushState(null, '', link.hash);
        }
        show(link.hash.slice(1), !link.closest('.rgyw-nav'));
        if (link.closest('.rgyw-nav')) {
            window.scrollTo(0, 0);
        }
    });

    window.addEventListener('popstate', function () {
        show(window.location.hash.slice(1));
    });

    /* Fields that depend on a choice, and the checkout preview */

    function refresh() {
        each('[data-show-when]', function (element) {
            var rule = element.getAttribute('data-show-when').split('=');
            var chosen = form.querySelector('[name="wipay[' + rule[0] + ']"]:checked');
            element.hidden = !chosen || chosen.value !== rule[1];
        });
        each('[data-preview]', function (element) {
            var source = document.getElementById('rgyw-' + element.getAttribute('data-preview'));
            var holder = document.createElement('template');
            holder.innerHTML = source.value;
            element.textContent = holder.content.textContent;
        });
    }

    /* Saving */

    /* Each field keeps its saved value as its default. */
    function isDirty() {
        return Array.prototype.some.call(form.elements, function (input) {
            if (!input.name || 'hidden' === input.type) {
                return false;
            }
            if ('checkbox' === input.type || 'radio' === input.type) {
                return input.checked !== input.defaultChecked;
            }
            if ('SELECT' === input.tagName) {
                return !input.options[input.selectedIndex] || !input.options[input.selectedIndex].defaultSelected;
            }
            return 'defaultValue' in input && input.value !== input.defaultValue;
        });
    }

    function updateBar() {
        var dirty = isDirty();
        form.classList.toggle('is-dirty', dirty);
        if (dirty) {
            window.clearTimeout(hideTimer);
            form.classList.remove('is-saved');
            if (!form.classList.contains('has-errors')) {
                message.textContent = '';
            }
        }
    }

    function request(action) {
        var data = new FormData(form);
        data.set('action', action);
        return window.fetch(window.rgyWipay.ajaxUrl, { method: 'POST', body: data, credentials: 'same-origin' })
            .then(function (response) {
                return response.json().catch(function () {
                    return response.status >= 500 ? { success: false, data: { message: text.server } } : null;
                });
            }, function () {
                return { success: false, data: { message: text.offline } };
            })
            .then(function (answer) {
                // admin-ajax answers 0 when the sign-in has ended.
                return answer && answer.data ? answer : { success: false, data: { message: text.session } };
            });
    }

    function clearErrors() {
        form.classList.remove('has-errors');
        each('.rgyw-error', function (element) { element.remove(); });
        each('[aria-invalid]', function (element) { element.removeAttribute('aria-invalid'); });
    }

    function showErrors(errors) {
        var first = null;
        Object.keys(errors).forEach(function (name) {
            var holder = field(name);
            if (!holder) {
                return;
            }
            var note = document.createElement('p');
            note.className = 'rgyw-error';
            note.id = 'rgyw-' + name + '-error';
            note.textContent = errors[name];
            holder.appendChild(note);
            var input = holder.querySelector('input, select, textarea');
            input.setAttribute('aria-invalid', 'true');
            var described = (input.getAttribute('aria-describedby') || '').replace(note.id, '').trim();
            input.setAttribute('aria-describedby', (described + ' ' + note.id).trim());
            if (!first || holder.compareDocumentPosition(first) & window.Node.DOCUMENT_POSITION_FOLLOWING) {
                first = holder;
            }
        });
        if (first) {
            form.classList.add('has-errors');
            show(first.closest('.rgyw-section').id);
            each('[data-show-when]', function (element) {
                if (element.contains(first)) {
                    element.hidden = false;
                }
            });
            first.querySelector('input, select, textarea').focus();
        }
    }

    function save() {
        if (saving) {
            return saving;
        }
        clearErrors();
        submit.disabled = true;
        submit.textContent = text.saving;
        var sent = new FormData(form);
        saving = request('rgy_wipay_save').then(function (answer) {
            saving = null;
            submit.disabled = false;
            submit.textContent = text.save;
            message.textContent = answer.data.message;
            if (!answer.success) {
                form.classList.add('has-errors');
                showErrors(answer.data.errors || {});
                return false;
            }
            part('badge').innerHTML = answer.data.badge;
            part('status').innerHTML = answer.data.status;
            part('steps').innerHTML = answer.data.steps;
            // Typed keys are stored now. Empty the boxes so they are not sent
            // again, unless another key was typed while saving.
            Object.keys(answer.data.keys).forEach(function (name) {
                var input = document.getElementById('rgyw-' + name);
                var remove = form.querySelector('[name="wipay[' + name + '_clear]"]');
                if (input.value === sent.get(input.name)) {
                    input.value = '';
                }
                input.placeholder = answer.data.keys[name];
                if (remove && sent.get(remove.name)) {
                    remove.checked = false;
                }
                sent.delete(input.name);
                if (remove) {
                    sent.delete(remove.name);
                }
            });
            remember(sent);
            form.classList.add('is-saved');
            hideTimer = window.setTimeout(function () { form.classList.remove('is-saved'); }, 4000);
            updateBar();
            return true;
        });
        return saving;
    }

    /**
     * Store the saved values in the fields themselves, so Discard (a form
     * reset) goes back to the last save and not to the first page load.
     */
    function remember(data) {
        Array.prototype.forEach.call(form.elements, function (input) {
            var value = data.get(input.name);
            if (!input.name || 'hidden' === input.type) {
                return;
            }
            if ('checkbox' === input.type || 'radio' === input.type) {
                input.defaultChecked = value === input.value;
            } else if ('SELECT' === input.tagName) {
                Array.prototype.forEach.call(input.options, function (option) { option.defaultSelected = option.value === value; });
            } else if ('defaultValue' in input) {
                input.defaultValue = value || '';
            }
        });
    }

    form.addEventListener('submit', function (event) {
        event.preventDefault();
        save();
    });

    form.addEventListener('input', function (event) {
        var holder = event.target.closest('[data-field]');
        var note = holder && holder.querySelector('.rgyw-error');
        if (note) {
            note.remove();
            event.target.removeAttribute('aria-invalid');
        }
        refresh();
        updateBar();
    });

    part('discard').addEventListener('click', function () {
        form.reset();
        clearErrors();
        refresh();
        updateBar();
    });

    window.addEventListener('beforeunload', function (event) {
        if (isDirty()) {
            event.preventDefault();
            event.returnValue = '';
        }
    });

    /* Buttons */

    each('[data-action]', function (button) {
        button.addEventListener('click', function () {
            var action = button.getAttribute('data-action');
            var result = root.querySelector('[data-result="' + action + '"]');
            var test = 'rgy_wipay_test' === action;

            function finish(answer) {
                button.disabled = false;
                result.hidden = false;
                result.textContent = answer.data.message;
                result.classList.toggle('is-ok', test && answer.success);
                result.classList.toggle('is-err', !answer.success);
            }

            button.disabled = true;
            result.hidden = false;
            result.className = test ? 'rgyw-result' : '';
            result.textContent = test ? text.testing : text.rate;

            (test && isDirty() ? save() : Promise.resolve(true)).then(function (ok) {
                if (!ok) {
                    button.disabled = false;
                    result.hidden = true;
                    return;
                }
                request(action).then(finish);
            });
        });
    });

    each('[data-reveal]', function (button) {
        button.addEventListener('click', function () {
            var input = document.getElementById(button.getAttribute('data-reveal'));
            var reveal = 'password' === input.type;
            input.type = reveal ? 'text' : 'password';
            button.textContent = reveal ? text.hide : text.show;
            button.setAttribute('aria-pressed', String(reveal));
        });
    });

    each('[data-copy]', function (button) {
        button.addEventListener('click', function () {
            var input = document.getElementById(button.getAttribute('data-copy'));
            var label = button.textContent;
            input.select();
            if (navigator.clipboard) {
                navigator.clipboard.writeText(input.value).catch(function () {});
            } else {
                document.execCommand('copy');
            }
            button.textContent = text.copied;
            window.setTimeout(function () { button.textContent = label; }, 1500);
        });
    });

    // The browser's Back button can bring back unsaved values.
    window.addEventListener('pageshow', function () {
        refresh();
        updateBar();
    });

    root.classList.add('is-ready');
    refresh();
    show(window.location.hash.slice(1));
}());

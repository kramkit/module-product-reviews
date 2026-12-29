(function () {
    'use strict';

    function highlight(results) {
        var term = results.dataset.term, pattern;

        if (!term) {
            return;
        }
        pattern = new RegExp(term.replace(/[.*+?^{}$()|[\]\\]/g, '\\$&'), 'gi');
        results.querySelectorAll('[data-kr-match]').forEach(function (element) {
            var text = element.textContent, next = 0, match, mark,
                fragment = document.createDocumentFragment();

            while ((match = pattern.exec(text)) !== null) {
                fragment.appendChild(document.createTextNode(text.slice(next, match.index)));
                mark = document.createElement('mark');
                mark.textContent = match[0];
                fragment.appendChild(mark);
                next = pattern.lastIndex;
            }
            if (next) {
                fragment.appendChild(document.createTextNode(text.slice(next)));
                element.replaceChildren(fragment);
            }
        });
    }

    function prepareResults(results, headers) {
        var panel = results.querySelector('.kr-topics'), pending, status;

        highlight(results);
        if (!panel) {
            return;
        }
        status = panel.querySelector('.kr-topic-status');
        panel.addEventListener('toggle', function () {
            if (!panel.open || pending) {
                return;
            }
            pending = true;
            status.textContent = panel.dataset.loading;
            fetch(panel.dataset.topicsUrl, {headers: headers, cache: 'no-store'})
                .then(function (response) {
                    if (!response.ok) {
                        throw new Error();
                    }
                    return response.json();
                })
                .then(function (data) {
                    var entries = new Map(data.topics.map(function (topic) {
                        return [topic.term, topic];
                    }));

                    panel.querySelectorAll('[data-topic]').forEach(function (link) {
                        var item = entries.get(link.dataset.topic);

                        link.hidden = !item;
                        if (item) {
                            link.querySelector('small').textContent = panel.dataset.counts
                                .replace('%1', item.reviews).replace('%2', item.answers);
                        }
                    });
                    status.textContent = entries.size ? '' : panel.dataset.empty;
                })
                .catch(function () {
                    status.textContent = panel.dataset.failed;
                })
                .finally(function () {
                    pending = false;
                });
        });
    }

    function setupQuestionCheck(ask, search, headers) {
        var panel = ask.querySelector('.kr-related'),
            button = panel.querySelector('button'),
            message = panel.querySelector('[role=status]'),
            output = panel.querySelector('#kr-matches'),
            privacy = ask.elements.is_private,
            draft = ask.elements.question,
            active;

        function clear() {
            if (active) {
                active.abort();
                active = null;
            }
            output.replaceChildren();
            message.textContent = '';
            panel.hidden = Boolean(privacy && privacy.checked);
            button.disabled = draft.value.trim().length < 5;
        }

        clear();
        draft.addEventListener('input', clear);
        if (privacy) {
            privacy.addEventListener('change', clear);
        }
        button.addEventListener('click', function () {
            var form = new FormData(), controller = new AbortController();

            if (active || (privacy && privacy.checked) || !draft.reportValidity()) {
                return;
            }
            clear();
            active = controller;
            button.disabled = true;
            message.textContent = panel.dataset.loading;
            form.set('form_key', ask.elements.form_key ? ask.elements.form_key.value : (window.FORM_KEY || ''));
            form.set('product_id', ask.elements.product_id.value);
            form.set('variant', search.elements.variant ? search.elements.variant.value : '0');
            form.set('question', draft.value);
            fetch(panel.dataset.url, {method: 'POST', body: form, headers: headers, signal: controller.signal})
                .then(function (response) {
                    if (!response.ok) {
                        throw new Error();
                    }
                    return response.json();
                })
                .then(function (data) {
                    if (active !== controller || (privacy && privacy.checked)) {
                        return;
                    }
                    message.textContent = data.answers.length ?
                        panel.dataset.found.replace('%1', data.answers.length) : panel.dataset.empty;
                    data.answers.forEach(function (answer, index) {
                        var item = document.createElement('details'),
                            title = document.createElement('summary'),
                            text = document.createElement('p');

                        title.textContent = (answer.sku ? answer.sku + ' · ' : '') + answer.question;
                        text.textContent = answer.answer;
                        item.append(title, text);
                        item.open = index === 0;
                        output.appendChild(item);
                    });
                })
                .catch(function () {
                    if (active === controller) {
                        message.textContent = panel.dataset.error;
                    }
                })
                .finally(function () {
                    if (active === controller) {
                        active = null;
                        button.disabled = false;
                    }
                });
        });
        return clear;
    }

    function init(root) {
        var search = root.querySelector('.kr-search'),
            searchMessage = root.querySelector('.kr-feedback'),
            ask = root.querySelector('.kr-ask form'),
            measure = !navigator.globalPrivacyControl && navigator.doNotTrack !== '1' && root.dataset.measure,
            request, clearQuestionCheck, receipt,
            headers = {'X-Requested-With': 'XMLHttpRequest'};

        if (!window.fetch || !window.AbortController || !window.URLSearchParams) {
            return;
        }

        // A previously cached product page can still have the original search form.
        if (!search.id) {
            search.id = 'kr-search-form';
        }
        prepareResults(root.querySelector('#kr-results'), headers);

        function record(event) {
            if (measure && receipt) {
                fetch(measure, {
                    method: 'POST',
                    headers: headers,
                    mode: 'same-origin',
                    credentials: 'omit',
                    referrerPolicy: 'no-referrer',
                    body: new URLSearchParams({receipt: receipt, event: event})
                }).catch(function () {
                    // A measurement failure must never interfere with shopping.
                });
            }
        }

        function showResults(url, intent) {
            var results = root.querySelector('#kr-results'),
                controller = new AbortController(),
                requestHeaders = measure && intent ? Object.assign({'X-Discussion-Action': intent}, headers) : headers;

            if (request) {
                request.abort();
            }
            request = controller;
            results.setAttribute('aria-busy', 'true');
            searchMessage.textContent = root.dataset.searching;
            fetch(url, {headers: requestHeaders, signal: controller.signal})
                .then(function (response) {
                    if (!response.ok) {
                        throw new Error();
                    }
                    return response.text();
                })
                .then(function (html) {
                    var page = new DOMParser().parseFromString(html, 'text/html'),
                        updated = page.querySelector('#kr-results');

                    if (!updated) {
                        throw new Error();
                    }
                    if (request === controller) {
                        search.elements.term.value = updated.dataset.term;
                        results.replaceWith(updated);
                        prepareResults(updated, headers);
                        receipt = updated.dataset.receipt;
                        record('shown');
                        if (ask) {
                            clearQuestionCheck();
                            ask.querySelector('.kr-suggestions').hidden = true;
                        }
                        searchMessage.textContent = '';
                        updated.focus();
                    }
                })
                .catch(function () {
                    if (request === controller) {
                        results.removeAttribute('aria-busy');
                        searchMessage.textContent = root.dataset.searchError;
                    }
                });
        }

        search.addEventListener('submit', function (event) {
            var url = new URL(search.action);

            event.preventDefault();
            url.search = new URLSearchParams(new FormData(search)).toString();
            showResults(url, 'search');
        });

        root.addEventListener('click', function (event) {
            var link = event.target.closest('#kr-results a');

            if (link && new URL(link.href).pathname === new URL(search.action).pathname && !event.ctrlKey && !event.metaKey && !event.shiftKey && !event.altKey && !event.button) {
                event.preventDefault();
                showResults(link.href, link.hasAttribute('data-topic') ? 'topic' : '');
            }
        });

        if (ask) {
            ask.closest('.kr-ask').addEventListener('toggle', function () {
                if (this.open && receipt) {
                    record('opened');
                    receipt = null;
                }
            });
            clearQuestionCheck = ask.querySelector('.kr-related') ?
                setupQuestionCheck(ask, search, headers) : function () {};
            ask.elements.question.addEventListener('input', function () {
                var box = ask.querySelector('.kr-suggestions'),
                    list = box.querySelector('ul'),
                    terms = this.value.toLocaleLowerCase().match(/[\p{L}\p{N}]{3,}/gu) || [];

                list.replaceChildren();
                root.querySelectorAll('.kr-answer').forEach(function (answer) {
                    var title = answer.querySelector('summary').textContent,
                        words = title.toLocaleLowerCase().match(/[\p{L}\p{N}]{3,}/gu) || [],
                        item,
                        link;

                    if (terms.some(function (term) { return words.includes(term); })) {
                        item = document.createElement('li');
                        link = document.createElement('a');
                        link.href = '#' + answer.id;
                        link.textContent = title;
                        link.addEventListener('click', function () { answer.open = true; });
                        item.appendChild(link);
                        list.appendChild(item);
                    }
                });
                box.hidden = !list.childElementCount;
            });
            ask.addEventListener('submit', function (event) {
                var button = ask.querySelector('button[type=submit]'),
                    message = ask.querySelector('.kr-feedback');

                event.preventDefault();
                if (button.disabled) {
                    return;
                }
                clearQuestionCheck();
                button.disabled = true;
                message.textContent = root.dataset.sending;
                fetch(ask.action, {method: 'POST', headers: headers, body: new FormData(ask)})
                    .then(function (response) {
                        return response.json();
                    })
                    .then(function (result) {
                        if (result.success) {
                            ask.reset();
                            clearQuestionCheck();
                            ask.querySelector('.kr-suggestions').hidden = true;
                        }
                        message.textContent = result.message;
                    })
                    .catch(function () {
                        message.textContent = root.dataset.sendError;
                    })
                    .finally(function () {
                        button.disabled = false;
                    });
            });
        }
    }

    function start() {
        document.querySelectorAll('[data-kr-discussion]').forEach(init);
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', start);
    } else {
        start();
    }
}());

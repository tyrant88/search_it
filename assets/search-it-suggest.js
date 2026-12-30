/**
 * <search-it-suggest>: suggestions for a search field of Search it.
 *
 *   <search-it-suggest mode="keywords" max="10" autosubmit>
 *       <input type="search" name="search">
 *   </search-it-suggest>
 *
 * Attributes, all optional:
 *   mode        keywords (default), highlightedtext or articlename
 *   max         highest number of suggestions (default 10)
 *   min-chars   suggestions start with this many characters (default 2)
 *   clang       id of the language, without it the default language of the website
 *   autosubmit  submits the form when a suggestion is chosen
 *   source      URL of the API, only needed when this file is not loaded from the addon's assets folder
 *
 * Choosing a suggestion fires the event "search-it-suggest:select" with detail.value.
 */
(function () {
    'use strict';

    if (!window.customElements || customElements.get('search-it-suggest')) {
        return;
    }

    // the website's root, taken from this file's own address so that it works in a subfolder too
    var root = '/';
    var script = document.currentScript;
    if (script && script.src) {
        var pos = script.src.indexOf('/assets/addons/search_it/');
        if (pos > -1) {
            root = script.src.substring(0, pos + 1);
        }
    }

    var MODES = ['keywords', 'highlightedtext', 'articlename'];
    var counter = 0;

    class SearchItSuggest extends HTMLElement {
        connectedCallback() {
            if (this.input) {
                return;
            }
            if (!this.querySelector('input')) {
                // loaded in the head without defer: the children are not parsed yet
                if ('loading' === document.readyState) {
                    document.addEventListener('DOMContentLoaded', () => this.connectedCallback(), {once: true});
                }
                return;
            }

            this.input = this.querySelector('input');
            this.items = [];
            this.active = -1;
            this.cache = new Map();
            this.timer = null;
            this.request = null;

            this.list = document.createElement('ul');
            this.list.className = 'search-it-suggest__list';
            this.list.id = 'search-it-suggest-' + (++counter);
            this.list.setAttribute('role', 'listbox');
            this.list.hidden = true;
            this.appendChild(this.list);

            this.input.setAttribute('autocomplete', 'off');
            this.input.setAttribute('role', 'combobox');
            this.input.setAttribute('aria-autocomplete', 'list');
            this.input.setAttribute('aria-expanded', 'false');
            this.input.setAttribute('aria-controls', this.list.id);

            this.input.addEventListener('input', () => this.schedule());
            this.input.addEventListener('keydown', (e) => this.onKeydown(e));
            this.input.addEventListener('blur', () => this.close());
            // keeps the focus in the field, otherwise the list would close before the click arrives
            this.list.addEventListener('mousedown', (e) => e.preventDefault());
            this.list.addEventListener('click', (e) => {
                var option = e.target.closest('[role=option]');
                if (option) {
                    this.choose(Number(option.dataset.index));
                }
            });
        }

        get mode() {
            var mode = this.getAttribute('mode');
            return MODES.indexOf(mode) > -1 ? mode : 'keywords';
        }

        number(name, fallback) {
            var value = parseInt(this.getAttribute(name), 10);
            return value > 0 ? value : fallback;
        }

        /** The text suggestions are asked for: in keyword mode the word being typed, else the whole input. */
        term() {
            var value = this.input.value;
            if ('keywords' === this.mode) {
                return value.split(/\s+/).pop();
            }
            return value.trim();
        }

        schedule() {
            clearTimeout(this.timer);
            this.timer = setTimeout(() => this.load(), 150);
        }

        load() {
            var term = this.term();
            if (this.request) {
                this.request.abort();
                this.request = null;
            }
            if (term.length < this.number('min-chars', 2)) {
                this.close();
                return;
            }

            var url = (this.getAttribute('source') || root + 'index.php?rex-api-call=search_it_autocomplete')
                + '&format=json&mode=' + this.mode
                + '&max=' + this.number('max', 10)
                + (this.hasAttribute('clang') ? '&clang=' + encodeURIComponent(this.getAttribute('clang')) : '')
                + '&q=' + encodeURIComponent(term);

            if (this.cache.has(url)) {
                this.show(this.cache.get(url), term);
                return;
            }

            this.request = new AbortController();
            fetch(url, {signal: this.request.signal, headers: {Accept: 'application/json'}})
                .then((response) => response.json())
                .then((items) => {
                    items = Array.isArray(items) ? items.map(String) : [];
                    this.cache.set(url, items);
                    if (term === this.term()) {
                        this.show(items, term);
                    }
                })
                .catch(() => {});
        }

        show(items, term) {
            this.items = items;
            this.active = -1;
            this.list.textContent = '';
            this.input.removeAttribute('aria-activedescendant');

            if (!items.length || document.activeElement !== this.input) {
                this.close();
                return;
            }

            items.forEach((item, index) => {
                var option = document.createElement('li');
                option.id = this.list.id + '-' + index;
                option.className = 'search-it-suggest__option';
                option.dataset.index = String(index);
                option.setAttribute('role', 'option');
                option.setAttribute('aria-selected', 'false');
                this.mark(option, item, term);
                this.list.appendChild(option);
            });

            this.list.hidden = false;
            this.input.setAttribute('aria-expanded', 'true');
        }

        /** Writes the suggestion as text and wraps the typed part in <mark>. */
        mark(option, text, term) {
            var lower = text.toLowerCase();
            var needle = term.toLowerCase();
            var from = 0;
            var pos;
            while (needle && (pos = lower.indexOf(needle, from)) > -1) {
                option.appendChild(document.createTextNode(text.substring(from, pos)));
                var mark = document.createElement('mark');
                mark.textContent = text.substring(pos, pos + needle.length);
                option.appendChild(mark);
                from = pos + needle.length;
            }
            option.appendChild(document.createTextNode(text.substring(from)));
        }

        close() {
            if (!this.list) {
                return;
            }
            clearTimeout(this.timer);
            this.list.hidden = true;
            this.active = -1;
            this.input.setAttribute('aria-expanded', 'false');
            this.input.removeAttribute('aria-activedescendant');
        }

        activate(index) {
            var options = this.list.children;
            if (!options.length) {
                return;
            }
            if (this.active > -1 && options[this.active]) {
                options[this.active].setAttribute('aria-selected', 'false');
            }
            this.active = (index + options.length) % options.length;
            options[this.active].setAttribute('aria-selected', 'true');
            options[this.active].scrollIntoView({block: 'nearest'});
            this.input.setAttribute('aria-activedescendant', options[this.active].id);
        }

        onKeydown(e) {
            if (this.list.hidden) {
                if ('ArrowDown' === e.key && this.items.length && this.term().length >= this.number('min-chars', 2)) {
                    e.preventDefault();
                    this.show(this.items, this.term());
                }
                return;
            }

            switch (e.key) {
                case 'ArrowDown':
                    e.preventDefault();
                    this.activate(this.active + 1);
                    break;
                case 'ArrowUp':
                    e.preventDefault();
                    this.activate(this.active < 0 ? -1 : this.active - 1);
                    break;
                case 'Enter':
                    // without a chosen suggestion Enter submits the form as usual
                    if (this.active > -1) {
                        e.preventDefault();
                        this.choose(this.active);
                    }
                    break;
                case 'Escape':
                    e.preventDefault();
                    this.close();
                    break;
            }
        }

        choose(index) {
            var value = this.items[index];
            if (undefined === value) {
                return;
            }

            if ('keywords' === this.mode) {
                // only the word being typed is replaced
                this.input.value = this.input.value.replace(/\S*$/, '') + value;
            } else {
                this.input.value = value;
            }
            this.close();

            var proceed = this.dispatchEvent(new CustomEvent('search-it-suggest:select', {
                bubbles: true,
                cancelable: true,
                detail: {value: value},
            }));

            if (proceed && this.hasAttribute('autosubmit') && this.input.form) {
                if (this.input.form.requestSubmit) {
                    this.input.form.requestSubmit();
                } else {
                    this.input.form.submit();
                }
            }
        }
    }

    customElements.define('search-it-suggest', SearchItSuggest);
})();

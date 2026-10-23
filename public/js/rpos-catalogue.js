/*
 * The catalogue screens' behaviour (modules/taxes, modules/item_kits, modules/attributes), ported from the inline
 * scripts of RadOSPOS views/taxes/*, views/item_kits/form.php and views/attributes/form.php (jQuery there, plain
 * ES2015 here: the Windows 7 cashier PCs run Chrome 109). HTMX does the requests; the server checks everything again.
 * - Taxes: the tabs (the open one kept in the address's #fragment); the repeating rows' + (a copy of the row after
 *   it, emptied, id -1, "Tax Code n") and − (always shown, as RadOSPOS: its hide_show_remove counted every input
 *   whose name holds "tax_code" / "jurisdiction" / "tax_category", at least two per row; the last row is kept).
 * - Item kits: "Add Item" and "Kit Item" suggestions (typed, 300 ms debounce, arrows + Enter or a click), a chosen item
 *   added as a row (sequence 0, quantity 1) or, when already there, its quantity + 1; the trash removes a row.
 * - Attributes: the type list as OSPOS limits it, the fields each type shows, dropdown values (+ / trash), and the
 *   "Attribute Visibility" picker in the dialog.
 */
(function () {
    'use strict';
    if (window.rposCatalogue) {
        return;
    }
    window.rposCatalogue = true;

    var $ = function (selector, root) { return (root || document).querySelector(selector); };
    var $$ = function (selector, root) { return Array.prototype.slice.call((root || document).querySelectorAll(selector)); };

    // ------------------------------------------------------------ tabs (Bootstrap's data-toggle="tab")
    function showTab(link, remember) {
        var tabs = link.closest('[data-rpos-cat-tabs]');
        var id = (link.getAttribute('href') || '').replace(/^#/, '');
        var pane = id ? document.getElementById(id) : null;
        if (!tabs || !pane) {
            return;
        }
        $$('li', tabs).forEach(function (li) {
            var a = $('a[data-toggle="tab"]', li);
            var on = a === link;
            li.classList.toggle('active', on);
            if (a) {
                a.setAttribute('aria-selected', on ? 'true' : 'false');
            }
        });
        $$(':scope > .tab-pane', pane.parentNode).forEach(function (p) {
            var on = p === pane;
            p.classList.toggle('active', on);
            p.classList.toggle('in', on);
        });
        if (remember && window.history && history.replaceState) {
            history.replaceState(null, '', '#' + id);
        }
        // the sticky header of a list in a pane that was hidden measures itself again
        window.dispatchEvent(new Event('resize'));
    }

    document.addEventListener('click', function (e) {
        var link = e.target.closest && e.target.closest('[data-rpos-cat-tabs] a[data-toggle="tab"]');
        if (link) {
            e.preventDefault();
            showTab(link, true);
        }
    });

    function openTabFromAddress() {
        var hash = (location.hash || '').replace(/^#/, '');
        if (!hash) {
            return;
        }
        var link = $('[data-rpos-cat-tabs] a[href="#' + hash.replace(/[^a-z0-9_-]/gi, '') + '"]');
        if (link) {
            showTab(link, false);
        }
    }

    // ------------------------------------------------------------ repeating rows (+ / −)
    function showRemove(rows) {
        $$('[data-rpos-cat-remove]', rows).forEach(function (btn) {
            btn.style.display = '';
        });
    }

    document.addEventListener('click', function (e) {
        var add = e.target.closest && e.target.closest('[data-rpos-cat-add]');
        var remove = e.target.closest && e.target.closest('[data-rpos-cat-remove]');
        if (!add && !remove) {
            return;
        }
        var rows = (add || remove).closest('[data-rpos-cat-rows]');
        var row = (add || remove).closest('[data-rpos-cat-row]');
        if (!rows || !row) {
            return;
        }
        e.preventDefault();
        if (remove) {
            if ($$('[data-rpos-cat-row]', rows).length > 1) {
                row.remove();
            }
            showRemove(rows);
            return;
        }
        var base = rows.getAttribute('data-rpos-cat-rows');
        rows.rposCount = (rows.rposCount || $$('[data-rpos-cat-row]', rows).length) + 1;
        var copy = row.cloneNode(true);
        copy.classList.remove('has-error');
        $$('input[type="text"]', copy).forEach(function (input, i) {
            input.value = '';
            input.disabled = false;
            if (i === 0) {
                input.id = (base === 'tax_jurisdiction' ? 'jurisdiction_name' : base) + '_' + rows.rposCount;
            } else {
                input.removeAttribute('id');
            }
        });
        $$('input[type="hidden"]', copy).forEach(function (input) {
            input.value = '-1';
        });
        var label = $('label', copy);
        if (label) {
            var first = $('input[type="text"]', copy);
            label.textContent = rows.getAttribute('data-rpos-cat-label') + ' ' + rows.rposCount;
            label.setAttribute('for', first ? first.id : '');
        }
        row.parentNode.insertBefore(copy, row.nextSibling);
        showRemove(rows);
        var focus = $('input[type="text"]', copy);
        if (focus) {
            focus.focus();
        }
    });

    function initRows(root) {
        $$('[data-rpos-cat-rows]', root).forEach(function (rows) {
            rows.rposCount = $$('[data-rpos-cat-row]', rows).length;
            showRemove(rows);
        });
        if (root.matches && root.matches('[data-rpos-cat-rows]')) {
            root.rposCount = $$('[data-rpos-cat-row]', root).length;
            showRemove(root);
        }
    }

    // a save answers with the rows and the error list (out of band): lay them out again
    document.body && document.body.addEventListener('htmx:oobAfterSwap', function (e) {
        var el = e.target;
        if (el && el.hasAttribute && el.hasAttribute('data-rpos-cat-rows')) {
            initRows(el);
        }
        if (el && el.classList && el.classList.contains('error_message_box') && el.children.length) {
            el.scrollIntoView({ block: 'center', behavior: 'smooth' });
        }
    });

    // ------------------------------------------------------------ item kits: suggestions (jQuery UI autocomplete)
    function suggestBox(input) {
        return document.getElementById(input.getAttribute('aria-controls') || '');
    }
    function suggestOptions(box) {
        return box ? $$('.ui-menu-item', box) : [];
    }
    function closeSuggest(input) {
        var box = suggestBox(input);
        if (box) {
            box.innerHTML = '';
            box.rposIndex = -1;
        }
        input.setAttribute('aria-expanded', 'false');
        input.removeAttribute('aria-activedescendant');
    }
    function kitItemField(input) {
        var form = input.closest('form');
        return form ? form.querySelector('input[name="kit_item_id"]') : null;
    }
    function highlightSuggest(input, index) {
        var box = suggestBox(input);
        var list = suggestOptions(box);
        if (!list.length) {
            return;
        }
        index = (index + list.length) % list.length;
        list.forEach(function (option, i) {
            option.setAttribute('aria-selected', i === index ? 'true' : 'false');
        });
        box.rposIndex = index;
        input.setAttribute('aria-activedescendant', list[index].id);
        list[index].scrollIntoView({ block: 'nearest' });
        if (input.getAttribute('data-rpos-kit-suggest') === 'kit_item') {
            // Item_kits form: "focus: fill_value", the highlighted kit item fills the field at once
            input.value = list[index].getAttribute('data-label');
            var hidden = kitItemField(input);
            if (hidden) {
                hidden.value = list[index].getAttribute('data-value');
            }
        }
    }
    function chooseSuggest(input, option) {
        var value = option.getAttribute('data-value');
        var label = option.getAttribute('data-label');
        if (input.getAttribute('data-rpos-kit-suggest') === 'kit_item') {
            input.value = label;
            var hidden = kitItemField(input);
            if (hidden) {
                hidden.value = value;
            }
        } else {
            addKitItem(input.closest('form'), value, label);
            input.value = '';
        }
        closeSuggest(input);
        input.focus();
    }

    // a chosen item: a new row (sequence 0, quantity 1), or one more of an item the kit already has (what OSPOS's
    // script meant to do: it looked for the row under an id no row had, and added a second row that overwrote the first)
    function addKitItem(form, id, label) {
        var table = form ? form.querySelector('[data-rpos-kit-items]') : null;
        if (!table || !/^[0-9]+$/.test(id)) {
            return;
        }
        var quantity = table.querySelector('#item_qty_' + id);
        if (quantity) {
            quantity.value = String((parseFloat(quantity.value) || 0) + 1);
            return;
        }
        var row = document.createElement('tr');
        row.setAttribute('data-rpos-kit-item', id);
        var remove = document.createElement('a');
        remove.href = '#';
        remove.setAttribute('data-rpos-kit-remove', '');
        remove.setAttribute('aria-label', table.getAttribute('data-delete-label') || '');
        remove.innerHTML = '<span class="glyphicon glyphicon-trash"></span>';
        var cell = function (child) {
            var td = document.createElement('td');
            if (typeof child === 'string') {
                td.textContent = child;
            } else {
                td.appendChild(child);
            }
            row.appendChild(td);
        };
        var field = function (kind, value, label_attr, mode) {
            var input = document.createElement('input');
            input.className = 'quantity tw-input tw-input-sm';
            input.id = 'item_' + kind + '_' + id;
            input.name = 'item_kit_' + kind + '[' + id + ']';
            input.value = value;
            input.setAttribute('inputmode', mode);
            input.setAttribute('aria-label', table.getAttribute(label_attr) || '');
            return input;
        };
        cell(remove);
        cell(field('seq', '0', 'data-sequence-label', 'numeric'));
        cell(label);
        cell(field('qty', '1', 'data-quantity-label', 'decimal'));
        table.tBodies[0].appendChild(row);
    }

    document.addEventListener('htmx:afterSwap', function (e) {
        var box = e.detail && e.detail.target;
        if (!box || !box.classList || !box.classList.contains('rpos-kit-suggest')) {
            return;
        }
        var input = document.getElementById(box.getAttribute('data-for'));
        if (!input) {
            return;
        }
        box.rposIndex = -1;
        input.setAttribute('aria-expanded', suggestOptions(box).length ? 'true' : 'false');
        if (input.value.trim() === '' || document.activeElement !== input) {
            closeSuggest(input);
        }
    });

    // before the dialog's own keys (Enter saves, Esc closes): the open suggestions take them
    document.addEventListener('keydown', function (e) {
        var input = e.target;
        if (!input || !input.hasAttribute || !input.hasAttribute('data-rpos-kit-suggest')) {
            return;
        }
        var box = suggestBox(input);
        var list = suggestOptions(box);
        if (!list.length) {
            return;
        }
        if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
            e.preventDefault();
            e.stopPropagation();
            highlightSuggest(input, (box.rposIndex === undefined || box.rposIndex < 0) ? (e.key === 'ArrowDown' ? 0 : -1) : box.rposIndex + (e.key === 'ArrowDown' ? 1 : -1));
        } else if (e.key === 'Enter') {
            e.preventDefault();
            e.stopPropagation();
            chooseSuggest(input, list[box.rposIndex >= 0 ? box.rposIndex : 0]);
        } else if (e.key === 'Escape') {
            e.preventDefault();
            e.stopPropagation();
            closeSuggest(input);
        }
    }, true);

    // a click (or tap) on a suggestion; mousedown keeps the field's focus
    document.addEventListener('mousedown', function (e) {
        var option = e.target.closest && e.target.closest('.rpos-kit-suggest .ui-menu-item');
        if (option) {
            e.preventDefault();
        }
    });
    document.addEventListener('click', function (e) {
        var option = e.target.closest && e.target.closest('.rpos-kit-suggest .ui-menu-item');
        if (option) {
            var box = option.closest('.rpos-kit-suggest');
            var input = box ? document.getElementById(box.getAttribute('data-for')) : null;
            if (input) {
                chooseSuggest(input, option);
            }
            return;
        }
        $$('.rpos-kit-suggest').forEach(function (box) {
            var input = document.getElementById(box.getAttribute('data-for'));
            if (input && e.target !== input && box.children.length) {
                closeSuggest(input);
            }
        });
        var remove = e.target.closest && e.target.closest('[data-rpos-kit-remove]');
        if (remove) {
            e.preventDefault();
            var row = remove.closest('tr');
            if (row) {
                row.remove();
            }
        }
    });

    // Item_kits form: clearing "Kit Item" clears the kit item
    document.addEventListener('input', function (e) {
        var input = e.target;
        if (input && input.getAttribute && input.getAttribute('data-rpos-kit-suggest') === 'kit_item' && input.value === '') {
            var hidden = kitItemField(input);
            if (hidden) {
                hidden.value = '';
            }
        }
    });

    // ------------------------------------------------------------ attributes: the definition form
    function attributeForm(el) {
        return el && el.closest ? el.closest('[data-rpos-attribute-form]') : null;
    }
    function attributeRow(wrap, name) {
        return wrap.querySelector('[data-rpos-attribute-row="' + name + '"]');
    }
    // show_hide_fields: the values for DROPDOWN (1), the unit for DECIMAL (2), the visibility unless GROUP (0)
    function showTypeFields(wrap) {
        var select = wrap.querySelector('#definition_type');
        if (!select) {
            return;
        }
        var type = select.value;
        var toggle = function (name, hide) {
            var row = attributeRow(wrap, name);
            if (row) {
                row.classList.toggle('hidden', hide);
            }
        };
        toggle('values', type !== '1');
        toggle('list', type !== '1');
        toggle('unit', type !== '2');
        if (wrap.getAttribute('data-category') !== '1') {
            toggle('flags', type === '0');
        }
    }
    function attributeError(wrap, message) {
        var box = wrap.querySelector('#error_message_box');
        if (!box) {
            return;
        }
        box.innerHTML = '';
        if (message) {
            var li = document.createElement('li');
            var label = document.createElement('label');
            label.className = 'has-error';
            label.textContent = message;
            li.appendChild(label);
            box.appendChild(li);
            box.hidden = false;
            box.setAttribute('role', 'alert');
        } else {
            box.hidden = true;
        }
        var row = attributeRow(wrap, 'values');
        if (row) {
            row.classList.toggle('has-error', !!message);
        }
    }
    function valuesList(wrap) {
        return wrap.querySelector('#definition_list_group');
    }
    function addAttributeValue(wrap) {
        var input = wrap.querySelector('[data-rpos-attribute-value]');
        if (!input) {
            return;
        }
        var value = input.value;
        if (/[|_]/.test(value)) {
            attributeError(wrap, wrap.getAttribute('data-invalid-chars'));
            return;
        }
        attributeError(wrap, '');
        if (!value) {
            return;
        }
        var list = valuesList(wrap);
        if (wrap.getAttribute('data-new') === '1') {
            var known = $$('input[name="definition_values[]"]', list).some(function (h) { return h.value.toLowerCase() === value.toLowerCase(); });
            if (!known) {
                var li = document.createElement('li');
                li.className = 'tw-listgroup-item';
                li.appendChild(document.createTextNode(value));
                var hidden = document.createElement('input');
                hidden.type = 'hidden';
                hidden.name = 'definition_values[]';
                hidden.value = value;
                li.appendChild(hidden);
                var trash = document.createElement('a');
                trash.href = '#';
                trash.setAttribute('role', 'button');
                trash.setAttribute('data-rpos-attribute-remove', '');
                trash.setAttribute('data-value', value);
                trash.setAttribute('aria-label', wrap.getAttribute('data-delete-label') || '');
                trash.innerHTML = '<span class="glyphicon glyphicon-trash tw-float-right"></span>';
                li.appendChild(trash);
                list.appendChild(li);
            }
        } else if (window.htmx) {
            htmx.ajax('POST', wrap.getAttribute('data-add-url'), {
                source: list, target: '#definition_list_group', swap: 'outerHTML',
                values: { definition_id: wrap.getAttribute('data-definition-id'), attribute_value: value }
            });
        }
        input.value = '';
        input.focus();
    }

    document.addEventListener('change', function (e) {
        var wrap = attributeForm(e.target);
        if (wrap && e.target.id === 'definition_type') {
            showTypeFields(wrap);
        }
    });

    document.addEventListener('click', function (e) {
        var wrap = attributeForm(e.target);
        if (!wrap) {
            return;
        }
        if (e.target.closest('[data-rpos-attribute-add]')) {
            e.preventDefault();
            addAttributeValue(wrap);
            return;
        }
        var trash = e.target.closest('[data-rpos-attribute-remove]');
        if (trash) {
            e.preventDefault();
            if (wrap.getAttribute('data-new') === '1') {
                trash.closest('li').remove();
            } else if (window.htmx) {
                htmx.ajax('POST', wrap.getAttribute('data-remove-url'), {
                    source: valuesList(wrap), target: '#definition_list_group', swap: 'outerHTML',
                    values: { definition_id: wrap.getAttribute('data-definition-id'), attribute_value: trash.getAttribute('data-value') }
                });
            }
        }
    });

    // Enter in "Attribute Values" adds the value (OSPOS: keypress 13), before the dialog's own Enter (Submit)
    document.addEventListener('keydown', function (e) {
        var t = e.target;
        if (e.key !== 'Enter' && e.key !== ' ') {
            return;
        }
        if (t && t.matches && (t.matches('[data-rpos-attribute-value]') && e.key === 'Enter' || t.matches('[data-rpos-attribute-add]'))) {
            var wrap = attributeForm(t);
            if (wrap) {
                e.preventDefault();
                e.stopPropagation();
                addAttributeValue(wrap);
            }
        }
    }, true);

    // a saved dropdown's list came back: say what was refused
    document.addEventListener('htmx:afterSwap', function (e) {
        var wrap = attributeForm(e.detail && e.detail.target);
        var list = wrap ? valuesList(wrap) : null;
        if (list) {
            attributeError(wrap, list.getAttribute('data-error') || '');
        }
    });

    // "Attribute Visibility": the shared "[Select]" multi-select, opened and labelled here inside the dialog
    function multiselectLabel(widget) {
        var chosen = [];
        $$('input[type="checkbox"]', widget).forEach(function (box) {
            var item = box.closest('li');
            if (item) {
                item.classList.toggle('selected', box.checked);
            }
            if (box.checked) {
                chosen.push(box.parentElement.textContent.trim());
            }
        });
        var label = chosen.length === 0 ? widget.getAttribute('data-none') : (chosen.length === 1 ? chosen[0] : widget.getAttribute('data-count').replace('{0}', chosen.length));
        var text = widget.querySelector('.filter-option-inner-inner');
        var button = widget.querySelector('.dropdown-toggle');
        if (text) {
            text.textContent = label;
        }
        if (button) {
            button.title = label;
            button.classList.toggle('bs-placeholder', chosen.length === 0);
        }
    }
    function closeDialogMenus(except) {
        $$('#rpos-dialog [data-rpos-multiselect].open').forEach(function (widget) {
            if (widget !== except) {
                widget.classList.remove('open');
                var toggle = widget.querySelector('[data-toggle="dropdown"]');
                if (toggle) {
                    toggle.setAttribute('aria-expanded', 'false');
                }
            }
        });
    }
    document.addEventListener('click', function (e) {
        var toggle = e.target.closest && e.target.closest('#rpos-dialog [data-rpos-multiselect] [data-toggle="dropdown"]');
        if (toggle) {
            e.preventDefault();
            var widget = toggle.closest('[data-rpos-multiselect]');
            var open = !widget.classList.contains('open');
            closeDialogMenus(widget);
            widget.classList.toggle('open', open);
            toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
            return;
        }
        if (!(e.target.closest && e.target.closest('#rpos-dialog [data-rpos-multiselect] .dropdown-menu'))) {
            closeDialogMenus(null);
        }
    });
    document.addEventListener('change', function (e) {
        var widget = e.target.closest && e.target.closest('#rpos-dialog [data-rpos-multiselect]');
        if (widget) {
            multiselectLabel(widget);
        }
    });
    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape' && $('#rpos-dialog [data-rpos-multiselect].open')) {
            e.preventDefault();
            e.stopPropagation();
            closeDialogMenus(null);
        }
    }, true);

    window.addEventListener('hashchange', openTabFromAddress);

    function start() {
        openTabFromAddress();
        initRows(document);
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', start);
    } else {
        start();
    }
})();

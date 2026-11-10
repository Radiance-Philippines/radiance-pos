/*
 * The catalogue screens' behaviour (modules/taxes, modules/item_kits, modules/attributes), plain ES2015 (the Windows 7
 * cashier PCs run Chrome 109). HTMX does the requests; the server checks everything again.
 * - Taxes: the tabs (the open one kept in the address's #fragment); the repeating rows' + (a copy of the row after
 *   it, emptied, id -1, "Tax Code n") and − (always shown; the last row is kept).
 * - Item kits: "Add Item" and "Kit Item" suggestions (typed, 300 ms debounce, arrows + Enter or a click), a chosen item
 *   added as a row at the end (quantity 1) or, when already there, its quantity + 1; the trash removes a row; a row is
 *   moved by its handle (#254; owner: "item kit order gawen nalang drag and drop"): dragged with a mouse or a finger,
 *   or ↑ / ↓ on the focused handle; every row's hidden sequence is then its place, 1, 2, 3…
 * - Attributes: the types an attribute may be, the fields each type shows, dropdown values (+ / trash), and the
 *   "Attribute Visibility" picker in the dialog.
 */
/** Taxes' repeating rows ([data-rpos-cat-rows]): how many there have been, for the next copy's number */
interface CatRows extends HTMLElement {
    rposCount?: number;
}
/** An item kit's suggestion list (.rpos-kit-suggest): the highlighted option's place (-1, or not yet set: none) */
interface SuggestBox extends HTMLElement {
    rposIndex?: number;
}
/** A row being dragged by its handle (#254) */
interface KitDrag {
    row: HTMLTableRowElement;
    table: HTMLTableElement;
    /** the pointer's id */
    id: number;
    startY: number;
    y: number;
    moved: boolean;
    scroller: HTMLElement | null;
    /** the auto-scroll's animation frame */
    frame: number;
}
// replace with a number for the text: the count is made its text
interface CountText {
    replace(searchValue: string, replaceValue: string | number): string;
}

(function () {
    'use strict';
    if (window.rposCatalogue) {
        return;
    }
    window.rposCatalogue = true;

    var $ = function <E extends Element = Element>(selector: string, root?: ParentNode | null): E | null { return (root || document).querySelector<E>(selector); };
    var $$ = function <E extends Element = Element>(selector: string, root?: ParentNode | null): E[] { return Array.prototype.slice.call((root || document).querySelectorAll(selector)); };

    // ------------------------------------------------------------ tabs (Bootstrap's data-toggle="tab")
    function showTab(link: Element, remember: boolean) {
        var tabs = link.closest('[data-rpos-cat-tabs]');
        var id = (link.getAttribute('href') || '').replace(/^#/, '');
        var pane = id ? document.getElementById(id) : null;
        if (!tabs || !pane) {
            return;
        }
        $$<HTMLLIElement>('li', tabs).forEach(function (li) {
            var a = $('a[data-toggle="tab"]', li);
            var on = a === link;
            li.classList.toggle('active', on);
            if (a) {
                a.setAttribute('aria-selected', on ? 'true' : 'false');
            }
        });
        $$<HTMLElement>(':scope > .tab-pane', pane.parentNode).forEach(function (p) {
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
        var link = (e.target as Element).closest && (e.target as Element).closest('[data-rpos-cat-tabs] a[data-toggle="tab"]');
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
    function showRemove(rows: ParentNode) {
        $$<HTMLElement>('[data-rpos-cat-remove]', rows).forEach(function (btn) {
            btn.style.display = '';
        });
    }

    document.addEventListener('click', function (e) {
        var add = (e.target as Element).closest && (e.target as Element).closest('[data-rpos-cat-add]');
        var remove = (e.target as Element).closest && (e.target as Element).closest('[data-rpos-cat-remove]');
        if (!add && !remove) {
            return;
        }
        // add or remove: one of them is there
        var rows = (add || remove)!.closest<CatRows>('[data-rpos-cat-rows]');
        var row = (add || remove)!.closest('[data-rpos-cat-row]');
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
        var copy = row.cloneNode(true) as Element;
        copy.classList.remove('has-error');
        $$<HTMLInputElement>('input[type="text"]', copy).forEach(function (input, i) {
            input.value = '';
            input.disabled = false;
            if (i === 0) {
                input.id = (base === 'tax_jurisdiction' ? 'jurisdiction_name' : base) + '_' + rows!.rposCount;
            } else {
                input.removeAttribute('id');
            }
        });
        $$<HTMLInputElement>('input[type="hidden"]', copy).forEach(function (input) {
            input.value = '-1';
        });
        var label = $('label', copy);
        if (label) {
            var first = $('input[type="text"]', copy);
            label.textContent = rows.getAttribute('data-rpos-cat-label') + ' ' + rows.rposCount;
            label.setAttribute('for', first ? first.id : '');
        }
        row.parentNode!.insertBefore(copy, row.nextSibling);
        showRemove(rows);
        var focus = $<HTMLInputElement>('input[type="text"]', copy);
        if (focus) {
            focus.focus();
        }
    });

    function initRows(root: Document | Element) {
        $$<CatRows>('[data-rpos-cat-rows]', root).forEach(function (rows) {
            rows.rposCount = $$('[data-rpos-cat-row]', rows).length;
            showRemove(rows);
        });
        if ((root as Element).matches && (root as Element).matches('[data-rpos-cat-rows]')) {
            (root as CatRows).rposCount = $$('[data-rpos-cat-row]', root).length;
            showRemove(root);
        }
    }

    // a save answers with the rows and the error list (out of band): lay them out again
    document.body && document.body.addEventListener('htmx:oobAfterSwap', function (e) {
        var el = e.target as Element | null;
        if (el && el.hasAttribute && el.hasAttribute('data-rpos-cat-rows')) {
            initRows(el);
        }
        if (el && el.classList && el.classList.contains('error_message_box') && el.children.length) {
            el.scrollIntoView({ block: 'center', behavior: 'smooth' });
        }
    });

    // ------------------------------------------------------------ item kits: suggestions (jQuery UI autocomplete)
    function suggestBox(input: Element) {
        return document.getElementById(input.getAttribute('aria-controls') || '') as SuggestBox | null;
    }
    function suggestOptions(box: Element | null) {
        return box ? $$<HTMLElement>('.ui-menu-item', box) : [];
    }
    function closeSuggest(input: Element) {
        var box = suggestBox(input);
        if (box) {
            box.innerHTML = '';
            box.rposIndex = -1;
        }
        input.setAttribute('aria-expanded', 'false');
        input.removeAttribute('aria-activedescendant');
    }
    function kitItemField(input: Element) {
        var form = input.closest('form');
        return form ? form.querySelector<HTMLInputElement>('input[name="kit_item_id"]') : null;
    }
    function highlightSuggest(input: HTMLInputElement, index: number) {
        var box = suggestBox(input);
        var list = suggestOptions(box);
        if (!list.length) {
            return;
        }
        index = (index + list.length) % list.length;
        list.forEach(function (option, i) {
            option.setAttribute('aria-selected', i === index ? 'true' : 'false');
        });
        // options: the box is there
        box!.rposIndex = index;
        input.setAttribute('aria-activedescendant', list[index].id);
        list[index].scrollIntoView({ block: 'nearest' });
        if (input.getAttribute('data-rpos-kit-suggest') === 'kit_item') {
            // the kit form: the highlighted kit item fills the field at once
            input.value = list[index].getAttribute('data-label')!;
            var hidden = kitItemField(input);
            if (hidden) {
                hidden.value = list[index].getAttribute('data-value')!;
            }
        }
    }
    function chooseSuggest(input: HTMLInputElement, option: Element) {
        // an option of modules/item_kits/views/suggestions.php: both are there
        var value = option.getAttribute('data-value')!;
        var label = option.getAttribute('data-label')!;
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

    // a chosen item: a new row (sequence 0, quantity 1), or one more of an item the kit already has (never a second row
    // of the same item)
    function addKitItem(form: HTMLFormElement | null, id: string, label: string) {
        var table = form ? form.querySelector<HTMLTableElement>('[data-rpos-kit-items]') : null;
        if (!table || !/^[0-9]+$/.test(id)) {
            return;
        }
        var quantity = table.querySelector<HTMLInputElement>('#item_qty_' + id);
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
        var cell = function (child: string | Node) {
            var td = document.createElement('td');
            if (typeof child === 'string') {
                td.textContent = child;
            } else {
                td.appendChild(child);
            }
            row.appendChild(td);
        };
        var quantityField = document.createElement('input');
        quantityField.className = 'quantity tw-input tw-input-sm';
        quantityField.id = 'item_qty_' + id;
        quantityField.name = 'item_kit_qty[' + id + ']';
        quantityField.value = '1';
        quantityField.setAttribute('inputmode', 'decimal');
        quantityField.setAttribute('aria-label', table.getAttribute('data-quantity-label') || '');
        // the handle (its place shown) and the hidden sequence, as modules/item_kits/views/form.php draws them
        var order = document.createElement('td');
        order.className = 'rpos-kit-order';
        var grip = document.createElement('button');
        grip.type = 'button';
        grip.className = 'rpos-kit-grip';
        grip.setAttribute('data-rpos-kit-grip', '');
        grip.setAttribute('aria-label', (table.getAttribute('data-move-label') || '%1').replace('%1', label));
        grip.setAttribute('aria-describedby', 'rpos_kit_drag_hint');
        grip.innerHTML = '<span class="rpos-kit-grip-dots" aria-hidden="true"></span><span class="rpos-kit-pos" data-rpos-kit-pos aria-hidden="true"></span>';
        var sequence = document.createElement('input');
        sequence.type = 'hidden';
        sequence.id = 'item_seq_' + id;
        sequence.name = 'item_kit_seq[' + id + ']';
        order.appendChild(grip);
        order.appendChild(sequence);
        cell(remove);
        row.appendChild(order);
        cell(label);
        cell(quantityField);
        table.tBodies[0].appendChild(row);
        kitRenumber(table);
    }

    // ------------------------------------------------------------ item kits: the order, by dragging (#254)
    // Motion (ANIMATION_BLUEPRINT.md): the dragged row follows the pointer 1:1, no transition while held (rule 14),
    // settling into its place on release (300 ms ease-out); the rows it passes slide (220 ms ease-in-out, rule 9);
    // with reduced motion nothing slides. The handle takes the touch (touch-action: none), so the dialog does not scroll.
    var kitReduced = window.matchMedia ? window.matchMedia('(prefers-reduced-motion: reduce)') : { matches: false };

    function kitRows(table: Element) {
        return $$<HTMLTableRowElement>('tbody > tr[data-rpos-kit-item]', table);
    }

    // every row's sequence is its place: what is posted is the order shown
    function kitRenumber(table: Element) {
        kitRows(table).forEach(function (row, i) {
            var sequence = $<HTMLInputElement>('input[name^="item_kit_seq["]', row);
            var place = $('[data-rpos-kit-pos]', row);
            if (sequence) {
                sequence.value = String(i + 1);
            }
            if (place) {
                place.textContent = String(i + 1);
            }
        });
    }

    function kitSay(table: Element, row: HTMLTableRowElement) {
        var live = table.parentNode ? $('[data-rpos-kit-live]', table.parentNode) : null;
        var rows = kitRows(table);
        var name = row.cells[2] ? row.cells[2].textContent.trim() : '';
        if (live) {
            live.textContent = (table.getAttribute('data-moved-label') || '')
                .replace('%1', name).replace('%2', String(rows.indexOf(row) + 1)).replace('%3', String(rows.length));
        }
    }

    // a row that has just changed place by dy pixels glides from where it was to where it is now
    function kitSlide(row: HTMLElement, dy: number, ms: number, ease: string) {
        if (kitReduced.matches || !dy) {
            row.style.transition = '';
            row.style.transform = '';
            return;
        }
        row.style.transition = 'none';
        row.style.transform = 'translateY(' + dy + 'px)';
        row.getBoundingClientRect();
        row.style.transition = 'transform ' + ms + 'ms ' + ease;
        row.style.transform = '';
    }

    var kitDrag: KitDrag | null = null;

    function kitScroller(el: Element) {
        for (var node = el.parentElement; node; node = node.parentElement) {
            var style = getComputedStyle(node);
            if (/(auto|scroll)/.test(style.overflowY) && node.scrollHeight > node.clientHeight) {
                return node;
            }
        }
        return null;
    }

    // while held near the top or bottom of the scrolling dialog, it scrolls, and the row stays under the finger
    function kitAutoScroll() {
        if (!kitDrag || !kitDrag.scroller) {
            return;
        }
        var box = kitDrag.scroller.getBoundingClientRect();
        var edge = 48;
        var step = kitDrag.y < box.top + edge ? -8 : (kitDrag.y > box.bottom - edge ? 8 : 0);
        if (step) {
            var before = kitDrag.scroller.scrollTop;
            kitDrag.scroller.scrollTop += step;
            kitDrag.startY -= kitDrag.scroller.scrollTop - before;
            kitFollow();
        }
        kitDrag.frame = requestAnimationFrame(kitAutoScroll);
    }

    // while a row is dragged
    function kitFollow() {
        var row = kitDrag!.row;
        var dy = kitDrag!.y - kitDrag!.startY;
        // past half of the next (or previous) row: the two change places, and that row slides into the gap
        var next = row.nextElementSibling as HTMLTableRowElement | null;
        var prev = row.previousElementSibling as HTMLTableRowElement | null;
        while (next && dy > next.offsetHeight / 2) {
            row.parentNode!.insertBefore(next, row);
            kitSlide(next, row.offsetHeight, 220, 'ease-in-out');
            kitDrag!.startY += next.offsetHeight;
            dy -= next.offsetHeight;
            kitDrag!.moved = true;
            next = row.nextElementSibling as HTMLTableRowElement | null;
        }
        while (prev && dy < -prev.offsetHeight / 2) {
            row.parentNode!.insertBefore(row, prev);
            kitSlide(prev, -row.offsetHeight, 220, 'ease-in-out');
            kitDrag!.startY -= prev.offsetHeight;
            dy += prev.offsetHeight;
            kitDrag!.moved = true;
            prev = row.previousElementSibling as HTMLTableRowElement | null;
        }
        row.style.transform = 'translateY(' + dy + 'px)';
    }

    function kitDrop(e: PointerEvent) {
        if (!kitDrag || (e && e.pointerId !== kitDrag.id)) {
            return;
        }
        var drag = kitDrag;
        kitDrag = null;
        cancelAnimationFrame(drag.frame);
        var dy = drag.y - drag.startY;
        drag.row.classList.remove('is-dragging');
        kitSlide(drag.row, dy, 300, 'cubic-bezier(.22, 1, .36, 1)');
        kitRenumber(drag.table);
        if (drag.moved) {
            kitSay(drag.table, drag.row);
        }
    }

    document.addEventListener('pointerdown', function (e) {
        var grip = (e.target as Element).closest && (e.target as Element).closest<HTMLElement>('[data-rpos-kit-grip]');
        if (!grip || e.button > 0) {
            return;
        }
        var row = grip.closest('tr');
        var table = grip.closest<HTMLTableElement>('[data-rpos-kit-items]');
        if (!row || !table) {
            return;
        }
        e.preventDefault();
        grip.focus({ preventScroll: true });
        if (grip.setPointerCapture) {
            grip.setPointerCapture(e.pointerId);
        }
        kitRows(table).forEach(function (r) { r.style.transition = ''; r.style.transform = ''; });
        row.style.transition = 'none';
        row.classList.add('is-dragging');
        kitDrag = { row: row, table: table, id: e.pointerId, startY: e.clientY, y: e.clientY, moved: false, scroller: kitScroller(table), frame: 0 };
        kitDrag.frame = requestAnimationFrame(kitAutoScroll);
    });
    document.addEventListener('pointermove', function (e) {
        if (!kitDrag || e.pointerId !== kitDrag.id) {
            return;
        }
        kitDrag.y = e.clientY;
        kitFollow();
    });
    document.addEventListener('pointerup', kitDrop);
    document.addEventListener('pointercancel', kitDrop);

    // the keyboard: ↑ / ↓ (Alt too) on the handle moves its row one place; the focus stays on the handle
    document.addEventListener('keydown', function (e) {
        var grip = (e.target as Element).closest && (e.target as Element).closest<HTMLElement>('[data-rpos-kit-grip]');
        if (!grip || (e.key !== 'ArrowUp' && e.key !== 'ArrowDown') || e.ctrlKey || e.metaKey || e.shiftKey) {
            return;
        }
        e.preventDefault();
        // a handle is in its row, in the kit's table
        var row = grip.closest('tr')!;
        var table = grip.closest('[data-rpos-kit-items]')!;
        var other = (e.key === 'ArrowUp' ? row.previousElementSibling : row.nextElementSibling) as HTMLTableRowElement | null;
        if (!other) {
            return;
        }
        // the other row moves around this one (moving the focused row would lose the focus)
        if (e.key === 'ArrowUp') {
            row.parentNode!.insertBefore(other, row.nextElementSibling);
            kitSlide(other, -row.offsetHeight, 220, 'ease-in-out');
            kitSlide(row, other.offsetHeight, 220, 'ease-in-out');
        } else {
            row.parentNode!.insertBefore(other, row);
            kitSlide(other, row.offsetHeight, 220, 'ease-in-out');
            kitSlide(row, -other.offsetHeight, 220, 'ease-in-out');
        }
        kitRenumber(table);
        kitSay(table, row);
    });

    document.addEventListener('htmx:afterSwap', function (e) {
        var box = e.detail && e.detail.target;
        if (!box || !box.classList || !box.classList.contains('rpos-kit-suggest')) {
            return;
        }
        var input = document.getElementById(box.getAttribute('data-for')!) as HTMLInputElement | null;
        if (!input) {
            return;
        }
        (box as SuggestBox).rposIndex = -1;
        input.setAttribute('aria-expanded', suggestOptions(box).length ? 'true' : 'false');
        if (input.value.trim() === '' || document.activeElement !== input) {
            closeSuggest(input);
        }
    });

    // before the dialog's own keys (Enter saves, Esc closes): the open suggestions take them
    document.addEventListener('keydown', function (e) {
        var input = e.target as HTMLInputElement | null;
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
            // options: the box is there
            highlightSuggest(input, (box!.rposIndex === undefined || box!.rposIndex < 0) ? (e.key === 'ArrowDown' ? 0 : -1) : box!.rposIndex + (e.key === 'ArrowDown' ? 1 : -1));
        } else if (e.key === 'Enter') {
            e.preventDefault();
            e.stopPropagation();
            // not set yet: undefined >= 0 is false, the first
            chooseSuggest(input, list[box!.rposIndex! >= 0 ? box!.rposIndex! : 0]);
        } else if (e.key === 'Escape') {
            e.preventDefault();
            e.stopPropagation();
            closeSuggest(input);
        }
    }, true);

    // a click (or tap) on a suggestion; mousedown keeps the field's focus
    document.addEventListener('mousedown', function (e) {
        var option = (e.target as Element).closest && (e.target as Element).closest('.rpos-kit-suggest .ui-menu-item');
        if (option) {
            e.preventDefault();
        }
    });
    document.addEventListener('click', function (e) {
        var option = (e.target as Element).closest && (e.target as Element).closest('.rpos-kit-suggest .ui-menu-item');
        if (option) {
            var box = option.closest('.rpos-kit-suggest');
            var input = box ? document.getElementById(box.getAttribute('data-for')!) as HTMLInputElement | null : null;
            if (input) {
                chooseSuggest(input, option);
            }
            return;
        }
        $$('.rpos-kit-suggest').forEach(function (box) {
            var input = document.getElementById(box.getAttribute('data-for')!);
            if (input && e.target !== input && box.children.length) {
                closeSuggest(input);
            }
        });
        var remove = (e.target as Element).closest && (e.target as Element).closest('[data-rpos-kit-remove]');
        if (remove) {
            e.preventDefault();
            var row = remove.closest('tr');
            var table = remove.closest('[data-rpos-kit-items]');
            if (row) {
                row.remove();
            }
            if (table) {
                kitRenumber(table);
            }
        }
    });

    // Item_kits form: clearing "Kit Item" clears the kit item
    document.addEventListener('input', function (e) {
        var input = e.target as HTMLInputElement | null;
        if (input && input.getAttribute && input.getAttribute('data-rpos-kit-suggest') === 'kit_item' && input.value === '') {
            var hidden = kitItemField(input);
            if (hidden) {
                hidden.value = '';
            }
        }
    });

    // ------------------------------------------------------------ attributes: the definition form
    function attributeForm(el: Element | null) {
        return el && el.closest ? el.closest('[data-rpos-attribute-form]') : null;
    }
    function attributeRow(wrap: Element, name: string) {
        return wrap.querySelector('[data-rpos-attribute-row="' + name + '"]');
    }
    // show_hide_fields: the values for DROPDOWN (1), the unit for DECIMAL (2), the visibility unless GROUP (0)
    function showTypeFields(wrap: Element) {
        var select = wrap.querySelector<HTMLSelectElement>('#definition_type');
        if (!select) {
            return;
        }
        var type = select.value;
        var toggle = function (name: string, hide: boolean) {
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
    function attributeError(wrap: Element, message: string | null) {
        var box = wrap.querySelector<HTMLElement>('#error_message_box');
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
    function valuesList(wrap: Element) {
        return wrap.querySelector('#definition_list_group');
    }
    function addAttributeValue(wrap: Element) {
        var input = wrap.querySelector<HTMLInputElement>('[data-rpos-attribute-value]');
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
            var known = $$<HTMLInputElement>('input[name="definition_values[]"]', list).some(function (h) { return h.value.toLowerCase() === value.toLowerCase(); });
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
                // the form has its list
                list!.appendChild(li);
            }
        } else if (window.htmx) {
            // htmx makes the verb lowercase (its types take only lowercase)
            htmx.ajax('POST' as Parameters<typeof htmx.ajax>[0], wrap.getAttribute('data-add-url')!, {
                source: list!, target: '#definition_list_group', swap: 'outerHTML',
                values: { definition_id: wrap.getAttribute('data-definition-id'), attribute_value: value }
            });
        }
        input.value = '';
        input.focus();
    }

    document.addEventListener('change', function (e) {
        var wrap = attributeForm(e.target as Element | null);
        if (wrap && (e.target as Element).id === 'definition_type') {
            showTypeFields(wrap);
        }
    });

    document.addEventListener('click', function (e) {
        var wrap = attributeForm(e.target as Element | null);
        if (!wrap) {
            return;
        }
        if ((e.target as Element).closest('[data-rpos-attribute-add]')) {
            e.preventDefault();
            addAttributeValue(wrap);
            return;
        }
        var trash = (e.target as Element).closest('[data-rpos-attribute-remove]');
        if (trash) {
            e.preventDefault();
            if (wrap.getAttribute('data-new') === '1') {
                trash.closest('li')!.remove();
            } else if (window.htmx) {
                htmx.ajax('POST' as Parameters<typeof htmx.ajax>[0], wrap.getAttribute('data-remove-url')!, {
                    source: valuesList(wrap)!, target: '#definition_list_group', swap: 'outerHTML',
                    values: { definition_id: wrap.getAttribute('data-definition-id'), attribute_value: trash.getAttribute('data-value') }
                });
            }
        }
    });

    // Enter in "Attribute Values" adds the value, before the dialog's own Enter (Submit)
    document.addEventListener('keydown', function (e) {
        var t = e.target as Element | null;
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
            attributeError(wrap!, list.getAttribute('data-error') || '');
        }
    });

    // "Attribute Visibility": the shared "[Select]" multi-select, opened and labelled here inside the dialog
    function multiselectLabel(widget: Element) {
        var chosen: string[] = [];
        $$<HTMLInputElement>('input[type="checkbox"]', widget).forEach(function (box) {
            var item = box.closest('li');
            if (item) {
                item.classList.toggle('selected', box.checked);
            }
            if (box.checked) {
                chosen.push(box.parentElement!.textContent.trim());
            }
        });
        var label = chosen.length === 0 ? widget.getAttribute('data-none')! : (chosen.length === 1 ? chosen[0] : (widget.getAttribute('data-count')! as CountText).replace('{0}', chosen.length));
        var text = widget.querySelector('.filter-option-inner-inner');
        var button = widget.querySelector<HTMLElement>('.dropdown-toggle');
        if (text) {
            text.textContent = label;
        }
        if (button) {
            button.title = label;
            button.classList.toggle('bs-placeholder', chosen.length === 0);
        }
    }
    function closeDialogMenus(except: Element | null) {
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
        var toggle = (e.target as Element).closest && (e.target as Element).closest('#rpos-dialog [data-rpos-multiselect] [data-toggle="dropdown"]');
        if (toggle) {
            e.preventDefault();
            var widget = toggle.closest('[data-rpos-multiselect]')!;
            var open = !widget.classList.contains('open');
            closeDialogMenus(widget);
            widget.classList.toggle('open', open);
            toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
            return;
        }
        if (!((e.target as Element).closest && (e.target as Element).closest('#rpos-dialog [data-rpos-multiselect] .dropdown-menu'))) {
            closeDialogMenus(null);
        }
    });
    document.addEventListener('change', function (e) {
        var widget = (e.target as Element).closest && (e.target as Element).closest('#rpos-dialog [data-rpos-multiselect]');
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

    // now and on every page swapped in (#222, public/js/rpos-boost.js; a page without it: once, at load)
    (window.rposPage || function (fn) { if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', function () { fn(document); }); } else { fn(document); } })(start);
})();

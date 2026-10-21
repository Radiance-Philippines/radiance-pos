/*
 * radiance-pos copy of RadOSPOS public/js/radiance-float.js (same author, same behaviour), loaded by the Settings
 * module's views (modules/config) only. Rows that HTMX swaps in are picked up by the MutationObserver below.
 *
 * Floating labels for every form field (owner, 2026-10-21: "for all input fields. move label as placeholder",
 * pointing at the sign-in page's fields). The views keep their Bootstrap-style rows
 * (<div class="form-group"><label class="tw-form-label tw-col-3">…</label><div class="tw-col-8">field</div></div>);
 * this script only moves each row's label next to its field and tags the row, and resources/radiance.css draws
 * the rest, so no field, id or name changes and no view needs editing:
 *
 *   one text field (input / textarea)   the label sits inside the field like a placeholder and floats up once
 *                                        the field has focus or a value (CSS :placeholder-shown, no state kept
 *                                        here, so values set by other scripts float the label too)
 *   one picker (select, bootstrap-select) the label sits inside, always floated (a picker always shows a value)
 *   several fields, radios, checkboxes   the label becomes a small caption above them
 *   inline toolbars and tables            left alone (filters above lists, the register's cart)
 *
 * The label starts where its field's box starts (--rf-left: after the column's padding, or after the ₱ / icon in
 * front in an input group), kept current with a ResizeObserver (a dialog's fields have no size until it opens).
 * Rows added later (dialogs, cloned config rows) are picked up by a MutationObserver; a copy of an enhanced row is
 * reset first (unclone), so it is laid out like the row it was copied from.
 * Chrome 99/109 (the Windows 7 cashier PCs) and old iPads: ES2015, no :has().
 */
(function () {
	'use strict';

	var TEXT_TYPES = /^(text|number|email|tel|password|search|url|date|datetime-local|time|month|week)$/i;
	var COLUMN = /(^|\s)(tw-)?col-/;
	// --rf-left on each label = where its field's box starts inside the label's positioned parent (the column's
	// padding, or the addon in front in an input group); measured again whenever the box is laid out or resized
	var boxes = typeof WeakMap === 'function' ? new WeakMap() : null;
	var sizer = typeof ResizeObserver === 'function'
		? new ResizeObserver(function (entries) {
			entries.forEach(function (entry) { place(entry.target); });
		})
		: null;

	function boxOf(label) {
		var field = label.rfField;
		if (!field) {
			return null;
		}
		return field.tagName === 'SELECT' && field.closest('.bootstrap-select') ? field.closest('.bootstrap-select') : field;
	}

	function place(box) {
		var label = boxes && boxes.get(box);
		if (label && box.offsetWidth) {
			label.style.setProperty('--rf-left', box.offsetLeft + 'px');
		}
	}

	function track(label) {
		var box = boxOf(label);
		if (!box || !boxes) {
			return;
		}
		boxes.set(box, label);
		place(box);
		if (sizer) {
			sizer.observe(box);
		}
	}

	function fieldsIn(column) {
		return Array.prototype.filter.call(
			column.querySelectorAll('input, select, textarea'),
			function (el) { return el.type !== 'hidden' && !el.closest('.dropdown-menu'); }
		);
	}

	// A row copied from an enhanced one (config's "+" on stock locations, rewards, tables, tax codes…) arrives with
	// the .rf tags but its label is a fresh element (cloneNode does not copy rfField), and the page's own script has
	// usually reset that label's class. Undo the copy's tags so the row is enhanced like the first one.
	function unclone(row) {
		var label = row.querySelector('label.rf-label, label.tw-form-label, label.control-label');
		if (!label || label.rfField) {
			return false;
		}
		row.classList.remove('rf', 'rf-picker');
		Array.prototype.forEach.call(row.querySelectorAll('.rf-host, .rf-group'), function (el) {
			el.classList.remove('rf-host', 'rf-group');
		});
		label.classList.remove('rf-label');
		if (!label.classList.contains('tw-form-label') && !label.classList.contains('control-label')) {
			label.classList.add('tw-form-label');
		}
		row.insertBefore(label, row.firstChild);
		return true;
	}

	// a repeating row (stock locations, rewards, tables, tax codes …) ends in its own + / − buttons: tagged so
	// resources/radiance.css lays the field(s) and buttons out on one line
	var ROW_BUTTON = /(^|\s)(add|remove)_[a-z_]+/;
	function tagRowButtons(row) {
		for (var i = 0; i < row.children.length; i++) {
			if (ROW_BUTTON.test(row.children[i].className || '')) {
				row.classList.add('rf-row-actions');
				return;
			}
		}
	}

	function enhance(row) {
		if (row.closest('.rf-skip, .tw-form-inline, .form-inline, table')) {
			return;
		}
		tagRowButtons(row);
		if (row.classList.contains('rf-caption')) {
			// a copied caption row keeps its caption, even if the page's script reset the label's class
			var caption = row.querySelector(':scope > label');
			if (caption) {
				caption.classList.add('rf-caption-label');
			}
			return;
		}
		if (row.classList.contains('rf') && !unclone(row)) {
			return;
		}
		var label = null;
		for (var i = 0; i < row.children.length; i++) {
			var child = row.children[i];
			if (child.tagName === 'LABEL' && (child.classList.contains('tw-form-label') || child.classList.contains('control-label'))) {
				label = child;
				break;
			}
		}
		if (!label) {
			return;
		}
		var columns = Array.prototype.filter.call(row.children, function (el) {
			return el !== label && el.tagName === 'DIV' && COLUMN.test(el.className);
		});
		var fields = columns.length ? fieldsIn(columns[0]) : [];
		var single = columns.length === 1 && fields.length === 1;
		var field = single ? fields[0] : null;
		var text = field && (field.tagName === 'TEXTAREA' || (field.tagName === 'INPUT' && TEXT_TYPES.test(field.type || 'text')));
		var picker = field && field.tagName === 'SELECT' && !field.multiple;

		if (!text && !picker) {
			row.classList.add('rf-caption');
			label.classList.add('rf-caption-label');
			return;
		}

		row.classList.add('rf');
		label.classList.add('rf-label');
		label.rfField = field;
		var host = field.parentNode;
		var group = host.classList && (host.classList.contains('tw-input-group') || host.classList.contains('input-group')) ? host : null;
		if (picker) {
			row.classList.add('rf-picker');
			// bootstrap-select wraps the select later; the label then follows its wrapper in the column
			host = field.closest('.bootstrap-select') ? field.closest('.bootstrap-select').parentNode : field.parentNode;
			host.classList.add('rf-host');
			host.appendChild(label);
			track(label);
			// bootstrap-select may wrap the select after this runs: measure its box again then
			setTimeout(function () { track(label); }, 0);
			return;
		}
		if (!field.hasAttribute('placeholder') || field.getAttribute('placeholder') === '') {
			field.setAttribute('placeholder', ' ');
		}
		host.classList.add(group ? 'rf-group' : 'rf-host');
		field.insertAdjacentElement('afterend', label);
		track(label);
	}

	function scan(root) {
		if (!root || !root.querySelectorAll) {
			return;
		}
		if (root.classList && root.classList.contains('form-group')) {
			enhance(root);
		}
		Array.prototype.forEach.call(root.querySelectorAll('.form-group'), enhance);
	}

	function start() {
		scan(document.body);
		if (typeof MutationObserver === 'function') {
			new MutationObserver(function (mutations) {
				mutations.forEach(function (m) {
					Array.prototype.forEach.call(m.addedNodes, function (node) {
						if (node.nodeType === 1) {
							scan(node);
						}
					});
				});
			}).observe(document.body, { childList: true, subtree: true });
		}
	}

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', start);
	} else {
		start();
	}
})();

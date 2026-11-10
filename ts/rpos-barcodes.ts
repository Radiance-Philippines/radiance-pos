/*
 * Generate Barcodes (the Items and Item Kits lists): the toolbar button posts the ticked rows' ids to the barcode sheet
 * in a new tab. A POST with the shop's CSRF token (making the sheet can write item numbers), sent from a form built
 * here, so the list's own form and its filters stay as they are.
 *
 *   <button data-rpos-barcodes="<sheet address>" data-rpos-barcodes-rows="#items-body"> …
 *
 * Chrome 99/109 (the Windows 7 cashier PCs) and old iPads: ES5, no :has().
 */
(function () {
	'use strict';

	function token() {
		var meta = document.querySelector('meta[name="csrf-token"]');
		return meta ? meta.getAttribute('content')! : '';
	}

	function field(form: HTMLFormElement, name: string, value: string) {
		var input = document.createElement('input');
		input.type = 'hidden';
		input.name = name;
		input.value = value;
		form.appendChild(input);
	}

	document.addEventListener('click', function (event) {
		var button = (event.target as Element).closest ? (event.target as Element).closest<HTMLButtonElement>('[data-rpos-barcodes]') : null;
		if (!button || button.disabled) {
			return;
		}
		event.preventDefault();
		// the ticked rows, or the items it names (data-rpos-barcodes-ids="7,8": a new item's "Print its label", #159)
		var named = (button.getAttribute('data-rpos-barcodes-ids') || '').split(',').filter(function (id) { return /^[0-9]+$/.test(id); });
		var boxes = named.length ? named.map(function (id) { return { value: id }; })
			: document.querySelectorAll<HTMLInputElement>((button.getAttribute('data-rpos-barcodes-rows') || '') + ' input[name="ids[]"]:checked');
		if (boxes.length === 0) {
			return;
		}
		var form = document.createElement('form');
		form.method = 'post';
		form.action = button.getAttribute('data-rpos-barcodes')!;
		form.target = '_blank';
		form.hidden = true;
		field(form, 'csrf_token', token());
		for (var i = 0; i < boxes.length; i++) {
			field(form, 'ids[]', boxes[i].value);
		}
		document.body.appendChild(form);
		form.submit();
		document.body.removeChild(form);
	});
}());

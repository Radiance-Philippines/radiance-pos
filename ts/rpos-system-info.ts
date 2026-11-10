/*
 * Settings > Setup & Conf > System Info (modules/config/views/system_info.php):
 * - "Copy Info" copies the details (every [data-rpos-copy-part] of the target, blank line between), as clipboard.js
 *   copied #issuetemplate; on an http address without the Clipboard API, through a selection and execCommand;
 * - the browser's time zone (Intl) under the details, and the red "time zone differs" block when it is not the shop's.
 * The tab arrives by HTMX, so this file runs again on every visit: the listener is added once, the page part each time.
 * Chrome 99/109 (the Windows 7 cashier PCs) and old iPads: ES5.
 */
(function () {
	'use strict';

	function init(root: Document | Element) {
		var box = (root && root.querySelector) ? root.querySelector('[data-rpos-sysinfo]') : null;
		if (!box || box.getAttribute('data-rpos-ready') === '1') {
			return;
		}
		box.setAttribute('data-rpos-ready', '1');
		var zone = '';
		try {
			zone = Intl.DateTimeFormat().resolvedOptions().timeZone || '';
		} catch (e) {}
		var mine = box.querySelector('#timezone');
		var theirs = box.querySelector('#timezoneE');
		if (mine) { mine.textContent = zone; }
		if (theirs) { theirs.textContent = zone; }
		var error = box.querySelector<HTMLElement>('#TimeError');
		if (error && zone !== (box.getAttribute('data-rpos-timezone') || '')) {
			error.hidden = false;
		}
	}

	function text(target: HTMLElement) {
		var parts = target.querySelectorAll<HTMLElement>('[data-rpos-copy-part]');
		var out = [];
		for (var i = 0; i < parts.length; i++) {
			out.push(parts[i].innerText.replace(/\s+$/, ''));
		}
		return (out.length ? out.join('\n\n') : target.innerText).replace(/^\s+/, '');
	}

	function fallback(target: Node) {
		var range = document.createRange();
		range.selectNodeContents(target);
		var selection = window.getSelection()!;
		selection.removeAllRanges();
		selection.addRange(range);
		var done = false;
		try { done = document.execCommand('copy'); } catch (e) {}
		selection.removeAllRanges();
		return done;
	}

	function copied(link: HTMLElement) {
		var box = document.querySelector('[data-rpos-sysinfo]');
		var message = box ? box.getAttribute('data-rpos-copied') : '';
		if (message && window.rposToast) {
			window.rposToast(message, 'success');
		}
		link.focus();
	}

	if (!window.rposSysinfoReady) {
		window.rposSysinfoReady = true;
		document.addEventListener('click', function (event) {
			var link = (event.target as Element).closest ? (event.target as Element).closest<HTMLElement>('[data-rpos-copy]') : null;
			if (!link) {
				return;
			}
			event.preventDefault();
			var target = document.querySelector<HTMLElement>(link.getAttribute('data-rpos-copy')!);
			if (!target) {
				return;
			}
			if (navigator.clipboard && window.isSecureContext) {
				navigator.clipboard.writeText(text(target)).then(function () { copied(link!); }, function () {
					if (fallback(target!)) { copied(link!); }
				});
			} else if (fallback(target)) {
				copied(link);
			}
		});
		document.addEventListener('htmx:load', function () { init(document); });
	}
	init(document);
}());

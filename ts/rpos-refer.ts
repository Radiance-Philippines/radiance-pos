/*
 * Refer & earn (#171, modules/refer/views/page.php): Copy puts the link on the clipboard (or selects it where the
 * clipboard is refused), Share opens the phone's share sheet where there is one (the button stays hidden elsewhere).
 * The link's QR is public/js/rpos-qr.js's.
 *
 *   <input data-rpos-refer-url>  <button data-rpos-refer-copy data-rpos-refer-copied="…">
 *   <button data-rpos-refer-share data-rpos-refer-share-text="…" hidden>
 *
 * Chrome 99/109 (the Windows 7 cashier PCs) and old iPads: ES5, no :has().
 */
(function () {
    'use strict';

    function copied(button: HTMLButtonElement) {
        var label = button.getAttribute('data-rpos-refer-copied');
        if (window.rposToast && label) {
            window.rposToast(label, 'success');
            return;
        }
        // only the words change: the icon (a leading span) stays
        var words = button.lastChild;
        if (words && words.nodeType === 3) {
            var was = words.nodeValue;
            words.nodeValue = ' ' + label;
            setTimeout(function () { words!.nodeValue = was; }, 1800);
            return;
        }
        var before = Array.prototype.slice.call(button.childNodes) as Node[];
        button.textContent = label;
        setTimeout(function () { button.replaceChildren.apply(button, before); }, 1800);
    }

    function copy(button: HTMLButtonElement, input: HTMLInputElement) {
        var text = input.value;
        var fallback = function () {
            input.focus();
            input.select();
            try {
                if (document.execCommand('copy')) { copied(button); }
            } catch (e) { /* selected: the person copies it */ }
        };
        if (navigator.clipboard && navigator.clipboard.writeText) {
            navigator.clipboard.writeText(text).then(function () { copied(button); }, fallback);
        } else {
            fallback();
        }
    }

    function init() {
        var root = document.querySelector('[data-rpos-refer]');
        if (!root) { return; }
        var input = root.querySelector<HTMLInputElement>('[data-rpos-refer-url]');
        var copyButton = root.querySelector<HTMLButtonElement>('[data-rpos-refer-copy]');
        if (copyButton && input) {
            copyButton.addEventListener('click', function () { copy(copyButton!, input!); });
            input.addEventListener('focus', function () { input!.select(); });
        }
        var share = root.querySelector<HTMLButtonElement>('[data-rpos-refer-share]');
        if (share && input && navigator.share) {
            share.hidden = false;
            share.addEventListener('click', function () {
                navigator.share({ title: document.title, text: share!.getAttribute('data-rpos-refer-share-text')!, url: input!.value })['catch'](function () { /* closed */ });
            });
        }
    }

    // now and on every page swapped in (#222, public/js/rpos-boost.js; a page without it: once, at load)
    (window.rposPage || function (fn) { if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', function () { fn(document); }); } else { fn(document); } })(init);
}());

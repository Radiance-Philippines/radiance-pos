/*
 * The people screens' browser part (modules/customers, suppliers, employees), the lists and the forms:
 * - the Email button: on only while a ticked row has an email, then opens one mailto: with every ticked address;
 * - the dialog's tabs (Information / Stats / MailChimp, Information / Login / Permissions), Bootstrap's data-toggle="tab";
 * - the customer form: choosing a discount code puts its discount in the (read-only) discount box (SC, PWD, NAAC
 *   20.00, Solo Parent 10.00), blank puts 0.00, and a code's discount is a percentage (DECISIONS.md Q10); the tax code
 *   field fills its hidden id from the list;
 * - the permissions tab (#177): the job, the branches, the switches (below);
 * - Add employee, step by step (#253, at the end): the rail, Back / Next (Next asks employees/check, the same rules as
 *   Save, and stays on the step a problem is on), Review.
 * Everything is delegated from document, so forms HTMX swaps into the dialog need nothing more.
 */
(function () {
    'use strict';

    /** The employee wizard's words (data-rpos-wiz-words, modules/employees/views/form.php): {} when unreadable */
    interface WizWords {
        back?: string;
        next?: string;
        save?: string;
        /** "Step {n} of 5" */
        of?: string;
        change?: string;
        none?: string;
        password?: string;
        checking?: string;
        job?: string;
        branch?: string;
    }
    /** One problem employees/check found: the field, the step that fixes it, the step from which it counts */
    interface WizProblem {
        field: string;
        step: string;
        after: string;
        message: string;
    }
    interface WizCheck {
        errors: WizProblem[];
    }
    /** A footer button for the dialog (its [data-rpos-dialog-buttons], public/js/rpos-dialog.js) */
    interface WizButton {
        id: string;
        label: string | undefined;
        icon: string;
        css: string;
    }
    /** The dialog's "rpos-dialog-action" event (public/js/rpos-dialog.js): the footer button pressed */
    interface DialogActionDetail {
        action: string;
    }

    var each = function <T>(list: ArrayLike<T> | null | undefined, fn: (item: T, i: number) => void) { Array.prototype.forEach.call(list || [], fn); };

    // ---------------------------------------------------------------- Email
    var emailButtons = function () {
        each(document.querySelectorAll<HTMLButtonElement>('[data-rpos-email]'), function (button) {
            var table = document.querySelector(button.getAttribute('data-rpos-email')!);
            button.disabled = !table || table.querySelectorAll('tbody tr.selected a[href^="mailto:"]').length === 0;
        });
    };
    var later = function () { setTimeout(emailButtons, 0); };
    document.addEventListener('change', later);
    document.addEventListener('click', later);
    document.addEventListener('htmx:afterSettle', later);
    // now and on every page swapped in (#222, public/js/rpos-boost.js; a page without it: once, at load)
    (window.rposPage || function (fn) { if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', function () { fn(document); }); } else { fn(document); } })(later);

    document.addEventListener('click', function (event) {
        var button = event.target && (event.target as Element).closest ? (event.target as Element).closest<HTMLButtonElement>('[data-rpos-email]') : null;
        if (!button || button.disabled) { return; }
        var table = document.querySelector(button.getAttribute('data-rpos-email')!);
        if (!table) { return; }
        var recipients: string[] = [];
        each(table.querySelectorAll('tbody tr.selected a[href^="mailto:"]'), function (link) {
            recipients.push(link.getAttribute('href')!.replace(/^mailto:/, ''));
        });
        if (recipients.length) { window.location.href = 'mailto:' + recipients.join(','); }
    });

    // ---------------------------------------------------------------- tabs in the dialog
    document.addEventListener('click', function (event) {
        var link = event.target && (event.target as Element).closest ? (event.target as Element).closest('.tw-tabs a[data-toggle="tab"]') : null;
        if (!link) { return; }
        event.preventDefault();
        var tabs = link.closest('.tw-tabs');
        var target = document.querySelector(link.getAttribute('href')!);
        if (!tabs || !target) { return; }
        each(tabs.querySelectorAll(':scope > li'), function (li) {
            var on = li === link!.parentNode;
            li.classList.toggle('active', on);
            var a = li.querySelector('a');
            if (a) { a.setAttribute('aria-selected', on ? 'true' : 'false'); }
        });
        each(target.parentNode!.querySelectorAll(':scope > .tab-pane'), function (pane) {
            var on = pane === target;
            pane.classList.toggle('active', on);
            pane.classList.toggle('in', on);
        });
    });

    // a form sent back with a problem opens on the tab that holds the first field to fix
    var showErrorTab = function (root: Element) {
        var field = root.querySelector && root.querySelector('.tab-pane .has-error');
        if (!field) { return; }
        var pane = field.closest('.tab-pane');
        var link = pane && root.querySelector<HTMLAnchorElement>('.tw-tabs a[href="#' + pane.id + '"]');
        if (link && !pane!.classList.contains('active')) { link.click(); }
    };
    document.addEventListener('htmx:load', function (event) {
        var el = event.detail && event.detail.elt;
        if (el && el.closest && el.closest('#rpos-dialog-message')) { showErrorTab(el); }
    });
    document.addEventListener('htmx:afterSwap', function (event) {
        var target = event.detail && event.detail.target;
        if (target && target.id === 'rpos-dialog-message') { showErrorTab(target); }
    });

    // ---------------------------------------------------------------- the customer form
    var discountCode = function (select: HTMLSelectElement) {
        var form = select.form;
        if (!form) { return; }
        var discount = form.querySelector<HTMLInputElement>('#discount');
        var option = select.options[select.selectedIndex];
        // the code's own discount, as the server keeps it (SC, PWD, NAAC 20.00, Solo Parent 10.00, none 0.00)
        if (discount) { discount.value = (option && option.getAttribute('data-rpos-discount')) || '0.00'; }
        var fixed = form.querySelector<HTMLInputElement>('input[name="discount_type"][value="1"]');
        var percent = form.querySelector<HTMLInputElement>('input[name="discount_type"][value="0"]');
        if (fixed && percent) {
            var locked = select.value !== '';
            if (locked) { percent.checked = true; }
            fixed.disabled = locked;
        }
    };
    document.addEventListener('change', function (event) {
        // the discount code's select, or the tax code's box (an input with a datalist)
        var t = event.target as HTMLSelectElement | HTMLInputElement | null;
        if (!t || !t.matches) { return; }
        if (t.matches('#customer_form #discount_code')) { discountCode(t as HTMLSelectElement); }
        if (t.matches('#customer_form #sales_tax_code_name')) {
            var hidden = t.form!.querySelector<HTMLInputElement>('input[name="sales_tax_code_id"]');
            var list = document.getElementById(t.getAttribute('list')!) as HTMLDataListElement | null;
            if (!hidden) { return; }
            if (t.value === '') { hidden.value = ''; return; }
            each(list ? list.options : [], function (option) {
                if (option.value === t!.value) { hidden!.value = option.getAttribute('data-id')!; }
            });
        }
    });

    // ---------------------------------------------------------------- the permissions tab (#177)
    // the job ticks its switches; a switch that needs another follows it; a part's own branches follow its switch;
    // "A different branch per part" / "The same branch for everything"; the reports count; the job shown follows the
    // switches ("Other" for any other mix). The server checks every box again (Employee_rules::parse_grants).
    var tab = function (el: Element | null) { return el && el.closest ? el.closest('[data-rpos-perms]') : null; };
    var isOn = function (root: Element, id: string) {
        var box = root.querySelector<HTMLInputElement>('input[data-rpos-perm="' + id + '"]');
        return !!(box && box.checked);
    };
    var free = function (box: Element) { return !box.hasAttribute('data-rpos-locked'); };
    var follow = function (root: Element) {
        each(root.querySelectorAll<HTMLInputElement>('input[data-rpos-needs]'), function (box) {
            if (!free(box)) { return; }
            var on = isOn(root, box.getAttribute('data-rpos-needs')!);
            box.disabled = !on;
            if (!on) { box.checked = false; }
        });
        var mode = root.querySelector<HTMLInputElement>('[data-rpos-branches-mode]');
        each(root.querySelectorAll<HTMLElement>('[data-rpos-part]'), function (part) {
            var live = isOn(root, part.getAttribute('data-rpos-part')!);
            part.hidden = !live;
            each(part.querySelectorAll<HTMLInputElement>('input[type="checkbox"]'), function (box) {
                if (free(box)) { box.disabled = !live || !mode || mode.value !== 'parts'; }
            });
        });
        var count = root.querySelector('[data-rpos-reports-count]');
        if (count) {
            count.textContent = count.getAttribute('data-rpos-of')!.replace('{n}', String(root.querySelectorAll('input[data-rpos-report]:checked').length));
        }
    };
    var showRole = function (root: Element, role: string) {
        each(root.querySelectorAll<HTMLInputElement>('input[name="perm_role"]'), function (radio) {
            radio.checked = radio.value === role;
            radio.closest('label')!.classList.toggle('is-on', radio.checked);
        });
        each(root.querySelectorAll<HTMLElement>('[data-rpos-role-help]'), function (help) {
            help.hidden = help.getAttribute('data-rpos-role-help') !== (role || 'none');
        });
    };
    var detect = function (root: Element) {
        // the ticked ids, then the same joined by spaces
        var now: string[] | string = [];
        each(root.querySelectorAll<HTMLInputElement>('input.rpos-perms-box:checked, input[data-rpos-report]:checked'), function (box) { (now as string[]).push(box.value); });
        now = now.sort().join(' ');
        var found = 'custom';
        each(root.querySelectorAll<HTMLInputElement>('input[name="perm_role"][data-rpos-role-ids]'), function (radio) {
            if (found === 'custom' && (JSON.parse(radio.getAttribute('data-rpos-role-ids')!) as string[]).sort().join(' ') === now) { found = radio.value; }
        });
        showRole(root, found);
    };
    var pick = function (root: Element, radio: HTMLInputElement) {
        if (!radio.hasAttribute('data-rpos-role-ids')) { showRole(root, radio.value); return; } // Other: as they are
        var want: string[] = JSON.parse(radio.getAttribute('data-rpos-role-ids')!);
        each(root.querySelectorAll<HTMLInputElement>('input.rpos-perms-box, input[data-rpos-report]'), function (box) {
            if (!free(box)) { return; }
            box.disabled = false;
            box.checked = want.indexOf(box.value) !== -1;
        });
        follow(root);
        showRole(root, radio.value);
    };
    document.addEventListener('change', function (event) {
        var t = event.target as HTMLInputElement;
        var root = tab(t);
        if (!root || !t.matches) { return; }
        if (t.name === 'perm_role') { pick(root, t); return; }
        if (!t.matches('input.rpos-perms-box, input[data-rpos-report]')) { return; }
        follow(root);
        // Reports turned on with no report picked: all of them, to take off what they don't need
        if (t.value === 'reports' && t.checked && !root.querySelector('input[data-rpos-report]:checked')) {
            each(root.querySelectorAll<HTMLInputElement>('input[data-rpos-report]'), function (box) { if (free(box)) { box.disabled = false; box.checked = true; } });
            follow(root);
        }
        detect(root);
    });
    document.addEventListener('click', function (event) {
        var button = event.target && (event.target as Element).closest ? (event.target as Element).closest('[data-rpos-branches-split], [data-rpos-branches-same]') : null;
        var root = tab(button);
        if (!root) { return; }
        var mode = root.querySelector<HTMLInputElement>('[data-rpos-branches-mode]')!;
        var all = root.querySelector<HTMLElement>('[data-rpos-branches-all]')!;
        var parts = root.querySelector<HTMLElement>('[data-rpos-branches-parts]')!;
        var picked: Record<string, boolean> = {};
        if (button!.hasAttribute('data-rpos-branches-split')) {
            // each part starts with the branches picked for all
            each(all.querySelectorAll<HTMLInputElement>('input[data-rpos-branch]:checked'), function (box) { picked[box.value] = true; });
            each(parts.querySelectorAll<HTMLInputElement>('input[data-rpos-part-branch]'), function (box) { if (free(box)) { box.checked = !!picked[box.getAttribute('data-rpos-part-branch')!]; } });
            each(all.querySelectorAll<HTMLInputElement>('input[data-rpos-branch]'), function (box) { box.disabled = true; });
            mode.value = 'parts';
        } else {
            // every branch any part that is on had, for all of them
            each(parts.querySelectorAll('[data-rpos-part]:not([hidden]) input[data-rpos-part-branch]:checked'), function (box) { picked[box.getAttribute('data-rpos-part-branch')!] = true; });
            each(all.querySelectorAll<HTMLInputElement>('input[data-rpos-branch]'), function (box) { if (free(box)) { box.disabled = false; box.checked = !!picked[box.value]; } });
            mode.value = 'all';
        }
        all.hidden = mode.value === 'parts';
        parts.hidden = mode.value !== 'parts';
        follow(root);
    });

    // ---------------------------------------------------------------- Add employee, step by step (#253)
    // Every step's fields are in the one form (modules/employees/views/form.php), one step shown. Next posts the form to
    // employees/check (nothing is stored) and stays on the earliest step with a problem counted from here on (a
    // permission problem only once the last permission step is left), the message in the form's error box; the
    // check not answering (offline) moves on, as Save checks everything again. The rail's steps already reached and
    // Review's Change buttons go back to a step. A password typed survives the form sent back by Save, in the page only.
    var wizard = function (el: Element | null) { return el && el.closest ? el.closest('[data-rpos-wiz]') : null; };
    var stepsOf = function (root: Element) { return root.querySelectorAll<HTMLElement>('[data-rpos-wiz-step]'); };
    var namesOf = function (root: Element) { return Array.prototype.map.call(stepsOf(root), function (step: Element) { return step.getAttribute('data-rpos-wiz-step')!; }) as string[]; };
    var wordsOf = function (root: Element): WizWords { try { return JSON.parse(root.getAttribute('data-rpos-wiz-words') || '{}'); } catch (e) { return {}; } };
    var atOf = function (root: Element) {
        var at = 0;
        each(stepsOf(root), function (step, n) { if (!step.hidden) { at = n; } });
        return at;
    };
    var railOf = function (root: Element) { return root.querySelector('[data-rpos-wiz-rail]'); };
    var stepName = function (root: Element, n: number) {
        var name = root.querySelectorAll('[data-rpos-wiz-rail] .rpos-wiz-name')[n];
        return name ? name.textContent : '';
    };

    var el = function <K extends keyof HTMLElementTagNameMap>(tag: K, className?: string, text?: string | null) {
        var node = document.createElement(tag);
        if (className) { node.className = className; }
        if (text !== undefined) { node.textContent = text; }
        return node;
    };
    var chosen = function (box: HTMLInputElement) { return box.checked && !box.disabled; };
    // what a box says: a job's or a branch chip's face, a switch's own words (not its track)
    var faceText = function (input: Element) {
        var label = input.closest('label');
        var face = label ? (label.querySelector('.rpos-perms-face') || label.querySelector('.rpos-perms-text b')) : null;
        return face ? face.textContent!.replace(/\s+/g, ' ').trim() : '';
    };

    // Review: each step's answers, with a Change button back to it
    var review = function (root: Element) {
        var box = root.querySelector('[data-rpos-wiz-review]');
        if (!box) { return; }
        var w = wordsOf(root);
        box.textContent = '';
        each(stepsOf(root), function (step, n) {
            var name = step.getAttribute('data-rpos-wiz-step');
            if (name === 'review') { return; }
            // a line's words and its answer (undefined: the wizard's words unread)
            var pairs: [string | undefined, string | undefined][] = [];
            var items: string[] = [];
            if (name === 'info' || name === 'signin') {
                each(step.querySelectorAll('.form-group'), function (group) {
                    var label = group.querySelector('label.tw-form-label');
                    var field = group.querySelector<HTMLInputElement | HTMLSelectElement | HTMLTextAreaElement>('input:not([type="hidden"]), select, textarea');
                    if (!label || !field || field.name === 'repeat_password') { return; }
                    var value: string | undefined = '';
                    if (field.type === 'radio') {
                        var on = group.querySelector('input:checked');
                        value = on && on.parentNode ? on.parentNode.textContent!.trim() : '';
                    } else if (field.type === 'password') {
                        value = field.value !== '' ? w.password : '';
                    } else if (field.tagName === 'SELECT') {
                        value = (field as HTMLSelectElement).selectedIndex >= 0 ? (field as HTMLSelectElement).options[(field as HTMLSelectElement).selectedIndex].text : '';
                    } else {
                        value = field.value.trim();
                    }
                    if (value !== '') { pairs.push([label.textContent!.trim(), value]); }
                });
            } else if (name === 'job') {
                var role = step.querySelector('input[name="perm_role"]:checked');
                pairs.push([w.job, role ? faceText(role) : '']);
                var mode = step.querySelector<HTMLInputElement>('[data-rpos-branches-mode]');
                if (mode && mode.value === 'parts') {
                    each(step.querySelectorAll('[data-rpos-part]:not([hidden])'), function (part) {
                        var picked: string[] = [];
                        each(part.querySelectorAll<HTMLInputElement>('input[data-rpos-part-branch]'), function (b) { if (chosen(b)) { picked.push(faceText(b)); } });
                        var title = part.querySelector('b');
                        pairs.push([title ? title.textContent!.trim() : w.branch, picked.join(', ')]);
                    });
                } else if (mode) {
                    var branches: string[] = [];
                    each(step.querySelectorAll<HTMLInputElement>('input[data-rpos-branch]'), function (b) { if (chosen(b)) { branches.push(faceText(b)); } });
                    pairs.push([w.branch, branches.join(', ')]);
                }
            } else {
                each(step.querySelectorAll<HTMLInputElement>('input.rpos-perms-box'), function (b) {
                    if (!chosen(b)) { return; }
                    var line = faceText(b);
                    var count = b.value === 'reports' ? step.querySelector('[data-rpos-reports-count]') : null;
                    items.push(count ? line + ' (' + count.textContent!.trim() + ')' : line);
                });
            }
            var part = el('section', 'rpos-wiz-part');
            var head = el('div', 'rpos-wiz-part-head');
            head.appendChild(el('b', '', stepName(root, n)));
            var change = el('button', '', w.change);
            change.type = 'button';
            change.setAttribute('data-rpos-wiz-go', String(n));
            head.appendChild(change);
            part.appendChild(head);
            if (pairs.length) {
                var dl = el('dl');
                pairs.forEach(function (pair) {
                    dl.appendChild(el('dt', '', pair[0]));
                    var dd = el('dd', pair[1] === '' ? 'is-none' : '', pair[1] === '' ? w.none : pair[1]);
                    dl.appendChild(dd);
                });
                part.appendChild(dl);
            } else if (items.length) {
                var ul = el('ul');
                items.forEach(function (item) { ul.appendChild(el('li', '', item)); });
                part.appendChild(ul);
            } else {
                part.appendChild(el('p', 'is-none', w.none));
            }
            box!.appendChild(part);
        });
    };

    var go = function (root: Element, n: number) {
        var steps = stepsOf(root);
        n = Math.max(0, Math.min(n, steps.length - 1));
        var rail = railOf(root)!;
        var reached = Math.max(n, parseInt(rail.getAttribute('data-rpos-wiz-reached') || '0', 10));
        rail.setAttribute('data-rpos-wiz-reached', String(reached));
        each(steps, function (step, i) { step.hidden = i !== n; });
        each(rail.querySelectorAll(':scope > li'), function (li, i) {
            li.classList.toggle('is-on', i === n);
            li.classList.toggle('is-done', i !== n && i <= reached);
            if (i === n) { li.setAttribute('aria-current', 'step'); } else { li.removeAttribute('aria-current'); }
            var button = li.querySelector('button');
            if (button) { button.disabled = i > reached; }
        });
        var w = wordsOf(root);
        var last = n === steps.length - 1;
        var title = root.querySelector<HTMLElement>('[data-rpos-wiz-title]');
        if (title) {
            title.textContent = '';
            title.appendChild(el('span', '', (w.of || '').replace('{n}', String(n + 1))));
            title.appendChild(document.createTextNode(' ' + stepName(root, n)));
        }
        if (last) { review(root); }
        root.setAttribute('data-rpos-dialog-default', last ? 'submit' : 'next');
        var spec = root.querySelector('[data-rpos-dialog-buttons]');
        if (spec) {
            var buttons: WizButton[] = [];
            if (n > 0) { buttons.push({ id: 'back', label: w.back, icon: 'chevron-left', css: 'btn btn-default' }); }
            buttons.push(last ? { id: 'submit', label: w.save, icon: 'save', css: 'btn btn-primary' } : { id: 'next', label: w.next, icon: 'chevron-right', css: 'btn btn-primary' });
            spec.setAttribute('data-rpos-dialog-buttons', JSON.stringify(buttons));
            if (window.rposDialogFooter) { window.rposDialogFooter(); }
        }
        if (rail.scrollIntoView) { rail.scrollIntoView({ block: 'nearest' }); }
        if (title && title.focus) { title.focus({ preventScroll: true }); }
    };

    // the problems the check found from this step back: marked on their fields, listed in the error box
    var showProblems = function (root: Element, problems: WizProblem[]) {
        var form = root.querySelector('form')!;
        var names = namesOf(root);
        var at = atOf(root);
        each(stepsOf(root), function (step, i) {
            if (i > at) { return; }
            each(step.querySelectorAll('.has-error'), function (row) { row.classList.remove('has-error'); });
            if (step.matches('[data-rpos-perms] *')) { step.closest('[data-rpos-perms]')!.classList.remove('has-error'); }
        });
        var list = root.querySelector<HTMLElement>('#error_message_box');
        if (list) { list.textContent = ''; }
        var seen: Record<string, boolean> = {};
        problems.forEach(function (problem) {
            var field = problem.field === 'grants' ? null : form.querySelector('[name="' + problem.field + '"]');
            var row = field ? field.closest('.form-group') : null;
            if (row) { row.classList.add('has-error'); }
            if (problem.field === 'grants') { root.querySelector('[data-rpos-perms]')!.classList.add('has-error'); }
            if (list && !seen[problem.message]) {
                seen[problem.message] = true;
                var label = el('label', 'has-error', problem.message);
                if (field && field.id) { label.htmlFor = field.id; }
                var li = el('li');
                li.appendChild(label);
                list.appendChild(li);
            }
        });
        if (list) { list.hidden = problems.length === 0; }
        if (problems.length) {
            var first = Math.min.apply(null, problems.map(function (p) { var i = names.indexOf(p.step); return i < 0 ? at : i; }));
            if (first !== at) { go(root, first); }
        }
    };

    var next = function (root: Element) {
        if (root.hasAttribute('data-rpos-wiz-busy')) { return; }
        var form = root.querySelector('form')!;
        var at = atOf(root);
        var names = namesOf(root);
        var d = document.getElementById('rpos-dialog');
        root.setAttribute('data-rpos-wiz-busy', '');
        if (d) { d.classList.add('htmx-request'); }
        var done = function () {
            root.removeAttribute('data-rpos-wiz-busy');
            if (d) { d.classList.remove('htmx-request'); }
        };
        var request = window.fetch ? window.fetch(root.getAttribute('data-rpos-wiz-check')!, {
            method: 'POST', body: new FormData(form), credentials: 'same-origin', headers: { 'HX-Request': 'true' }
        }) : Promise.reject(new Error('no fetch'));
        request.then(function (response): Promise<WizCheck> {
            if (!response.ok) { throw new Error('check ' + response.status); }
            return response.json();
        }).then(function (data) {
            done();
            var problems = (data && data.errors || []).filter(function (p) {
                var after = names.indexOf(p.after);
                return after !== -1 && after <= at;
            });
            showProblems(root, problems);
            if (!problems.length) { go(root, at + 1); }
        }, function () {
            done();
            go(root, at + 1);
        });
    };

    document.addEventListener('rpos-dialog-action', function (event) {
        var root = wizard(event.target as Element);
        if (!root) { return; }
        var action = (event as CustomEvent<DialogActionDetail>).detail && (event as CustomEvent<DialogActionDetail>).detail.action;
        var last = atOf(root) === stepsOf(root).length - 1;
        if (action === 'back') { event.preventDefault(); go(root, atOf(root) - 1); return; }
        // Next, or a Save pressed before the last step (Enter with an older default): the step is checked first
        if (action === 'next' || (action === 'submit' && !last)) { event.preventDefault(); next(root); }
    });

    document.addEventListener('click', function (event) {
        var button = event.target && (event.target as Element).closest ? (event.target as Element).closest<HTMLButtonElement>('[data-rpos-wiz-go]') : null;
        var root = wizard(button);
        if (!root || button!.disabled) { return; }
        go(root, parseInt(button!.getAttribute('data-rpos-wiz-go')!, 10));
    });

    // a password typed, kept when Save sends the form back with a problem elsewhere (the server never sends it back)
    var typed: [string, string] | null = null;
    document.addEventListener('htmx:beforeSwap', function (event) {
        var target = event.detail && event.detail.target;
        typed = null;
        if (!target || !target.hasAttribute || !target.hasAttribute('data-rpos-wiz')) { return; }
        var password = target.querySelector<HTMLInputElement>('#password');
        var repeat = target.querySelector<HTMLInputElement>('#repeat_password');
        if (password && password.value !== '') { typed = [password.value, repeat ? repeat.value : '']; }
    });
    document.addEventListener('htmx:load', function (event) {
        var root = event.detail && event.detail.elt;
        if (!root || !root.matches || !root.matches('[data-rpos-wiz]')) { return; }
        if (typed) {
            var password = root.querySelector<HTMLInputElement>('#password');
            var repeat = root.querySelector<HTMLInputElement>('#repeat_password');
            var wrong = root.querySelector('.has-error #password, .has-error #repeat_password');
            if (password && repeat && !wrong && password.value === '') { password.value = typed[0]; repeat.value = typed[1]; }
            typed = null;
        }
        if (atOf(root) === stepsOf(root).length - 1) { review(root); }
    });
})();

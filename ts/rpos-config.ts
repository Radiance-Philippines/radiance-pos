/*
 * Settings (modules/config), the page's behaviour, plain ES2015 (the Windows 7 cashier PCs run Chrome 109):
 * - toasts: a save answers with HX-Trigger {"rpos-toast": {message, type}}, drawn by the one toast system (Sinag says
 *   it at the top centre, public/js/rpos-toast.js, #108); a refused request too;
 * - the (i) tooltips, on hover, focus and tap;
 * - each tab's enable / disable rules (reCAPTCHA keys, destination-based tax, invoices and work orders, the mail
 *   protocol, rewards, tables, jsPrintSetup) and, just before a save, the disabled fields enabled so they are sent;
 * - a checkbox's hidden "off" twin follows it (a disabled box posts nothing, so its value is kept);
 * - the repeating rows' + / − (stock locations, rewards, tables), the logo picker, the file-type picker, the barcode
 *   format tags, the number locale example and the Mailchimp key check;
 * - the BIR sections (#89): what applies follows the VAT registration, the TIN line as BIR documents print it, and a
 *   field in a closed section (Advanced) is opened before it is shown.
 */
// jsPrintSetup: Firefox's print add-on, on a PC that has it (the receipt's printers, margins and silent printing)
declare var window: Window & typeof globalThis & { jsPrintSetup?: { getPrintersList(): string } };

/** A form's field as the rules use it */
type ConfigField = HTMLInputElement | HTMLSelectElement | HTMLTextAreaElement | HTMLButtonElement;
/** A Settings form (form[data-rpos-config-form]), set up once */
interface ConfigForm extends HTMLFormElement {
	rposReady?: boolean;
}
/** The repeating rows ([data-rpos-rows]): how many there have been, for the next copy's number */
interface ConfigRows extends HTMLElement {
	rposCount?: number;
}
/** A form's own rules (rules, by the form's id): set up once, enable / disable (again on each change), just before a save */
interface ConfigRule {
	init?: (form: HTMLFormElement) => void;
	apply?: (form: HTMLFormElement, changed?: ConfigField) => void;
	before?: (form: HTMLFormElement) => void;
}
/** config/check_number_locale's answer (modules/config/lib/NumberLocale::check) */
interface NumberLocaleAnswer {
	success: boolean;
	save_number_locale: string;
	number_locale_example: string;
	currency_symbol: string;
	currency_code: string;
}
/** config/check_mailchimp_api_key's answer: the key's lists, id => name (none: []) */
interface MailchimpAnswer {
	success: boolean;
	message: string;
	mailchimp_lists: Record<string, string>;
}
// replace with a number for the text: the count is made its text
interface CountText {
	replace(searchValue: string, replaceValue: string | number): string;
}

(function () {
	'use strict';
	if (window.rposConfig) {
		return;
	}
	window.rposConfig = true;

	var $ = function <E extends Element = Element>(selector: string, root?: ParentNode | null): E | null { return (root || document).querySelector<E>(selector); };
	var $$ = function <E extends Element = Element>(selector: string, root?: ParentNode | null): E[] { return Array.prototype.slice.call((root || document).querySelectorAll(selector)); };

	function csrf() {
		var meta = $('meta[name="csrf-token"]');
		return meta ? meta.getAttribute('content')! : '';
	}

	function page() {
		return document.getElementById('config_page') || document.body;
	}

	// the shop's address (BASE_URL), given by the page
	function url(path: string) {
		return (page().getAttribute('data-rpos-base') || '/').replace(/\/?$/, '/') + path;
	}

	// ------------------------------------------------------------ toasts: the one system's (public/js/rpos-toast.js)
	// It hears the server's "rpos-toast" itself (once; this file listened too and Settings showed two, #108), and says
	// a refused request (the CSRF guard's "This form has expired", a lost connection) in this page's words
	// (#config_page data-rpos-failed). Here only what the page's own scripts say (the Mailchimp key check).
	function toast(message: string, type: string) {
		if (window.rposToast) {
			window.rposToast(message, type);
		}
	}

	// ------------------------------------------------------------ tooltips (Bootstrap's, drawn by radiance-base.css)
	var tip: HTMLDivElement | null = null;
	function showTip(el: Element) {
		hideTip();
		var text = el.getAttribute('data-original-title') || el.getAttribute('title');
		if (!text) {
			return;
		}
		if (el.hasAttribute('title')) {
			el.setAttribute('data-original-title', text);
			el.removeAttribute('title');
		}
		tip = document.createElement('div');
		var place = el.getAttribute('data-placement') || 'right';
		tip.className = 'tooltip in rpos-tooltip ' + place;
		tip.setAttribute('role', 'tooltip');
		var inner = document.createElement('div');
		inner.className = 'tooltip-inner';
		inner.textContent = text;
		tip.appendChild(inner);
		document.body.appendChild(tip);
		var r = el.getBoundingClientRect();
		var w = tip.offsetWidth;
		var h = tip.offsetHeight;
		var left: number;
		var top: number;
		if (place === 'top' || window.innerWidth - r.right < w + 12) {
			left = r.left + r.width / 2 - w / 2;
			top = r.top - h;
			tip.className = tip.className.replace(place, 'top');
			if (top < 0) {
				top = r.bottom;
				tip.className = tip.className.replace('top', 'bottom');
			}
		} else {
			left = r.right;
			top = r.top + r.height / 2 - h / 2;
		}
		left = Math.max(8, Math.min(left, window.innerWidth - w - 8));
		tip.style.left = (left + window.scrollX) + 'px';
		tip.style.top = (top + window.scrollY) + 'px';
	}
	function hideTip() {
		if (tip) {
			tip.remove();
			tip = null;
		}
	}
	document.addEventListener('mouseover', function (e) {
		var el = (e.target as Element).closest && (e.target as Element).closest('#config_page [data-toggle="tooltip"]');
		if (el) {
			showTip(el);
		}
	});
	document.addEventListener('mouseout', function (e) {
		if ((e.target as Element).closest && (e.target as Element).closest('#config_page [data-toggle="tooltip"]')) {
			hideTip();
		}
	});
	document.addEventListener('focusin', function (e) {
		var el = (e.target as Element).closest && (e.target as Element).closest('#config_page [data-toggle="tooltip"]');
		if (el) {
			showTip(el);
		} else {
			hideTip();
		}
	});
	document.addEventListener('focusout', hideTip);
	document.addEventListener('click', function (e) {
		var el = (e.target as Element).closest && (e.target as Element).closest('#config_page .glyphicon[data-toggle="tooltip"]');
		if (el && !el.closest('a')) {
			// a tap on the (i) shows its text (touch has no hover)
			e.preventDefault();
			showTip(el);
		} else if (!el) {
			hideTip();
		}
	});
	window.addEventListener('scroll', hideTip, { passive: true });

	// ------------------------------------------------------------ enable / disable
	function setDisabled(el: ConfigField | null, disabled: boolean) {
		if (!el) {
			return;
		}
		el.disabled = disabled;
		if (el.type === 'checkbox' && el.id) {
			$$<HTMLInputElement>('[data-rpos-off-for="' + el.id + '"]', el.form || document).forEach(function (twin) { twin.disabled = disabled; });
		}
	}
	// a field, or the fields sharing a name (RadioNodeList: a checkbox and its hidden twin)
	function byName(form: HTMLFormElement, name: string) {
		return form.elements.namedItem(name) as ConfigField | RadioNodeList | null;
	}
	function field(form: HTMLFormElement, name: string): ConfigField | null {
		var el = byName(form, name);
		if (el && (el as RadioNodeList).length !== undefined && !(el as ConfigField).tagName) {
			// a checkbox shares its name with its hidden twin: the box itself
			for (var i = 0; i < (el as RadioNodeList).length; i++) {
				if (((el as RadioNodeList)[i] as HTMLInputElement).type !== 'hidden') {
					return (el as RadioNodeList)[i] as HTMLInputElement;
				}
			}
			return (el as RadioNodeList)[0] as HTMLInputElement;
		}
		return el as ConfigField | null;
	}
	function checked(form: HTMLFormElement, name: string) {
		var el = field(form, name);
		return !!(el && (el as HTMLInputElement).checked);
	}

	var rules: Record<string, ConfigRule> = {
		// general_config.php: the reCAPTCHA keys are required while reCAPTCHA is on (otherwise they stay editable)
		general_config_form: {
			apply: function (form) {
				var on = checked(form, 'gcaptcha_enable');
				['gcaptcha_site_key', 'gcaptcha_secret_key'].forEach(function (name) {
					var el = field(form, name);
					if (el) {
						el.classList.toggle('required', on);
					}
				});
				$$('#config_gcaptcha_site_key, #config_gcaptcha_secret_key', form).forEach(function (label) { label.classList.toggle('required', on); });
			}
		},
		// tax_config.php: destination-based tax uses the default code / category / jurisdiction instead of the rates
		tax_config_form: {
			apply: function (form) {
				var dest = checked(form, 'use_destination_based_tax');
				['default_tax_code', 'default_tax_category', 'default_tax_jurisdiction'].forEach(function (name) { setDisabled(field(form, name), !dest); });
				['tax_included', 'default_tax_1_rate', 'default_tax_1_name', 'default_tax_2_rate', 'default_tax_2_name'].forEach(function (name) { setDisabled(field(form, name), dest); });
			}
		},
		// invoice_config.php: invoicing off disables its fields and unticks work orders; work orders gate their own
		invoice_config_form: {
			apply: function (form, changed) {
				var invoice = checked(form, 'invoice_enable');
				var all = ['sales_invoice_format', 'recv_invoice_format', 'invoice_default_comments', 'invoice_email_message', 'invoice_type', 'sales_quote_format', 'line_sequence', 'last_used_invoice_number', 'last_used_quote_number', 'quote_default_comments', 'work_order_enable', 'work_order_format', 'last_used_work_order_number'];
				all.forEach(function (name) { setDisabled(field(form, name), !invoice); });
				if (invoice) {
					var wo = checked(form, 'work_order_enable');
					['work_order_format', 'last_used_work_order_number'].forEach(function (name) { setDisabled(field(form, name), !wo); });
				} else if (changed && changed.name === 'invoice_enable') {
					(field(form, 'work_order_enable') as HTMLInputElement).checked = false;
				}
			},
			before: function (form) {
				['sales_invoice_format', 'sales_quote_format', 'recv_invoice_format', 'invoice_default_comments', 'invoice_email_message', 'last_used_invoice_number', 'last_used_quote_number', 'quote_default_comments', 'work_order_enable', 'work_order_format', 'last_used_work_order_number'].forEach(function (name) { setDisabled(field(form, name), false); });
			}
		},
		// email_config.php: sendmail uses its path, smtp its server fields, mail neither
		email_config_form: {
			apply: function (form) {
				var protocol = field(form, 'protocol')!.value;
				setDisabled(field(form, 'mailpath'), protocol !== 'sendmail');
				['smtp_host', 'smtp_user', 'smtp_pass', 'smtp_port', 'smtp_timeout', 'smtp_crypto'].forEach(function (name) { setDisabled(field(form, name), protocol !== 'smtp'); });
			},
			before: function (form) {
				['mailpath', 'smtp_host', 'smtp_user', 'smtp_pass', 'smtp_port', 'smtp_timeout', 'smtp_crypto'].forEach(function (name) { setDisabled(field(form, name), false); });
			}
		},
		reward_config_form: {
			apply: function (form) { rowsEnabled(form, 'customer_reward_enable'); },
			before: function (form) {
				$$<HTMLInputElement>('#customer_rewards input', form).forEach(function (el) { el.disabled = false; });
			}
		},
		table_config_form: {
			apply: function (form) { rowsEnabled(form, 'dinner_table_enable'); }
		},
		// receipt_config.php: the printers, margins, header / footer and silent printing need jsPrintSetup
		receipt_config_form: {
			init: function (form) {
				var printers = $$<HTMLSelectElement>('[data-rpos-printer]', form);
				if (window.jsPrintSetup && window.localStorage) {
					var list = (window.jsPrintSetup.getPrintersList() && window.jsPrintSetup.getPrintersList().split(',')) || [];
					printers.forEach(function (select) {
						list.forEach(function (name) { select.add(new Option(name, name)); });
						if (localStorage[select.id]) {
							select.value = localStorage[select.id];
						}
						select.addEventListener('change', function () { localStorage[select.id] = select.value; });
					});
				} else {
					$$<ConfigField>('[data-rpos-jsprint]', form).forEach(function (el) { setDisabled(el, true); });
					printers.forEach(function (select) { select.add(new Option('N/A', 'na')); });
				}
			}
		}
	};

	// rewards / tables: their rows (and + / −) only while the feature is on
	function rowsEnabled(form: HTMLFormElement, flag: string) {
		var on = checked(form, flag);
		var rows = $('[data-rpos-enabled-by="' + flag + '"]', form);
		if (!rows) {
			return;
		}
		$$<HTMLInputElement>('input', rows).forEach(function (el) { el.disabled = !on; });
		$$<HTMLElement>('[data-rpos-add], [data-rpos-remove]', rows).forEach(function (btn) { btn.hidden = !on; });
		if (on) {
			showRemove(rows);
		}
	}

	function init(root: Document | Element) {
		$$<ConfigForm>('form[data-rpos-config-form]', root).forEach(function (form) {
			if (form.rposReady) {
				return;
			}
			form.rposReady = true;
			var rule = rules[form.id];
			if (rule && rule.init) {
				rule.init(form);
			}
			if (rule && rule.apply) {
				rule.apply(form);
				form.addEventListener('change', function (e) { rule.apply!(form, e.target as ConfigField); });
			}
			$$<ConfigRows>('[data-rpos-rows]', form).forEach(function (rows) {
				rows.rposCount = $$('[data-rpos-row]', rows).length;
				if (!rows.hasAttribute('data-rpos-enabled-by')) {
					showRemove(rows);
				}
			});
			if (form.id === 'receipt_config_form' && !window.jsPrintSetup) {
				form.setAttribute('data-rpos-confirm', page().getAttribute('data-rpos-jsprintsetup') || '');
			}
		});
		var active = $('#config_page .tw-tabs > li.active');
		// (an old browser's element may have no scrollIntoView)
		if (active && (active as Partial<Element>).scrollIntoView) {
			$$<HTMLLIElement>('#config_page .tw-tabs > li.active').forEach(function (li) {
				var bar = li.parentNode as HTMLElement;
				if (bar.scrollWidth > bar.clientWidth) {
					bar.scrollLeft = li.offsetLeft - (bar.clientWidth - li.offsetWidth) / 2;
				}
			});
		}
	}

	// ------------------------------------------------------------ before a save
	document.body.addEventListener('htmx:confirm', function (e) {
		var form = e.detail.elt as HTMLFormElement;
		if (!form || form.tagName !== 'FORM' || !form.hasAttribute('data-rpos-config-form')) {
			return;
		}
		var rule = rules[form.id];
		var go = function () {
			if (rule && rule.before) {
				rule.before(form);
			}
			// a checkbox's twin follows it; the new rows are numbered in page order, as their errors name them
			$$<HTMLInputElement>('input[type="checkbox"]', form).forEach(function (box) {
				if (box.id) {
					$$<HTMLInputElement>('[data-rpos-off-for="' + box.id + '"]', form).forEach(function (twin) { twin.disabled = box.disabled; });
				}
			});
			$$('[data-rpos-rows]', form).forEach(function (rows) {
				var n = 0;
				$$('[data-rpos-row]', rows).forEach(function (row) {
					var input = $<HTMLInputElement>('input[name$="_new[]"]', row);
					if (!input) {
						return;
					}
					var base = rows.getAttribute('data-rpos-rows');
					input.id = base + '_new_' + n;
					var label = $('label', row);
					if (label) {
						label.setAttribute('for', input.id);
					}
					var points = $<HTMLInputElement>('input[name="reward_points_new[]"]', row);
					if (points) {
						points.id = base + '_new_' + n + '_points';
					}
					n++;
				});
			});
		};
		var question = form.getAttribute('data-rpos-confirm');
		if (question) {
			e.preventDefault();
			if (window.confirm(question)) {
				go();
				// htmx:confirm's
				e.detail.issueRequest!(true);
			}
			return;
		}
		go();
	});

	document.body.addEventListener('htmx:afterRequest', function (e) {
		var form = e.detail.elt as HTMLFormElement;
		if (form && form.tagName === 'FORM' && rules[form.id] && rules[form.id].apply) {
			rules[form.id].apply!(form);
		}
		// the Time clock switch (#210) not saved: back as it is stored (its toast says why)
		if (form && form.hasAttribute && form.hasAttribute('data-rpos-time-clock-form') && !e.detail.successful) {
			form.reset();
		}
	});

	// ------------------------------------------------------------ errors: the list names its fields; mark their rows
	function markErrors(box: Element) {
		var form = box.closest('form');
		if (!form) {
			return;
		}
		$$('.has-error', form).forEach(function (el) {
			if (el.classList.contains('form-group')) {
				el.classList.remove('has-error');
			}
		});
		var first: Element | null = null;
		$$('label[data-field]', box).forEach(function (label) {
			var el = document.getElementById(label.getAttribute('data-field')!) || field(form!, label.getAttribute('data-field')!);
			var row = el && el.closest ? el.closest('.form-group') : null;
			if (row) {
				row.classList.add('has-error');
				first = first || el;
			}
		});
		if (box.children.length) {
			box.scrollIntoView({ block: 'center', behavior: 'smooth' });
		}
	}

	document.body.addEventListener('htmx:oobAfterSwap', function (e) {
		// fired on the element swapped in (detail.target is the one it replaced)
		var el = e.target as HTMLElement | null;
		if (el && el.classList && el.classList.contains('error_message_box')) {
			markErrors(el);
		}
		if (el && el.hasAttribute && el.hasAttribute('data-rpos-rows')) {
			(el as ConfigRows).rposCount = $$('[data-rpos-row]', el).length;
			var form = el.closest('form');
			if (form && rules[form.id] && rules[form.id].apply) {
				rules[form.id].apply!(form);
			} else {
				showRemove(el);
			}
		}
	});

	document.body.addEventListener('htmx:load', function (e) { init(e.detail.elt); });

	// a tab pill turns active at once; the server's answer redraws the bar anyway
	document.addEventListener('click', function (e) {
		var a = (e.target as Element).closest && (e.target as Element).closest('#config_page .tw-tabs > li > a[hx-get]');
		if (!a) {
			return;
		}
		$$<HTMLLIElement>('li', a.closest('.tw-tabs')).forEach(function (li) { li.classList.toggle('active', li === a!.parentNode); });
	});

	// ------------------------------------------------------------ repeating rows (+ / −)
	function showRemove(rows: Element) {
		var list = $$('[data-rpos-row]', rows);
		var min = parseInt(rows.getAttribute('data-rpos-min') || '1', 10);
		$$<HTMLElement>('[data-rpos-remove]', rows).forEach(function (btn) {
			btn.style.display = list.length > min ? '' : 'none';
		});
	}

	// a saved stock location is archived, never removed (#123): its button opens the page's confirm (a <dialog>)
	document.addEventListener('click', function (e) {
		var open = (e.target as Element).closest && (e.target as Element).closest('[data-rpos-archive-open]');
		if (!open) {
			return;
		}
		var dialog = document.getElementById(open.getAttribute('data-rpos-archive-open')!) as HTMLDialogElement | null;
		if (dialog && typeof dialog.showModal === 'function') {
			dialog.showModal();
		}
	});

	document.addEventListener('click', function (e) {
		var add = (e.target as Element).closest && (e.target as Element).closest('[data-rpos-add]');
		var remove = (e.target as Element).closest && (e.target as Element).closest('[data-rpos-remove]');
		if (!add && !remove) {
			return;
		}
		// add or remove: one of them is there
		var rows = (add || remove)!.closest<ConfigRows>('[data-rpos-rows]');
		var row = (add || remove)!.closest('[data-rpos-row]');
		if (!rows || !row) {
			return;
		}
		if (remove) {
			row.remove();
			showRemove(rows);
			return;
		}
		var base = rows.getAttribute('data-rpos-rows');
		rows.rposCount = (rows.rposCount || $$('[data-rpos-row]', rows).length) + 1;
		var copy = row.cloneNode(true) as Element;
		copy.classList.remove('has-error');
		// a new row is not a saved location: its − (not an Archive)
		copy.removeAttribute('data-rpos-saved');
		$$('[data-rpos-archive-open]', copy).forEach(function (btn) { btn.remove(); });
		var inputs = $$<HTMLInputElement>('input', copy);
		inputs.forEach(function (input, i) {
			var points = i === 1 && base === 'customer_reward';
			input.name = points ? 'reward_points_new[]' : base + '_new[]';
			// rows and its count: just set
			input.id = base + '_new_' + (rows!.rposCount! - 1) + (points ? '_points' : '');
			input.value = '';
			input.disabled = false;
		});
		var label = $('label.rf-label, label.tw-form-label, label.rf-caption-label', copy);
		if (label) {
			label.textContent = rows.getAttribute('data-rpos-label') + ' ' + rows.rposCount;
			label.setAttribute('for', inputs.length ? inputs[0].id : '');
			label.className = 'required tw-form-label tw-col-2';
		}
		row.parentNode!.insertBefore(copy, row.nextSibling);
		showRemove(rows);
		if (inputs.length) {
			inputs[0].focus();
		}
	});

	// ------------------------------------------------------------ the logo (jasny fileinput)
	document.addEventListener('change', function (e) {
		var input = e.target as HTMLInputElement;
		if (input.name === 'company_logo' && input.type === 'file') {
			// the jasny fileinput's parts, all there
			var block = input.closest('.fileinput')!;
			var img = $<HTMLImageElement>('.fileinput-preview img', block)!;
			if (input.files && input.files[0]) {
				if (img.dataset.saved === undefined) {
					img.dataset.saved = img.getAttribute('src') || '';
				}
				img.src = URL.createObjectURL(input.files[0]);
				block.classList.remove('fileinput-new');
				block.classList.add('fileinput-exists');
			}
		}
	});
	document.body.addEventListener('htmx:confirm', function (e) {
		var btn = e.detail.elt;
		if (!btn || !btn.matches || !btn.matches('[data-dismiss="fileinput"]')) {
			return;
		}
		// the jasny fileinput's parts, all there
		var block = btn.closest('.fileinput')!;
		var input = $<HTMLInputElement>('input[type="file"]', block);
		if (input && input.files && input.files.length) {
			// a file only chosen, not saved: just un-choose it
			e.preventDefault();
			input.value = '';
			var img = $<HTMLImageElement>('.fileinput-preview img', block)!;
			img.src = img.dataset.saved || '';
			if (block.getAttribute('data-rpos-logo') !== 'saved') {
				block.classList.remove('fileinput-exists');
				block.classList.add('fileinput-new');
			}
		}
	});

	// ------------------------------------------------------------ file types (bootstrap-select, multiple)
	// a multiple selectpicker: the button opens one column of ticks; a click ticks or unticks a type and the menu stays
	// open; closed, it names the one type chosen, or "3 items selected" (data-selected-text-format "count > 1")
	var MULTI = '#config_page [data-rpos-multiselect]';
	function closeMultis(except: Element | null) {
		$$(MULTI + '.open').forEach(function (multi) {
			if (multi !== except) {
				multi.classList.remove('open');
				$('[data-toggle="dropdown"]', multi)!.setAttribute('aria-expanded', 'false');
			}
		});
	}
	function multiLabel(multi: Element) {
		var chosen: string[] = [];
		$$<HTMLInputElement>('input[type="checkbox"]', multi).forEach(function (box) {
			var item = box.closest('li');
			if (item) {
				item.classList.toggle('selected', box.checked);
			}
			if (box.checked) {
				chosen.push(box.parentElement!.textContent.trim());
			}
		});
		var label = chosen.length === 0 ? multi.getAttribute('data-none')! : (chosen.length === 1 ? chosen[0] : (multi.getAttribute('data-count')! as CountText).replace('{0}', chosen.length));
		var button = $<HTMLElement>('[data-toggle="dropdown"]', multi)!;
		$('.filter-option-inner-inner', multi)!.textContent = label;
		button.title = label;
		button.classList.toggle('bs-placeholder', chosen.length === 0);
	}
	document.addEventListener('click', function (e) {
		var toggle = (e.target as Element).closest && (e.target as Element).closest(MULTI + ' [data-toggle="dropdown"]');
		if (toggle) {
			e.preventDefault();
			var multi = toggle.closest('[data-rpos-multiselect]')!;
			var open = !multi.classList.contains('open');
			closeMultis(multi);
			multi.classList.toggle('open', open);
			toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
			if (open) {
				// bootstrap-select's dropupAuto: upwards when the list does not fit below and there is more room above
				multi.classList.remove('dropup');
				var menu = $<HTMLElement>('.dropdown-menu', multi)!;
				var box = toggle.getBoundingClientRect();
				var below = window.innerHeight - box.bottom;
				if (menu.offsetHeight + 6 > below && box.top > below) {
					multi.classList.add('dropup');
				}
			}
			return;
		}
		if (!((e.target as Element).closest && (e.target as Element).closest(MULTI + ' .dropdown-menu'))) {
			closeMultis(null);
		}
	});
	document.addEventListener('change', function (e) {
		var multi = (e.target as Element).closest && (e.target as Element).closest(MULTI);
		if (multi) {
			multiLabel(multi);
		}
	});
	document.addEventListener('keydown', function (e) {
		if (e.key === 'Escape') {
			closeMultis(null);
		}
	});

	// ------------------------------------------------------------ barcode formats (bootstrap-tagsinput)
	function addTag(box: Element, text: string) {
		text = text.trim();
		if (!text) {
			return;
		}
		var name = box.getAttribute('data-rpos-tags')!;
		var exists = $$<HTMLInputElement>('input[type="hidden"]', box).some(function (h) { return h.value === text; });
		if (exists) {
			return;
		}
		var tag = document.createElement('span');
		tag.className = 'tag label label-info';
		tag.appendChild(document.createTextNode(text));
		var hidden = document.createElement('input');
		hidden.type = 'hidden';
		hidden.name = name;
		hidden.value = text;
		tag.appendChild(hidden);
		var x = document.createElement('span');
		x.setAttribute('data-role', 'remove');
		x.setAttribute('role', 'button');
		x.setAttribute('tabindex', '0');
		x.setAttribute('aria-label', '×');
		tag.appendChild(x);
		box.insertBefore(tag, $('input[type="text"]', box));
	}
	document.addEventListener('keydown', function (e) {
		var box = (e.target as Element).closest && (e.target as Element).closest('[data-rpos-tags]');
		if (!box) {
			return;
		}
		// a tag's x: its tag goes
		if ((e.target as Element).matches('[data-role="remove"]') && (e.key === 'Enter' || e.key === ' ')) {
			e.preventDefault();
			((e.target as Element).parentNode as Element).remove();
			return;
		}
		if ((e.target as HTMLInputElement).type !== 'text') {
			return;
		}
		if (e.key === 'Enter') {
			e.preventDefault();
			addTag(box, (e.target as HTMLInputElement).value);
			(e.target as HTMLInputElement).value = '';
		} else if (e.key === 'Backspace' && (e.target as HTMLInputElement).value === '') {
			var tags = $$('.tag', box);
			if (tags.length) {
				tags[tags.length - 1].remove();
			}
		}
	});
	document.addEventListener('focusout', function (e) {
		var box = (e.target as Element).closest && (e.target as Element).closest('[data-rpos-tags]');
		if (box && (e.target as HTMLInputElement).type === 'text' && (e.target as HTMLInputElement).value) {
			addTag(box, (e.target as HTMLInputElement).value);
			(e.target as HTMLInputElement).value = '';
		}
	});
	document.addEventListener('click', function (e) {
		var x = (e.target as Element).closest && (e.target as Element).closest('[data-rpos-tags] [data-role="remove"]');
		if (x) {
			(x.parentNode as Element).remove();
			return;
		}
		var box = (e.target as Element).closest && (e.target as Element).closest('[data-rpos-tags]');
		if (box && e.target === box) {
			$<HTMLInputElement>('input[type="text"]', box)!.focus();
		}
	});

	// a loading state while a JSON call runs (public/js/rpos-motion.js; nothing when it is missing)
	function pendingOf(el: Element | null, name: string) {
		return window.rposMotion && el ? window.rposMotion.pending(el, name) : function () {};
	}

	// ------------------------------------------------------------ JSON calls
	function post<T>(path: string, data: Record<string, string>): Promise<T> {
		var body = new URLSearchParams();
		Object.keys(data).forEach(function (k) { body.append(k, data[k]); });
		body.append('csrf_token', csrf());
		return fetch(url(path), {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'X-CSRF-Token': csrf(), 'Content-Type': 'application/x-www-form-urlencoded' },
			body: body.toString()
		}).then(function (r) {
			if (!r.ok) {
				// Error makes the status its message ("500")
				throw new Error(r.status as unknown as string);
			}
			return r.json();
		});
	}

	// locale_config.php: the example (and, for a new locale, its currency) follows the locale and the symbols
	document.addEventListener('change', function (e) {
		var form = (e.target as HTMLInputElement).form;
		if (!form || form.id !== 'locale_config_form' || ['number_locale', 'currency_symbol', 'currency_code', 'thousands_separator'].indexOf((e.target as HTMLInputElement).name) < 0) {
			return;
		}
		// the example is worked out again on the server: it shimmers until it comes (public/js/rpos-motion.js)
		var stop = pendingOf($('#number_locale_example'), 'rpos-pending-text');
		// locale_config.php's fields, all there
		post<NumberLocaleAnswer>('config/check_number_locale', {
			number_locale: field(form, 'number_locale')!.value,
			save_number_locale: byName(form, 'save_number_locale')!.value,
			currency_symbol: field(form, 'currency_symbol')!.value,
			currency_code: field(form, 'currency_code')!.value,
			thousands_separator: checked(form, 'thousands_separator') ? 'true' : 'false'
		}).then(function (r) {
			byName(form!, 'save_number_locale')!.value = r.save_number_locale;
			$('#number_locale_example')!.textContent = '  ' + r.number_locale_example;
			field(form!, 'currency_symbol')!.value = r.currency_symbol;
			field(form!, 'currency_code')!.value = r.currency_code;
			field(form!, 'number_locale')!.closest('.form-group')!.classList.toggle('has-error', !r.success);
			stop();
		}).catch(stop);
	});

	// integrations_config.php: a typed Mailchimp key fetches its lists
	document.addEventListener('change', function (e) {
		if (!(e.target as Element).hasAttribute || !(e.target as Element).hasAttribute('data-rpos-mailchimp-key')) {
			return;
		}
		// the key's field, in integrations_config.php's form with its list
		var form = (e.target as HTMLInputElement).form!;
		// the key's lists, asked of Mailchimp: a bar in the list field until they come
		var stop = pendingOf(field(form, 'mailchimp_list_id'), 'rpos-pending-field');
		post<MailchimpAnswer>('config/check_mailchimp_api_key', { mailchimp_api_key: (e.target as HTMLInputElement).value }).then(function (r) {
			stop();
			toast(r.message, r.success ? 'success' : 'danger');
			var select = field(form, 'mailchimp_list_id') as HTMLSelectElement;
			select.innerHTML = '';
			Object.keys(r.mailchimp_lists || {}).forEach(function (id) { select.add(new Option(r.mailchimp_lists[id], id)); });
			select.selectedIndex = 0;
		}).catch(stop);
	});

	// discount type toggle (bootstrap-toggle): the label shows ₱ when ticked, % when not
	document.addEventListener('change', function (e) {
		if ((e.target as Element).hasAttribute && (e.target as Element).hasAttribute('data-rpos-discount-toggle')) {
			(e.target as Element).closest('.rpos-toggle')!.classList.toggle('off', !(e.target as HTMLInputElement).checked);
		}
	});

	// ------------------------------------------------------------ the BIR sections (#89, views/sections)
	// what applies follows the VAT registration chosen (VAT-registered / non-VAT / not set); a hidden block's fields are
	// still posted, so they keep their values
	function vatShows(form: Element) {
		var status = $<HTMLSelectElement>('[data-rpos-vat-status]', form);
		if (!status) {
			return;
		}
		$$<HTMLElement>('[data-rpos-vat-shows]', form).forEach(function (block) {
			block.hidden = block.getAttribute('data-rpos-vat-shows') !== status!.value;
		});
	}
	// the TIN line BIR documents print, as Bir_shop::tin_label() / tin() write it: "VAT REG TIN 123-456-789-00000"
	function tinLine(form: Element) {
		var out = $('[data-rpos-tin-line]', form);
		var tin = $<HTMLInputElement>('[data-rpos-tin]', form);
		if (!out || !tin) {
			return;
		}
		// the line is in its preview (bir_business.php)
		var preview = out.closest('[data-rpos-tin-preview]')!;
		var status = $<HTMLSelectElement>('[data-rpos-vat-status]', form);
		var branchField = $<HTMLInputElement>('[data-rpos-tin-branch]', form);
		var digits = tin.value.replace(/\D/g, '');
		var text = tin.value.trim();
		if (digits.length >= 9) {
			var rest = (branchField ? branchField.value.replace(/\D/g, '') : '') || digits.slice(9);
			text = digits.slice(0, 3) + '-' + digits.slice(3, 6) + '-' + digits.slice(6, 9) + (rest ? '-' + ('00000' + rest.slice(-5)).slice(-5) : '');
		}
		var label = !status || status.value === '' ? preview.getAttribute('data-rpos-none')
			: (status.value === 'non_vat' ? preview.getAttribute('data-rpos-non-vat') : preview.getAttribute('data-rpos-vat'));
		out.textContent = text === '' ? '—' : label + ' ' + text;
	}
	document.addEventListener('input', function (e) {
		var el = e.target as HTMLInputElement;
		if (el.form && el.matches && el.matches('[data-rpos-tin], [data-rpos-tin-branch]')) {
			tinLine(el.form);
		}
	});
	document.addEventListener('change', function (e) {
		var el = e.target as HTMLInputElement;
		if (el.form && el.matches && el.matches('[data-rpos-vat-status]')) {
			vatShows(el.form);
			tinLine(el.form);
		}
	});
	// a field inside a closed section (Advanced) is opened before it is shown: "Go to the field", and a refused save
	function reveal(el: Element | null) {
		for (var node = el && el.parentNode; node && node !== document; node = node.parentNode) {
			if ((node as Element).tagName === 'DETAILS' && !(node as HTMLDetailsElement).open) {
				(node as HTMLDetailsElement).open = true;
			}
		}
	}
	document.addEventListener('click', function (e) {
		var go = (e.target as Element).closest && (e.target as Element).closest('[data-rpos-go]');
		if (!go) {
			return;
		}
		var target = document.getElementById(go.getAttribute('data-rpos-go')!);
		if (!target) {
			return;
		}
		e.preventDefault();
		reveal(target);
		target.scrollIntoView({ block: 'center', behavior: 'smooth' });
		target.focus({ preventScroll: true });
	});
	document.body.addEventListener('htmx:oobAfterSwap', function (e) {
		var el = e.target as Element | null;
		if (el && el.classList && el.classList.contains('error_message_box')) {
			$$('label[data-field]', el).forEach(function (label) { reveal(document.getElementById(label.getAttribute('data-field')!)); });
		}
	});
	function sections(root: Document | Element) {
		$$<HTMLFormElement>('form[data-rpos-config-form]', root).forEach(function (form) {
			vatShows(form);
			tinLine(form);
		});
	}
	document.body.addEventListener('htmx:load', function (e) { sections(e.detail.elt); });

	// ------------------------------------------------------------ the receipt's Return policy (#414, Form::return_policy)
	// the own-text box only on "Own text"; the preview line follows the choice and the typed text; a gentle warning (never
	// a block) on "no return" + "no exchange" together (RA 7394; the same test as Radiance\ReturnPolicy::is_illegal_wording)
	function illegalPolicy(text: string): boolean {
		var t = text.toLowerCase();
		return (/\bno\s+returns?\b/.test(t) && /\bno\s+exchanges?\b/.test(t)) || (/walang\s+(balik|ibalik|return)/.test(t) && /walang\s+(palit|exchange)/.test(t));
	}
	function returnPolicy(root: ParentNode) {
		var select = $<HTMLSelectElement>('[data-rpos-retpol]', root);
		if (!select) {
			return;
		}
		var form: ParentNode = select.form || document;
		var own = $<HTMLElement>('[data-rpos-retpol-own]', form);
		var box = $<HTMLTextAreaElement>('#return_policy_custom', form);
		var text = $<HTMLElement>('[data-rpos-retpol-text]', form);
		var english = $<HTMLElement>('[data-rpos-retpol-english]', form);
		var englishText = $<HTMLElement>('[data-rpos-retpol-english-text]', form);
		var warn = $<HTMLElement>('[data-rpos-retpol-warn]', form);
		var custom = select.value === 'custom';
		var option = select.options[select.selectedIndex];
		var shown = custom ? (box ? box.value : '') : (option.getAttribute('data-text') || '');
		if (own) { own.hidden = !custom; }
		if (text) { text.textContent = shown !== '' ? shown : (select.getAttribute('data-rpos-retpol') || ''); }
		if (english && englishText) {
			var en = custom ? '' : (option.getAttribute('data-en') || '');
			englishText.textContent = en;
			english.hidden = en === '' || en === shown;
		}
		if (warn) { warn.hidden = !(custom && box && illegalPolicy(box.value)); }
	}
	document.addEventListener('change', function (e) { var t = e.target as Element; if (t.closest && t.closest('[data-rpos-retpol], #return_policy_custom')) { returnPolicy(document); } });
	document.addEventListener('input', function (e) { if ((e.target as Element).id === 'return_policy_custom') { returnPolicy(document); } });
	document.body.addEventListener('htmx:load', function (e) { returnPolicy(e.detail.elt); });

	// now and on every page swapped in (#222, public/js/rpos-boost.js; a page without it: once, at load)
	(window.rposPage || function (fn) { if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', function () { fn(document); }); } else { fn(document); } })(function (root) { init(root); sections(root); });
})();

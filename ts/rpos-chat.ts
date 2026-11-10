/*
 * The live notices and the staff chat in the page (#31, #32), on the events rpos-live.js dispatches:
 * - "notice": the Notice badge takes the server's number; a new notice shows a toast that opens the board; an open
 *   board and the Home page's notices panel load again;
 * - "chat": the Chat badge; the open conversation gets the new messages (the server marks them read), the list its
 *   numbers; with the chat closed, a toast that opens that conversation; a message that "@"s the person (#69) says
 *   "<name> mentioned you", even with the chat open on another conversation;
 * - "badge": a read on another tab or device, the numbers only.
 * And the Chat dialog itself: one pane after the other on a phone, Enter sends (Shift+Enter: a new line), messages
 * sent one after another in order however fast they are typed, the view kept at the bottom while the person is there.
 */
(function () {
    'use strict';
    /** What the chat reads of the page's rpos-live meta (modules/templates/Templates.php): {} on a page without it */
    interface ChatLiveConfig {
        /** the person signed in (a number, read with parseInt) */
        me?: number | string;
        notice_list?: string;
        notice_panel?: string;
        /** "%1": the notice's title, the sender's name */
        labels?: { notice?: string; mentioned?: string };
    }
    /** The top bar's numbers (core/Badges::counts): with each live event, and a response's HX-Trigger rpos-badges */
    interface ChatBadges {
        notice?: number;
        chat?: number;
    }
    /** A "chat" live event's data (Chat_store::send): the new message, in short */
    interface ChatLiveData {
        thread_id: number;
        message_id: number;
        /** the sender (a number, read with parseInt) */
        from: number | string;
        name: string;
        /** the first words, or what the message carries */
        body: string;
        /** the conversation's kind: "location" for a branch's channel */
        kind: string;
        /** the branch's name, for a branch's channel */
        branch: string;
        files: number;
        /** the people the message "@"s (numbers, read with parseInt) */
        mentioned: (number | string)[];
        badge: ChatBadges;
    }
    /** A "notice" live event's data (Notice_store and the modules that post one) */
    interface NoticeLiveData {
        notice_id: number;
        title?: string;
        /** a notice new to the person (false: one changed) */
        new?: boolean;
        removed?: boolean;
        badge: ChatBadges;
    }
    /** A person in the conversation (the compose box's data-people): online state from rpos:presence */
    interface ChatPerson {
        /** 0: "@everyone" in a branch's channel */
        id: number;
        name: string;
        alias?: string;
        /** "@everyone"'s own line */
        sub?: string;
        on?: boolean;
        seen?: string;
    }
    /** A record found after "#" (chat/mention, Chat_mentions::search): it rides in the tray */
    interface RecordMention {
        key: string;
        kind: 'item' | 'sale' | 'receiving';
        group: string;
        title: string;
        sub: string;
        id?: undefined;
        on?: undefined;
        seen?: undefined;
    }
    /** A person found after "@": their name goes into the text */
    interface PersonMention {
        key: string;
        kind: 'person';
        id: number;
        group: string;
        title: string;
        sub: string;
        on: boolean;
        /** sub is their "Active 5 min ago" */
        seen: boolean;
    }
    type MentionItem = RecordMention | PersonMention;
    interface MentionResults {
        results: RecordMention[];
    }
    /** A file picked, pasted or dropped; thumb: a picture's object URL */
    interface TrayFile {
        file: File;
        name: string;
        size: number;
        thumb: string | null;
    }
    interface Tray {
        files: TrayFile[];
        mentions: RecordMention[];
        people: { id: number; name: string }[];
    }
    interface MentionState {
        open: boolean;
        /** where the "#" or "@" is in the text */
        start: number;
        items: MentionItem[];
        active: number;
        timer: number | null;
        seq: number;
        box: HTMLTextAreaElement | null;
        mode: '#' | '@';
    }
    /** The compose form, with its people read once */
    type ComposeForm = HTMLFormElement & { _rposPeople?: ChatPerson[] };
    /** A picture's box (a div) or a document's (a dialog): only the dialog has open and close */
    type ViewerBox = HTMLElement & { open?: boolean; close?: () => void };
    /** htmx lowercases the verb it is given; its types list only the lowercase ones */
    type HtmxVerb = Parameters<typeof htmx.ajax>[0];
    /** What the preview frame (rpos-chat-preview.js) posts to the chat */
    interface FrameMessage {
        rpos: 'preview-ready' | 'preview-drawn' | 'preview-esc';
        token: string;
    }

    var meta = document.querySelector('meta[name="rpos-live"]');
    var cfg: ChatLiveConfig = {};
    try { cfg = JSON.parse((meta && meta.getAttribute('content')) || '{}') || {}; } catch (e) { cfg = {}; }
    var labels = cfg.labels || {};
    var me = parseInt(cfg.me as string, 10) || 0;
    var pendingThread: number | null | undefined = null;
    var deferredFetch = false;

    var $ = function <T extends Element = Element>(sel: string, root?: ParentNode | null) { return (root || document).querySelector<T>(sel); };
    // a button's leading icon, then its words (public/css/rpos-icons.css)
    var iconLabel = function (el: Element, name: string, text: string) {
        var i = document.createElement('span');
        i.className = 'glyphicon glyphicon-' + name + ' rpos-icon';
        i.setAttribute('aria-hidden', 'true');
        el.appendChild(i);
        el.appendChild(document.createTextNode(text));
    };
    var dialog = function () { return document.getElementById('rpos-dialog') as HTMLDialogElement | null; };
    var chat = function () { var d = dialog(); return d && d.open ? $('[data-rpos-chat]', d) : null; };
    var pane = function () { return $('#rpos-chat-messages'); };
    var toast = function (message: string | null, type: string, open?: string | (() => void)) { document.dispatchEvent(new CustomEvent<RposToastDetail>('rpos-toast', { detail: { message: message, type: type, open: open } })); };
    var csrf = function () { var m = $('meta[name="csrf-token"]'); return m ? m.getAttribute('content')! : ''; };

    var badges = function (b: ChatBadges | undefined) {
        if (!b || !window.rposLive) { return; }
        if (b.notice !== undefined) { window.rposLive.badge('[data-rpos-badge="notice"]', b.notice); }
        if (b.chat !== undefined) { window.rposLive.badge('[data-rpos-badge="chat"]', b.chat); }
    };

    // a response's own numbers (HX-Trigger rpos-badges): htmx dispatches them, a fetch() reads its header here
    document.addEventListener('rpos-badges', function (e) { badges((e as CustomEvent<ChatBadges>).detail); });
    var headerBadges = function (r: Response) {
        try { badges((JSON.parse(r.headers.get('HX-Trigger') || '{}') || {})['rpos-badges']); } catch (e) {}
    };

    // ---------------------------------------------------------------- the dialog's shape
    var shape = function () {
        var d = dialog();
        if (!d) { return; }
        var c = $('[data-rpos-chat]', d);
        d.classList.toggle('rpos-dialog-chat', !!c);
        if (c && pendingThread) {
            var id = pendingThread;
            pendingThread = null;
            openThread('t' + id);
        }
    };

    var openThread = function (key: string) {
        var c = chat();
        if (!c || !window.htmx) { return; }
        htmx.ajax('GET' as HtmxVerb, c.getAttribute('data-open-base') + key, { target: '#rpos-chat-thread', swap: 'innerHTML' });
    };

    var nearBottom = function (el: Element) { return el.scrollHeight - el.scrollTop - el.clientHeight < 90; };
    var toBottom = function (el: Element | null) { if (el) { el.scrollTop = el.scrollHeight; } };

    // after any change: one copy of each message, one day line per day, the name only above a run, the newest id
    var tidy = function (el: Element | null) {
        if (!el) { return; }
        var seen: Record<string, boolean> = {};
        var day: string | null = '';
        var by: string | null = '';
        // parseInt(null) is NaN: a missing number counts as 0 (the ! at each such parseInt)
        var last = parseInt(el.getAttribute('data-last')!, 10) || 0;
        Array.prototype.slice.call(el.children).forEach(function (node: Element) {
            if (node.classList.contains('rpos-chat-day')) {
                var d = node.getAttribute('data-day');
                if (d === day) { node.remove(); return; }
                day = d;
                by = '';
                return;
            }
            if (!node.classList.contains('rpos-chat-msg')) { return; }
            var id = node.getAttribute('data-id')!;
            if (seen[id]) { node.remove(); return; }
            seen[id] = true;
            if (node.getAttribute('data-day') !== day) {
                day = node.getAttribute('data-day');
                by = '';
            }
            node.classList.toggle('is-cont', node.getAttribute('data-by') === by);
            by = node.getAttribute('data-by');
            last = Math.max(last, parseInt(id, 10) || 0);
        });
        el.setAttribute('data-last', String(last));
        var after = $<HTMLInputElement>('[data-rpos-chat-after]');
        if (after) { after.value = String(last); }
        if (Object.keys(seen).length) {
            var empty = $('[data-rpos-chat-empty]', el);
            if (empty) { empty.remove(); }
        }
    };

    var append = function (el: Element | null, html: string, force: boolean) {
        if (!el || !html) { return; }
        var stick = force || nearBottom(el);
        var box = document.createElement('div');
        box.innerHTML = html;
        Array.prototype.slice.call(box.children).forEach(function (n: Element) {
            if (n.classList.contains('rpos-chat-msg')) { n.classList.add('is-new'); }
            el.appendChild(n);
        });
        if (window.htmx) { htmx.process(el); }
        tidy(el);
        if (stick) { toBottom(el); }
    };

    var fetchNew = function () {
        var el = pane();
        if (!el) { return; }
        if (document.hidden) { deferredFetch = true; return; }
        fetch(el.getAttribute('data-messages') + '?after=' + (el.getAttribute('data-last') || '0'), { headers: { 'HX-Request': 'true' }, credentials: 'same-origin' })
            .then(function (r) { if (!r.ok) { return ''; } headerBadges(r); return r.text(); })
            .then(function (html) { append(pane(), html, false); })
            .catch(function () {});
    };

    var refreshList = (function () {
        // null until set: clearTimeout(null) does nothing (hence the ! at clearTimeout)
        var timer: number | null = null;
        var again = function (wait: number) {
            clearTimeout(timer!);
            timer = setTimeout(function () {
                var c = chat();
                var side = $('#rpos-chat-side');
                if (!c || !side || !window.htmx) { return; }
                // someone choosing a person in the box above the list: drawn again once they are done
                var find = $('[data-rpos-chat-new]', side);
                if (find && document.activeElement === find) { again(1500); return; }
                var open = pane() ? pane()!.getAttribute('data-key') : '';
                htmx.ajax('GET' as HtmxVerb, c.getAttribute('data-list') + (open ? '?open=' + encodeURIComponent(open) : ''), { target: '#rpos-chat-side', swap: 'innerHTML' });
            }, wait);
        };
        return function () { again(250); };
    })();

    // ---------------------------------------------------------------- what goes with a message: files and mentions
    // the tray above the box: the files picked (pasted, dropped) and the records mentioned, each with its × (#49, #52);
    // the people picked after "@" are in the text itself (#69), and go with the message while their "@Name" is there
    var tray: Tray = { files: [], mentions: [], people: [] };
    var form = function () { return $<ComposeForm>('[data-rpos-chat-compose]'); };

    var renderTray = function () {
        var f = form();
        var box = f && $<HTMLElement>('[data-rpos-chat-tray]', f);
        if (!box) { return; }
        box.textContent = '';
        var chip = function (label: string, sub: string, thumb: string | null, kind: string, remove: () => void) {
            var c = document.createElement('span');
            c.className = 'rpos-chat-chip is-' + kind;
            if (thumb) {
                var img = document.createElement('img');
                img.src = thumb;
                img.alt = '';
                c.appendChild(img);
            } else {
                var ic = document.createElement('span');
                ic.className = 'rpos-chat-chip-icon';
                ic.textContent = kind === 'item' ? '#' : (kind === 'sale' ? 'POS' : (kind === 'receiving' ? 'RECV' : (label.split('.').pop() || '').toUpperCase().slice(0, 4)));
                c.appendChild(ic);
            }
            var t = document.createElement('span');
            t.className = 'rpos-chat-chip-text';
            var strong = document.createElement('strong');
            strong.textContent = label;
            t.appendChild(strong);
            if (sub) { var small = document.createElement('small'); small.textContent = sub; t.appendChild(small); }
            c.appendChild(t);
            var x = document.createElement('button');
            x.type = 'button';
            x.className = 'rpos-chat-chip-x';
            x.setAttribute('aria-label', (f!.getAttribute('data-msg-remove') || 'Remove') + ' ' + label);
            x.innerHTML = '&times;';
            x.addEventListener('click', function () { remove(); renderTray(); });
            c.appendChild(x);
            box!.appendChild(c);
        };
        tray.files.forEach(function (file, i) {
            chip(file.name, sizeLabel(file.size), file.thumb, 'file', function () { if (file.thumb) { URL.revokeObjectURL(file.thumb); } tray.files.splice(i, 1); });
        });
        tray.mentions.forEach(function (m, i) {
            chip(m.title, m.sub || '', null, m.kind, function () { tray.mentions.splice(i, 1); });
        });
        box.hidden = !tray.files.length && !tray.mentions.length;
    };

    var sizeLabel = function (b: number) { return b >= 1048576 ? (b / 1048576).toFixed(1) + ' MB' : Math.max(1, Math.round(b / 1024)) + ' KB'; };

    var addFiles = function (list: FileList | null | undefined) {
        var f = form();
        if (!f || !list || !list.length) { return; }
        var allowed = (f.getAttribute('data-ext') || '').split(',');
        var max = parseInt(f.getAttribute('data-max-bytes')!, 10) || 10485760;
        var most = parseInt(f.getAttribute('data-max-files')!, 10) || 5;
        Array.prototype.slice.call(list).forEach(function (file: File) {
            var ext = (file.name.split('.').pop() || '').toLowerCase();
            if (!file.name || file.name.indexOf('.') < 0 || allowed.indexOf(ext) < 0) {
                // a pasted screenshot has no name of its own
                if (file.type === 'image/png' && !file.name.match(/\.[a-z0-9]+$/i)) { ext = 'png'; } else { toast(f!.getAttribute('data-msg-type'), 'danger'); return; }
            }
            if (file.size > max) { toast(f!.getAttribute('data-msg-size'), 'danger'); return; }
            if (tray.files.length >= most) { toast(f!.getAttribute('data-msg-count'), 'danger'); return; }
            var named = file;
            if (!file.name || !file.name.match(/\.[a-z0-9]+$/i)) {
                try { named = new File([file], 'screenshot-' + Date.now() + '.png', { type: file.type }); } catch (e) { named = file; }
            }
            tray.files.push({ file: named, name: named.name, size: named.size, thumb: /^image\/(jpeg|png|webp)$/.test(named.type) ? URL.createObjectURL(named) : null });
        });
        renderTray();
    };

    var clearTray = function () {
        tray.files.forEach(function (file) { if (file.thumb) { URL.revokeObjectURL(file.thumb); } });
        tray = { files: [], mentions: [], people: [] };
        renderTray();
    };

    // ---------------------------------------------------------------- sending, in order
    var queue = Promise.resolve();
    var progress = function (f: Element, share: number | null) {
        var bar = f && $<HTMLElement>('[data-rpos-chat-progress]', f);
        if (!bar) { return; }
        bar.hidden = share === null;
        if (share !== null) { (bar.firstElementChild as HTMLElement).style.width = Math.round(share * 100) + '%'; }
    };
    var send = function (f: HTMLFormElement) {
        var box = $<HTMLTextAreaElement>('[data-rpos-chat-body]', f);
        var text = box ? box.value : '';
        var picked = tray;
        if (!text.trim() && !picked.files.length && !picked.mentions.length) { return; }
        box!.value = '';
        grow(box);
        tray = { files: [], mentions: [], people: [] };
        renderTray();
        var url = f.getAttribute('action')!;
        var restore = function () {
            if (box && !box.value) { box.value = text; grow(box); }
            if (!tray.files.length && !tray.mentions.length) { tray = picked; renderTray(); }
        };
        queue = queue.then(function () {
            return new Promise<void>(function (resolve) {
                var el = pane();
                var data = new FormData();
                data.append('body', text);
                data.append('after', el ? (el.getAttribute('data-last') || '0') : '0');
                picked.files.forEach(function (file) { data.append('files[]', file.file, file.name); });
                picked.mentions.forEach(function (m) { data.append('mentions[]', m.key); });
                var lower = text.toLowerCase();
                picked.people.forEach(function (p) { if (lower.indexOf('@' + p.name.toLowerCase()) > -1) { data.append('people[]', String(p.id)); } });
                var xhr = new XMLHttpRequest();
                xhr.open('POST', url);
                xhr.setRequestHeader('X-CSRF-Token', csrf());
                xhr.setRequestHeader('HX-Request', 'true');
                if (picked.files.length) {
                    progress(f, 0);
                    xhr.upload.addEventListener('progress', function (e) { if (e.lengthComputable) { progress(f, e.loaded / e.total); } });
                }
                xhr.addEventListener('load', function () {
                    progress(f, null);
                    if (xhr.status === 204) { resolve(); return; }
                    if (xhr.status < 200 || xhr.status >= 300) {
                        var msg = '';
                        try { msg = (JSON.parse(xhr.getResponseHeader('HX-Trigger') || '{}')['rpos-toast'] || {}).message || ''; } catch (e) { msg = ''; }
                        toast(msg || (dialog() && dialog()!.getAttribute('data-error-label')) || 'Error', 'danger');
                        restore();
                        resolve();
                        return;
                    }
                    picked.files.forEach(function (file) { if (file.thumb) { URL.revokeObjectURL(file.thumb); } });
                    if (pane() && url.indexOf('/' + pane()!.getAttribute('data-thread')) > -1) { append(pane(), xhr.responseText, true); }
                    resolve();
                });
                xhr.addEventListener('error', function () {
                    progress(f, null);
                    toast((dialog() && dialog()!.getAttribute('data-error-label')) || 'Error', 'danger');
                    restore();
                    resolve();
                });
                xhr.send(data);
            });
        });
    };

    var grow = function (box: HTMLTextAreaElement | null) {
        if (!box) { return; }
        box.style.height = 'auto';
        box.style.height = Math.min(box.scrollHeight + 2, 140) + 'px';
    };

    document.addEventListener('submit', function (e) {
        var f = (e.target as Element).closest && (e.target as Element).closest<HTMLFormElement>('[data-rpos-chat-compose]');
        if (!f) { return; }
        e.preventDefault();
        if (mention.open) { mention.pick(); return; }
        send(f);
    });
    document.addEventListener('keydown', function (e) {
        var box = (e.target as Element).closest && (e.target as Element).closest<HTMLTextAreaElement>('[data-rpos-chat-body]');
        if (!box) { return; }
        if (mention.open && mention.key(e)) { return; }
        if (e.key !== 'Enter' || e.shiftKey || e.isComposing) { return; }
        // a phone keyboard's Enter makes a new line; the send button sends
        if (window.matchMedia('(pointer: coarse)').matches) { return; }
        e.preventDefault();
        e.stopPropagation();
        send(box.form!);
    }, true);
    document.addEventListener('input', function (e) {
        if ((e.target as HTMLTextAreaElement).matches && (e.target as HTMLTextAreaElement).matches('[data-rpos-chat-body]')) { grow(e.target as HTMLTextAreaElement); mention.watch(e.target as HTMLTextAreaElement); }
    });
    document.addEventListener('change', function (e) {
        if ((e.target as HTMLInputElement).matches && (e.target as HTMLInputElement).matches('[data-rpos-chat-pick]')) {
            addFiles((e.target as HTMLInputElement).files);
            (e.target as HTMLInputElement).value = '';
        }
    });
    document.addEventListener('paste', function (e) {
        if (!(e.target as Element).closest || !(e.target as Element).closest('[data-rpos-chat-body]')) { return; }
        var files = e.clipboardData && e.clipboardData.files;
        if (files && files.length) { e.preventDefault(); addFiles(files); }
    });
    document.addEventListener('dragover', function (e) {
        var main = (e.target as Element).closest && (e.target as Element).closest('.rpos-chat-main');
        if (!main || !form()) { return; }
        e.preventDefault();
        main.classList.add('is-drop');
    });
    document.addEventListener('dragleave', function (e) {
        var main = (e.target as Element).closest && (e.target as Element).closest('.rpos-chat-main');
        if (main && !main.contains(e.relatedTarget as Node | null)) { main.classList.remove('is-drop'); }
    });
    document.addEventListener('drop', function (e) {
        var main = (e.target as Element).closest && (e.target as Element).closest('.rpos-chat-main');
        if (!main || !form()) { return; }
        e.preventDefault();
        main.classList.remove('is-drop');
        addFiles(e.dataTransfer && e.dataTransfer.files);
    });

    // ---------------------------------------------------------------- mentions: # then a few letters (#52), @ then a name (#69)
    var mention = (function () {
        var state: MentionState = { open: false, start: -1, items: [], active: 0, timer: null, seq: 0, box: null, mode: '#' };
        // the conversation's people (the box's data-people), found here as the name is typed: no request per letter
        var people = function (): ChatPerson[] {
            var f = form();
            if (!f) { return []; }
            if (f._rposPeople === undefined) {
                try { f._rposPeople = JSON.parse(f.getAttribute('data-people') || '[]') || []; } catch (e) { f._rposPeople = []; }
            }
            return f._rposPeople!;
        };
        var findPeople = function (q: string) {
            var f = form();
            var needle = q.toLowerCase();
            var hits = people().filter(function (p) {
                var name = p.name.toLowerCase();
                if (!needle || name.indexOf(needle) === 0 || (p.alias && p.alias.indexOf(needle) === 0)) { return true; }
                return needle.indexOf(' ') < 0 && name.split(/\s+/).some(function (w) { return w.indexOf(needle) === 0; });
            });
            return hits.slice(0, 8).map(function (p): PersonMention {
                // with their green dot and "Active 5 min ago" (#105; "@everyone" keeps its own line)
                return { key: 'person:' + p.id, kind: 'person', id: p.id, group: f!.getAttribute('data-people-group') || '', title: p.name, sub: p.sub || p.seen || '', on: !!p.on, seen: !p.sub && !!p.seen };
            });
        };
        var pop = function () { var f = form(); return f ? $<HTMLElement>('[data-rpos-chat-mention]', f) : null; };
        var close = function () {
            state.open = false;
            state.items = [];
            var p = pop();
            if (p) { p.hidden = true; p.textContent = ''; }
        };
        var draw = function () {
            var p = pop();
            if (!p) { return; }
            p.textContent = '';
            if (!state.items.length) {
                var none = document.createElement('p');
                none.className = 'rpos-chat-mention-none';
                none.textContent = (state.mode === '@' ? form()!.getAttribute('data-people-none') : p.getAttribute('data-none')) || '';
                p.appendChild(none);
            }
            var group = '';
            state.items.forEach(function (it, i) {
                if (it.group !== group) {
                    group = it.group;
                    var h = document.createElement('div');
                    h.className = 'rpos-chat-mention-group';
                    h.textContent = it.group;
                    p!.appendChild(h);
                }
                var b = document.createElement('button');
                b.type = 'button';
                b.className = 'rpos-chat-mention-item is-' + it.kind + (i === state.active ? ' is-active' : '');
                b.setAttribute('role', 'option');
                b.setAttribute('aria-selected', i === state.active ? 'true' : 'false');
                if (it.kind === 'person') {
                    // the same circle as the chat's: initials, the person's steady hue (Chat_view::hue)
                    var av = document.createElement('span');
                    av.className = 'rpos-chat-avatar' + (it.on ? ' is-online' : '');
                    av.setAttribute('aria-hidden', 'true');
                    av.style.setProperty('--rpos-hue', String((it.id * 47) % 360));
                    if (it.id) { av.setAttribute('data-rpos-presence', String(it.id)); }
                    // "@everyone" (person 0) is the whole branch: an @ in the circle
                    av.textContent = it.id === 0 ? '@' : it.title.split(/\s+/).filter(Boolean).slice(0, 2).map(function (w) { return w.charAt(0).toUpperCase(); }).join('');
                    b.appendChild(av);
                }
                var t = document.createElement('strong');
                t.textContent = it.title;
                b.appendChild(t);
                if (it.kind !== 'person' || it.sub) {
                    var sub = document.createElement('small');
                    sub.textContent = it.sub || '';
                    if (it.seen) {
                        sub.className = 'rpos-chat-presence' + (it.on ? ' is-online' : '');
                        sub.setAttribute('data-rpos-presence-text', String(it.id));
                    }
                    b.appendChild(sub);
                }
                b.addEventListener('mousedown', function (ev) { ev.preventDefault(); state.active = i; pick(); });
                p!.appendChild(b);
            });
            p.hidden = false;
        };
        var search = function (q: string) {
            var f = form();
            if (!f) { return; }
            var seq = ++state.seq;
            clearTimeout(state.timer!);
            // one request per typed burst (SEARCH_DEBOUNCE_MS, 300 ms)
            state.timer = setTimeout(function () {
                fetch(f!.getAttribute('data-mention-url') + '?q=' + encodeURIComponent(q), { headers: { 'HX-Request': 'true' }, credentials: 'same-origin' })
                    .then(function (r): Promise<MentionResults> | MentionResults { return r.ok ? r.json() : { results: [] }; })
                    .then(function (json) {
                        if (seq !== state.seq || !state.open) { return; }
                        state.items = json.results || [];
                        state.active = 0;
                        draw();
                    })
                    .catch(function () {});
            }, 300);
        };
        var watch = function (box: HTMLTextAreaElement) {
            state.box = box;
            var upto = box.value.slice(0, box.selectionStart);
            // "@" then a name (a first name and a space and a last name too)
            var at = people().length ? upto.match(/(^|\s)@([^\s@#]{0,30}(?: [^\s@#]{0,30})?)$/) : null;
            if (at) {
                var found = findPeople(at[2]);
                if (!found.length && at[2].indexOf(' ') > -1) { if (state.open) { close(); } return; }
                clearTimeout(state.timer!);
                state.seq++;
                state.mode = '@';
                state.open = true;
                state.start = upto.length - at[2].length - 1;
                state.items = found;
                state.active = 0;
                draw();
                return;
            }
            state.mode = '#';
            var m = upto.match(/(^|\s)#([^\s#]{0,40})$/);
            if (!m) { if (state.open) { close(); } return; }
            state.open = true;
            state.start = upto.length - m[2].length - 1;
            if (!m[2].length) {
                var p = pop();
                if (p) { p.textContent = ''; var hint = document.createElement('p'); hint.className = 'rpos-chat-mention-none'; hint.textContent = p.getAttribute('data-hint') || ''; p.appendChild(hint); p.hidden = false; }
                return;
            }
            search(m[2]);
        };
        var pick = function () {
            var it = state.items[state.active];
            var box = state.box;
            if (!it || !box) { close(); return; }
            if (it.kind === 'person') {
                // the name goes into the text ("@Ana Cruz "), the person with the message
                var upto = box.selectionStart;
                var put = '@' + it.title + ' ';
                box.value = box.value.slice(0, state.start) + put + box.value.slice(upto).replace(/^ /, '');
                box.setSelectionRange(state.start + put.length, state.start + put.length);
                if (!tray.people.some(function (p) { return p.id === it.id; })) { tray.people.push({ id: it.id, name: it.title }); }
                close();
                grow(box);
                box.focus();
                return;
            }
            // the typed #words go; the record rides in the tray
            var end = box.selectionStart;
            box.value = box.value.slice(0, state.start) + box.value.slice(end);
            box.setSelectionRange(state.start, state.start);
            if (!tray.mentions.some(function (m) { return m.key === it.key; })) {
                if (tray.mentions.length >= 5) { toast(form()!.getAttribute('data-msg-mentions'), 'danger'); } else { tray.mentions.push(it); }
            }
            close();
            renderTray();
            grow(box);
            box.focus();
        };
        var key = function (e: KeyboardEvent) {
            if (e.key === 'Escape') { e.preventDefault(); e.stopPropagation(); close(); return true; }
            if (!state.items.length) { return false; }
            if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
                e.preventDefault();
                state.active = (state.active + (e.key === 'ArrowDown' ? 1 : state.items.length - 1)) % state.items.length;
                draw();
                return true;
            }
            if (e.key === 'Enter' || e.key === 'Tab') { e.preventDefault(); e.stopPropagation(); pick(); return true; }
            return false;
        };
        // who is online now (rpos-presence.js, #105): the conversation's people take it, the next list shows it
        document.addEventListener('rpos:presence', function (e) {
            var map = (e as CustomEvent<RposPresenceMap>).detail || {};
            people().forEach(function (p) {
                if (!p.id) { return; }
                var now = map[String(p.id)];
                p.on = !!now && now[0] === 'on';
                p.seen = now ? now[1] : '';
            });
        });
        return { get open() { return state.open; }, watch: watch, pick: pick, key: key, close: close };
    })();

    document.addEventListener('click', function (e) {
        var btn = (e.target as Element).closest && (e.target as Element).closest('[data-rpos-chat-hash], [data-rpos-chat-at]');
        if (!btn) { return; }
        var box = $<HTMLTextAreaElement>('[data-rpos-chat-body]');
        if (!box) { return; }
        var sign = btn.hasAttribute('data-rpos-chat-at') ? '@' : '#';
        var at = box.selectionStart || box.value.length;
        var lead = (at > 0 && !/\s/.test(box.value.charAt(at - 1)) ? ' ' : '') + sign;
        box.value = box.value.slice(0, at) + lead + box.value.slice(at);
        box.focus();
        box.setSelectionRange(at + lead.length, at + lead.length);
        mention.watch(box);
    });

    // ---------------------------------------------------------------- a picture, full size, over the chat
    var viewer: ViewerBox | null = null;
    var unhook: (() => void) | null = null;
    var closeViewer = function () {
        if (unhook) { unhook(); unhook = null; }
        if (!viewer) { return; }
        var v = viewer;
        viewer = null;
        if (v.open && typeof v.close === 'function') { v.close(); }
        v.remove();
    };
    document.addEventListener('click', function (e) {
        var pic = (e.target as Element).closest && (e.target as Element).closest('[data-rpos-chat-pic]');
        if (!pic || e.ctrlKey || e.metaKey || e.shiftKey) { return; }
        e.preventDefault();
        closeViewer();
        var c = chat();
        if (!c) { return; }
        viewer = document.createElement('div');
        viewer.className = 'rpos-chat-viewer';
        viewer.setAttribute('role', 'dialog');
        var img = document.createElement('img');
        img.src = pic.getAttribute('href')!;
        img.alt = (pic.querySelector('img') || {} as { alt?: string }).alt || '';
        var x = document.createElement('button');
        x.type = 'button';
        x.className = 'rpos-chat-viewer-x';
        x.setAttribute('aria-label', c.getAttribute('data-close') || 'Close');
        x.innerHTML = '&times;';
        var open = document.createElement('a');
        open.className = 'rpos-chat-viewer-open';
        open.href = pic.getAttribute('href')!;
        open.target = '_blank';
        open.rel = 'noopener';
        iconLabel(open, 'download-alt', c.getAttribute('data-download') || 'Download');
        viewer.appendChild(img);
        viewer.appendChild(x);
        viewer.appendChild(open);
        viewer.addEventListener('click', function (ev) { if (ev.target === viewer || ev.target === x) { closeViewer(); } });
        c.appendChild(viewer);
        x.focus();
    });

    // ---------------------------------------------------------------- a document, drawn in its own sandboxed frame (#125)
    // The frame (chat/preview, rpos-chat-preview.js) has its own origin: it cannot read the POS page, its session or
    // its cookies, so the chat fetches the file and hands it the bytes, once, after the frame says it is ready with
    // the random word given in its address (a frame that went elsewhere cannot know it). It is a dialog of its own over
    // the chat, so Esc closes it before the chat: the browser gives Esc to the top dialog (newer Chrome also when the
    // focus is in the frame); where it does not, the frame says Esc itself and the preview closes a moment later.
    document.addEventListener('click', function (e) {
        var doc = (e.target as Element).closest && (e.target as Element).closest('[data-rpos-chat-preview]');
        if (!doc || e.ctrlKey || e.metaKey || e.shiftKey || e.button || (e.target as Element).closest('[data-rpos-chat-doc-download]')) { return; }
        e.preventDefault();
        closeViewer();
        var c = chat();
        if (!c) { return; }
        var file = doc.getAttribute('href')!;
        var name = doc.getAttribute('data-name') || '';
        var words = new Uint8Array(16);
        // msCrypto: Internet Explorer 11's
        (window.crypto || (window as Window & { msCrypto?: Crypto }).msCrypto).getRandomValues(words);
        var token = Array.prototype.map.call(words, function (b: number) { return ('0' + b.toString(16)).slice(-2); }).join('');
        var bytes = fetch(file, { credentials: 'same-origin' }).then(function (r) {
            if (!r.ok) { throw new Error('HTTP ' + r.status); }
            return r.arrayBuffer();
        });
        bytes.catch(function () {});
        var box = document.createElement('dialog');
        box.className = 'rpos-chat-docview';
        box.setAttribute('aria-label', name);
        viewer = box;
        var bar = document.createElement('div');
        bar.className = 'rpos-chat-viewer-bar';
        var title = document.createElement('strong');
        title.textContent = name;
        title.title = name;
        var open = document.createElement('a');
        open.className = 'rpos-chat-viewer-get';
        open.href = file;
        open.target = '_blank';
        open.rel = 'noopener';
        iconLabel(open, 'download-alt', c.getAttribute('data-download') || 'Download');
        // Print (owner, 2026-10-27: "allow print."): the frame prints its own document, once it is drawn
        var print = document.createElement('button');
        print.type = 'button';
        print.className = 'rpos-chat-viewer-get';
        iconLabel(print, 'print', c.getAttribute('data-print') || 'Print');
        print.disabled = true;
        var x = document.createElement('button');
        x.type = 'button';
        x.className = 'rpos-chat-viewer-x';
        x.setAttribute('aria-label', c.getAttribute('data-close') || 'Close');
        x.innerHTML = '&times;';
        bar.appendChild(title);
        bar.appendChild(print);
        bar.appendChild(open);
        bar.appendChild(x);
        var frame = document.createElement('iframe');
        frame.className = 'rpos-chat-viewer-frame';
        frame.setAttribute('sandbox', 'allow-scripts allow-modals');
        frame.setAttribute('referrerpolicy', 'no-referrer');
        frame.title = name;
        frame.src = doc.getAttribute('data-rpos-chat-preview') + '#' + token;
        var sent = false;
        var listen = function (ev: MessageEvent) {
            var d: FrameMessage | null = ev.data;
            if (viewer !== box || ev.source !== frame.contentWindow || !d || d.token !== token) { return; }
            if (d.rpos === 'preview-esc') { setTimeout(function () { if (viewer === box) { closeViewer(); } }, 150); return; }
            if (d.rpos === 'preview-drawn') { print.disabled = false; return; }
            if (d.rpos !== 'preview-ready' || sent) { return; }
            sent = true;
            bytes.then(function (buffer) {
                if (frame.contentWindow) { frame.contentWindow.postMessage({ rpos: 'preview-file', token: token, buffer: buffer }, '*', [buffer]); }
            }, function () {
                if (frame.contentWindow) { frame.contentWindow.postMessage({ rpos: 'preview-file', token: token, error: true }, '*'); }
            });
        };
        var printNow = function () {
            if (!print.disabled && frame.contentWindow) { frame.contentWindow.postMessage({ rpos: 'preview-print', token: token }, '*'); }
        };
        // Ctrl+P while the preview is open prints the document, not the POS page behind it
        var keys = function (ev: KeyboardEvent) {
            if (viewer === box && (ev.ctrlKey || ev.metaKey) && !ev.altKey && String(ev.key).toLowerCase() === 'p') { ev.preventDefault(); printNow(); }
        };
        window.addEventListener('message', listen);
        document.addEventListener('keydown', keys, true);
        unhook = function () { window.removeEventListener('message', listen); document.removeEventListener('keydown', keys, true); };
        print.addEventListener('click', printNow);
        x.addEventListener('click', closeViewer);
        // closed by the browser (Esc), or a click beside the panel
        box.addEventListener('close', function () { if (viewer === box) { closeViewer(); } });
        box.addEventListener('click', function (ev) { if (ev.target === box) { closeViewer(); } });
        box.appendChild(bar);
        box.appendChild(frame);
        c.appendChild(box);
        if (typeof box.showModal === 'function') { box.showModal(); } else { box.setAttribute('open', ''); }
        x.focus();
    });
    var dv = dialog();
    if (dv) {
        // Esc closes the picture (or the mention list) first, the chat after
        dv.addEventListener('rpos-dialog-esc', function (e) {
            if (viewer) { e.preventDefault(); closeViewer(); return; }
            if (mention.open) { e.preventDefault(); mention.close(); return; }
            if (picker.isOpen || picker.tookEsc()) { e.preventDefault(); picker.close(); }
        });
        dv.addEventListener('close', function () { closeViewer(); mention.close(); clearTray(); picker.close(); });
    }

    // ---------------------------------------------------------------- Share in chat (#62): find a branch or a person
    document.addEventListener('input', function (e) {
        if (!(e.target as HTMLInputElement).matches || !(e.target as HTMLInputElement).matches('[data-rpos-share-find]')) { return; }
        var box = (e.target as HTMLInputElement).closest('[data-rpos-share]');
        if (!box) { return; }
        var words = (e.target as HTMLInputElement).value.toLowerCase().split(/\s+/).filter(Boolean);
        var shown = 0;
        box.querySelectorAll<HTMLElement>('.rpos-share-choice').forEach(function (c) {
            var name = c.getAttribute('data-rpos-share-name') || '';
            var hit = words.every(function (w) { return name.indexOf(w) !== -1; });
            c.hidden = !hit;
            if (hit) { shown++; }
        });
        // a section's heading goes with its last choice
        box.querySelectorAll<HTMLElement>('.rpos-share-choices > h3').forEach(function (h) {
            var n = h.nextElementSibling as HTMLElement | null;
            var any = false;
            while (n && n.tagName !== 'H3' && !n.hasAttribute('data-rpos-share-none')) { if (!n.hidden) { any = true; } n = n.nextElementSibling as HTMLElement | null; }
            h.hidden = !any;
        });
        var none = box.querySelector<HTMLElement>('[data-rpos-share-none]');
        if (none) { none.hidden = shown > 0; }
    });

    // ---------------------------------------------------------------- a new direct message: choose a person (#105)
    // the box above the list: focus, a click or ArrowDown shows everyone (their circle, the green dot while they are
    // online, "Active 5 min ago"), typing finds by any part of the name, the arrows move, Enter or a click opens the
    // conversation, Escape or a click elsewhere closes it
    var picker = (function () {
        var box = function () { return $<HTMLInputElement>('[data-rpos-chat-new]'); };
        var list = function () { return $<HTMLElement>('#rpos-chat-people'); };
        var shown = function (): HTMLElement[] {
            var l = list();
            return l ? Array.prototype.slice.call(l.querySelectorAll('[data-rpos-chat-person]')).filter(function (o: HTMLElement) { return !o.hidden; }) : [];
        };
        var active = function () { var l = list(); return l ? $<HTMLElement>('.rpos-chat-person.is-active', l) : null; };
        var activate = function (o: HTMLElement | null) {
            var b = box();
            shown().forEach(function (x) { x.classList.toggle('is-active', x === o); x.setAttribute('aria-selected', x === o ? 'true' : 'false'); });
            if (b) { if (o) { b.setAttribute('aria-activedescendant', o.id); } else { b.removeAttribute('aria-activedescendant'); } }
            if (o && o.scrollIntoView) { o.scrollIntoView({ block: 'nearest' }); }
        };
        var filter = function () {
            var b = box();
            var l = list();
            if (!b || !l) { return; }
            var words = b.value.toLowerCase().split(/\s+/).filter(Boolean);
            var n = 0;
            l.querySelectorAll<HTMLElement>('[data-rpos-chat-person]').forEach(function (o) {
                var name = o.getAttribute('data-name') || '';
                var hit = words.every(function (w) { return name.indexOf(w) !== -1; });
                o.hidden = !hit;
                if (hit) { n++; }
            });
            var none = $<HTMLElement>('[data-rpos-chat-people-none]', l);
            if (none) { none.hidden = n > 0; }
            activate(words.length ? shown()[0] || null : null);
        };
        var open = function () {
            var b = box();
            var l = list();
            if (!b || !l) { return; }
            if (l.hidden) { l.hidden = false; b.setAttribute('aria-expanded', 'true'); filter(); }
        };
        var close = function () {
            var b = box();
            var l = list();
            if (!l || l.hidden) { return; }
            l.hidden = true;
            if (b) { b.setAttribute('aria-expanded', 'false'); b.removeAttribute('aria-activedescendant'); }
        };
        var pick = function (o: Element | null) {
            if (!o) { return; }
            var b = box();
            close();
            if (b) { b.value = ''; b.blur(); }
            openThread('d' + o.getAttribute('data-rpos-chat-person'));
        };
        // Esc closes the list first, the chat after (the dialog's rpos-dialog-esc asks tookEsc)
        var escAt = 0;
        var key = function (e: KeyboardEvent) {
            var l = list();
            if (e.key === 'Escape') {
                if (l && !l.hidden) { e.preventDefault(); close(); escAt = Date.now(); }
                return;
            }
            if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
                e.preventDefault();
                open();
                var all = shown();
                if (!all.length) { return; }
                var down = e.key === 'ArrowDown';
                var i = all.indexOf(active()!); // none active: -1
                activate(i < 0 ? all[down ? 0 : all.length - 1] : all[(i + (down ? 1 : all.length - 1)) % all.length]);
                return;
            }
            if (e.key === 'Enter') {
                // the dialog's own Enter (its default button) is not for this box
                e.preventDefault();
                e.stopPropagation();
                var a = active() || (box() && box()!.value.trim() ? shown()[0] : null);
                if (a) { pick(a); } else { open(); }
            }
        };
        return { open: open, close: close, filter: filter, pick: pick, key: key,
            get isOpen() { var l = list(); return !!l && !l.hidden; },
            tookEsc: function () { return Date.now() - escAt < 400; } };
    })();
    document.addEventListener('focusin', function (e) {
        if ((e.target as Element).matches && (e.target as Element).matches('[data-rpos-chat-new]')) { picker.open(); }
    });
    document.addEventListener('input', function (e) {
        if ((e.target as Element).matches && (e.target as Element).matches('[data-rpos-chat-new]')) { picker.open(); picker.filter(); }
    });
    document.addEventListener('keydown', function (e) {
        if ((e.target as Element).matches && (e.target as Element).matches('[data-rpos-chat-new]')) { picker.key(e); }
    }, true);
    document.addEventListener('mousedown', function (e) {
        // a pick keeps the focus in the box until the conversation opens
        if ((e.target as Element).closest && (e.target as Element).closest('[data-rpos-chat-person]')) { e.preventDefault(); }
    });
    document.addEventListener('click', function (e) {
        if (!(e.target as Element).closest) { return; }
        var o = (e.target as Element).closest('[data-rpos-chat-person]');
        if (o) { picker.pick(o); return; }
        if ((e.target as Element).closest('[data-rpos-chat-new]')) { picker.open(); return; }
        if (!(e.target as Element).closest('[data-rpos-chat-people]')) { picker.close(); }
    });
    document.addEventListener('focusout', function (e) {
        if (!(e.target as Element).matches || !(e.target as Element).matches('[data-rpos-chat-new]')) { return; }
        // Tab away (not a click on the list, which keeps the focus)
        setTimeout(function () { var b = $('[data-rpos-chat-new]'); if (!b || document.activeElement !== b) { picker.close(); } }, 0);
    });

    // ---------------------------------------------------------------- the panes
    document.addEventListener('click', function (e) {
        var back = (e.target as Element).closest && (e.target as Element).closest('[data-rpos-chat-back]');
        if (back) {
            var c = chat();
            if (c) { c.classList.remove('is-thread'); }
            refreshList();
        }
    });
    document.addEventListener('htmx:afterSettle', function (e) {
        var target = e.detail && e.detail.target;
        if (!target) { return; }
        if (target.id === 'rpos-dialog-message') { shape(); }
        if (target.id === 'rpos-chat-thread') {
            clearTray();
            mention.close();
            var c = chat();
            if (c) { c.classList.add('is-thread'); }
            var el = pane();
            tidy(el);
            toBottom(el);
            var key = el ? el.getAttribute('data-key') : '';
            document.querySelectorAll('[data-rpos-chat-open]').forEach(function (b) {
                b.classList.toggle('is-open', b.getAttribute('data-rpos-chat-open') === key);
                if (b.getAttribute('data-rpos-chat-open') === key) { b.classList.remove('has-unread'); var u = $('.rpos-chat-unread', b); if (u) { u.remove(); } }
            });
            if (!window.matchMedia('(pointer: coarse)').matches) { var box = $<HTMLTextAreaElement>('[data-rpos-chat-body]'); if (box) { box.focus(); } }
        }
        if (target.classList && target.classList.contains('rpos-chat-messages')) { tidy(target); }
        if (target.closest && target.closest('#rpos-chat-messages')) { tidy(pane()); }
    });
    document.addEventListener('htmx:afterSwap', function (e) {
        // the earlier page went in where its button was: keep the same message in view
        // TS-BUG: htmx 2.0.4's requestConfig has no elt: t is always undefined, so this tidy() never runs
        var t = e.detail && e.detail.requestConfig && (e.detail.requestConfig as RposHtmxDetail['requestConfig'] & { elt?: Element }).elt;
        if (t && t.classList && t.classList.contains('rpos-chat-earlier')) { tidy(pane()); }
    });
    var d0 = dialog();
    if (d0) { d0.addEventListener('close', function () { d0!.classList.remove('rpos-dialog-chat'); }); }

    document.addEventListener('visibilitychange', function () {
        if (!document.hidden && deferredFetch) { deferredFetch = false; fetchNew(); }
    });

    // ---------------------------------------------------------------- live events
    document.addEventListener('rpos:live:chat', function (e) {
        var data: Partial<ChatLiveData> = (e as CustomEvent<RposLiveEvent<ChatLiveData>>).detail.data || {};
        badges(data.badge);
        var el = pane();
        // "@" the person in the message (#69): told even with the chat open on another conversation
        var mentioned = !!labels.mentioned && (data.mentioned || []).map(function (id) { return parseInt(id as string, 10); }).indexOf(me) > -1;
        var here = !!el && String(data.thread_id) === el.getAttribute('data-thread');
        if (chat()) {
            if (here) { fetchNew(); }
            refreshList();
            if (!mentioned || here) { return; }
        }
        if (parseInt(data.from as string, 10) === me || document.hidden) { return; }
        var where = data.kind === 'location' && data.branch ? ' · ' + data.branch : '';
        var who = (mentioned ? labels.mentioned!.replace('%1', data.name || '') : (data.name || '')) + where;
        toast(who + ': ' + (data.body || ''), 'info', function () {
            if (chat()) { openThread('t' + data.thread_id); return; }
            pendingThread = data.thread_id;
            var link = $<HTMLElement>('.rpos-chat-link');
            if (link) { link.click(); }
        });
    });

    // TS-BUG: never runs: the server's "badge" events (a read on another tab or device) are not among rpos-live's TYPES
    document.addEventListener('rpos:live:badge', function (e) {
        badges(((e as CustomEvent<RposLiveEvent<{ badge?: ChatBadges }>>).detail.data || {}).badge);
        if (chat()) { refreshList(); }
    });

    document.addEventListener('rpos:live:notice', function (e) {
        var data: Partial<NoticeLiveData> = (e as CustomEvent<RposLiveEvent<NoticeLiveData>>).detail.data || {};
        badges(data.badge);
        var list = $('#notice_list');
        if (list && window.htmx && cfg.notice_list) {
            var q = $<HTMLInputElement>('#notice_search');
            var cat = $<HTMLSelectElement>('#category_filter');
            htmx.ajax('GET' as HtmxVerb, cfg.notice_list + '?search=' + encodeURIComponent(q ? q.value : '') + '&category=' + encodeURIComponent(cat ? cat.value : ''), { target: '#notice_list', swap: 'innerHTML' });
        }
        var panel = $('.rpos-home-panel-notices');
        if (panel && window.htmx && cfg.notice_panel) {
            htmx.ajax('GET' as HtmxVerb, cfg.notice_panel, { target: panel, swap: 'innerHTML' });
        }
        if (data.new && !list && !document.hidden && labels.notice) {
            toast(labels.notice.replace('%1', data.title || ''), 'info', '.rpos-notice-link');
        }
    });
})();

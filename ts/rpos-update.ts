/*
 * Sinag's update notice (#129; owner, 2026-10-27: "the mechanism from store loco saying that theres an update
 * happening", "sinag mascot plus aurora around her. yellow/amber / sun colorway. she is the one speaking whats
 * happening"; dialog: "Full screen, like store-loco").
 * - The page knows its release and where its line's state is (<meta name="rpos-update">: Templates). The state is a
 *   small file at the site root that deploy/activate.sh writes (tools/update-notice.php): "updating" before it migrates,
 *   then "done" with the line's release. The web server serves it as it is (no PHP), so it is read every 15 s while the
 *   page is shown, and at once when it is shown again.
 * - Updating (for this shop): Sinag covers the screen with her aurora and says what is happening. The screen is held:
 *   a modal dialog (everything behind it inert, a scanner's keys go nowhere), Esc does not close it, no HTMX request
 *   leaves. A state older than 5 minutes by the server's clock is no update (a release that died). After 3 minutes on
 *   screen she offers Refresh.
 * - Done with another release than the page's, or an HTMX answer from another release (X-Rpos-Release, modules/guard):
 *   she says it is done and the page opens again (a GET of the same address: nothing is sent twice). Once per release
 *   for a tab within 2 minutes, so a server worker still on the old release cannot make it open again and again.
 */
/** Sinag's words (modules/templates/Templates::update_words); none at all when the meta has no words */
interface UpdateWords {
    title?: string;
    text?: string;
    hold?: string;
    done_title?: string;
    done_text?: string;
    slow?: string;
    refresh?: string;
}
/** The page's <meta name="rpos-update"> (Templates::update_meta) */
interface UpdateConfig {
    release: string;
    /** the line's state.json */
    url: string;
    /** this shop's folder */
    shop: string;
    words?: UpdateWords;
}
/** The line's state.json (tools/update-notice.php) */
interface UpdateState {
    v: number;
    state: 'updating' | 'done';
    /** updating: the release coming; done: the one it is now */
    release: string;
    shops: string[];
    /** unix time it was written */
    at: number;
}
/** What the cover shows: nothing, the update running, or it done */
type UpdateShown = '' | 'updating' | 'done';

(function () {
    'use strict';
    var meta = document.querySelector('meta[name="rpos-update"]');
    if (!meta || !window.fetch || !window.JSON) { return; }
    var cfg: UpdateConfig;
    try { cfg = JSON.parse(meta.getAttribute('content') || ''); } catch (e) { return; }
    if (!cfg || !cfg.url || !cfg.release || !cfg.shop) { return; }

    var POLL_MS = 15000;
    // while the cover is up the state is read every 3 s, so it closes and the page opens again within a few seconds of
    // the release finishing (#238; owner, 2026-11-07: "parang buggy yung maintenance / updating", dialog "Oo, ayusin
    // pareho"): a tiny static file, no PHP
    var COVERED_MS = 3000;
    var STALE_S = 300;
    var SLOW_MS = 180000;
    var AGAIN_MS = 120000;
    var KEY = 'rpos-update-opened';
    var words = cfg.words || {};
    // each wave is two identical periods side by side in a 200%-wide layer that slides by half its width (as the
    // footer's, modules/templates/views/footer.php), so the light flows with no seam
    var wave = function (n: number, d: string, stops: string[]) {
        return '<div class="rpos-update-flow rpos-update-flow-' + n + '"><svg class="rpos-update-wave" viewBox="0 0 2880 160" preserveAspectRatio="none">'
            + '<defs><linearGradient id="rpos-update-wave-' + n + '" x1="0" x2="1" y1="0" y2="0">'
            + stops.map(function (c, i) { return '<stop offset="' + (i / (stops.length - 1)).toFixed(4) + '" stop-color="' + c + '"/>'; }).join('')
            + '</linearGradient></defs><path fill="url(#rpos-update-wave-' + n + ')" d="' + d + '"/></svg></div>';
    };
    var WAVES = '<div class="rpos-update-waves">'
        + wave(1, 'M0,100 C160,70 320,60 480,80 C640,100 800,130 960,112 C1120,94 1280,130 1440,100 C1600,70 1760,60 1920,80 C2080,100 2240,130 2400,112 C2560,94 2720,130 2880,100 L2880,160 L0,160 Z',
            ['#fde047', '#fbbf24', '#fb923c', '#fde047', '#fbbf24', '#fb923c', '#fde047'])
        + wave(2, 'M0,124 C200,104 400,100 600,118 C800,136 1000,146 1200,128 C1280,120.8 1360,132 1440,124 C1640,104 1840,100 2040,118 C2240,136 2440,146 2640,128 C2720,120.8 2800,132 2880,124 L2880,160 L0,160 Z',
            ['#f59e0b', '#facc15', '#fef08a', '#f59e0b', '#facc15', '#fef08a', '#f59e0b'])
        + wave(3, 'M0,90 C240,120 480,128 720,104 C960,80 1200,76 1440,90 C1680,120 1920,128 2160,104 C2400,80 2640,76 2880,90 L2880,160 L0,160 Z',
            ['#fef3c7', '#fcd34d', '#f59e0b', '#fef3c7', '#fcd34d', '#f59e0b', '#fef3c7'])
        + '</div>';
    var box: HTMLDialogElement | null = null;
    var shown: UpdateShown = '';
    var slowTimer: number | null = null;

    var make = function () {
        if (box) { return box; }
        box = document.createElement('dialog');
        box.className = 'rpos-update';
        box.setAttribute('aria-labelledby', 'rpos-update-title');
        box.setAttribute('aria-describedby', 'rpos-update-text');
        var aurora = document.createElement('div');
        aurora.className = 'rpos-update-aurora';
        aurora.setAttribute('aria-hidden', 'true');
        for (var i = 0; i < 4; i++) { aurora.appendChild(document.createElement('span')); }
        // her rays of light: the footer's soft aurora waves (owner, 2026-10-27: "yung waves sa baba ayun yung ray of
        // lights niya"; "allergic tayo sa sharp things"), in the sun's colours, flowing along the bottom
        aurora.insertAdjacentHTML('beforeend', WAVES);
        var body = document.createElement('div');
        body.className = 'rpos-update-body';
        var sun = document.createElement('div');
        sun.className = 'rpos-update-sun';
        sun.setAttribute('aria-hidden', 'true');
        var art = document.getElementById('rpos-update-sinag') as HTMLTemplateElement | null;
        if (art && art.content) { sun.appendChild(document.importNode(art.content, true)); }
        var title = document.createElement('h2');
        title.className = 'rpos-update-title';
        title.id = 'rpos-update-title';
        var text = document.createElement('p');
        text.className = 'rpos-update-text';
        text.id = 'rpos-update-text';
        text.setAttribute('aria-live', 'polite');
        var hold = document.createElement('p');
        hold.className = 'rpos-update-hold';
        var dots = document.createElement('span');
        dots.className = 'rpos-update-dots';
        dots.setAttribute('aria-hidden', 'true');
        for (var d = 0; d < 3; d++) { dots.appendChild(document.createElement('i')); }
        var again = document.createElement('button');
        again.type = 'button';
        again.className = 'rpos-update-refresh';
        again.hidden = true;
        var againIcon = document.createElement('span');
        againIcon.className = 'glyphicon glyphicon-refresh rpos-icon';
        againIcon.setAttribute('aria-hidden', 'true');
        again.appendChild(againIcon);
        again.appendChild(document.createTextNode(words.refresh || 'Refresh'));
        again.addEventListener('click', function () { open(); });
        body.appendChild(sun);
        body.appendChild(title);
        body.appendChild(text);
        body.appendChild(hold);
        body.appendChild(dots);
        body.appendChild(again);
        box.appendChild(aurora);
        box.appendChild(body);
        // Esc does not close it while the update runs; closed some other way, it opens again
        box.addEventListener('cancel', function (e) { e.preventDefault(); });
        box.addEventListener('close', function () { if (shown !== '') { window.setTimeout(function () { up(); }, 0); } });
        document.body.appendChild(box);
        return box;
    };

    // shown above everything, the dialogs too (the last modal dialog opened is the top one); after make()
    var up = function () {
        if (box!.open) { return; }
        if (typeof box!.showModal === 'function') {
            try { box!.showModal(); } catch (e) { box!.setAttribute('open', ''); }
        } else {
            box!.setAttribute('open', '');
        }
        box!.focus();
    };

    var say = function (state: 'updating' | 'done') {
        make();
        var sinag = box!.querySelector('.rpos-update-sinag');
        if (sinag) { sinag.setAttribute('data-face', state === 'done' ? 'success' : 'info'); }
        box!.classList.toggle('is-done', state === 'done');
        box!.querySelector('.rpos-update-title')!.textContent = state === 'done' ? (words.done_title || '') : (words.title || '');
        box!.querySelector('.rpos-update-text')!.textContent = state === 'done' ? (words.done_text || '') : (words.text || '');
        box!.querySelector('.rpos-update-hold')!.textContent = state === 'done' ? '' : (words.hold || '');
        box!.querySelector<HTMLButtonElement>('.rpos-update-refresh')!.hidden = true;
        if (state !== shown) {
            // null before the first: clearTimeout(null) does nothing
            window.clearTimeout(slowTimer!);
            if (state === 'updating') {
                slowTimer = window.setTimeout(function () {
                    if (shown !== 'updating') { return; }
                    box!.querySelector('.rpos-update-hold')!.textContent = words.slow || '';
                    box!.querySelector<HTMLButtonElement>('.rpos-update-refresh')!.hidden = false;
                }, SLOW_MS);
            }
        }
        shown = state;
        up();
    };

    var hide = function () {
        if (shown === '' || shown === 'done') { return; }
        shown = '';
        window.clearTimeout(slowTimer!);
        if (box && box.open) { box.close(); }
    };

    // the same address again, as a GET: a page that came from a form is not sent again; a #part alone would not reload
    var open = function () { window.location.replace(window.location.href.replace(/#.*$/, '')); };

    var done = function (release: string) {
        if (shown === 'done') { return; }
        try {
            var last: { to: string; at: number } | null = JSON.parse(window.sessionStorage.getItem(KEY) || 'null');
            if (last && last.to === release && Date.now() - last.at < AGAIN_MS) { hide(); return; }
            window.sessionStorage.setItem(KEY, JSON.stringify({ to: release, at: Date.now() }));
        } catch (e) { /* no sessionStorage: open once anyway */ }
        say('done');
        window.setTimeout(open, 1200 + Math.floor(Math.random() * 1800));
    };

    var apply = function (state: UpdateState, now: number | null) {
        if (!state || !state.shops || state.shops.indexOf(cfg.shop) < 0) { hide(); return; }
        if (state.state === 'updating') {
            var age = now !== null && state.at ? now - state.at : 0;
            if (age > STALE_S) { hide(); return; }
            say('updating');
            return;
        }
        if (state.state === 'done' && state.release && state.release !== cfg.release) { done(state.release); return; }
        hide();
    };

    var reading = false;
    var check = function () {
        if (reading || document.visibilityState === 'hidden') { return; }
        reading = true;
        void fetch(cfg.url + '?t=' + Date.now(), { cache: 'no-store', credentials: 'same-origin' }).then(function (r) {
            if (!r.ok) { return null; }
            var date = Date.parse(r.headers.get('Date') || '');
            return r.json().then(function (json: UpdateState) { return { state: json, now: isNaN(date) ? null : Math.floor(date / 1000) }; });
        }).then(function (got) {
            if (got) { apply(got.state, got.now); }
        }).catch(function () { /* no state file (no release yet), or the line is down: nothing to say */ }).then(function () { reading = false; });
    };

    // nothing leaves while the update runs
    document.addEventListener('htmx:beforeRequest', function (e) { if (shown !== '') { e.preventDefault(); } });
    document.addEventListener('submit', function (e) { if (shown !== '') { e.preventDefault(); e.stopPropagation(); } }, true);
    // an answer from another release: the page is from before it
    document.addEventListener('htmx:afterRequest', function (e) {
        var xhr = e.detail && e.detail.xhr;
        var release = xhr && xhr.getResponseHeader ? xhr.getResponseHeader('X-Rpos-Release') : null;
        if (release && release !== cfg.release) { done(release); }
    });
    document.addEventListener('visibilitychange', check);
    window.setInterval(check, POLL_MS);
    window.setInterval(function () { if (shown === 'updating') { check(); } }, COVERED_MS);
    check();
}());

/*
 * A branch's time-clock spot on a map (#204, Settings > Time clock since #328; modules/config views/stock_spots.php and
 * spot_form.php). The map library (public/js/lib/leaflet, OpenStreetMap's tiles) is loaded only when a map is on the
 * page. The small maps show each branch's spot; the slide-over's map sets it: find the address (OpenStreetMap's place
 * search, asked only when Find is pressed, at most once a second, Philippine places first), tap the map or drag the pin,
 * or take this PC's own location (often rough on a desktop), then how far a time in may be. The pin and the radius are
 * kept in the form's hidden fields; Save posts them (Config::save_spot). ES5, for the shops' older PCs.
 */
import type * as Leaflet from 'leaflet';

/** The map options as written: tap is Leaflet 1.7's, which 1.9.4 (public/js/lib/leaflet) no longer has and ignores */
interface SpotMapOptions extends Leaflet.MapOptions {
    tap?: boolean;
}
/** One of OpenStreetMap's places (Nominatim's search, format=jsonv2): the fields read */
interface NominatimPlace {
    display_name: string;
    lat: string;
    lon: string;
}
/** Chrome's Permissions Policy on the document (not in TypeScript's DOM lib) */
interface DocumentPolicy {
    allowsFeature(feature: string, origin?: string): boolean;
}
interface PolicyDocument extends Document {
    featurePolicy?: DocumentPolicy;
    permissionsPolicy?: DocumentPolicy;
}
/** Where the maps are looked for: the document or an element (a document has no matches) */
interface SpotScope extends ParentNode {
    matches?: Element['matches'];
}

(function () {
    'use strict';

    var PH: Leaflet.LatLngTuple = [12.8797, 121.7740];
    var TILES = 'https://tile.openstreetmap.org/{z}/{x}/{y}.png';
    var ATTRIBUTION = '&copy; <a href="https://www.openstreetmap.org/copyright" target="_blank" rel="noopener">OpenStreetMap</a>';
    var SEARCH = 'https://nominatim.openstreetmap.org/search';
    var loading: boolean | null = null;
    var waiting: (() => void)[] = [];
    var lastAsk = 0;

    /** The map library, once, then each caller */
    function withLeaflet(holder: Element, done: () => void) {
        // vendor.d.ts types L as there, for the code that runs once it is; until leaflet.js loads (here, on demand) it is not
        if (window.L && (window.L.map as typeof L.map | undefined)) { done(); return; }
        waiting.push(done);
        if (loading) { return; }
        loading = true;
        var css = document.createElement('link');
        css.rel = 'stylesheet';
        css.href = holder.getAttribute('data-rpos-leaflet-css')!;
        document.head.appendChild(css);
        var js = document.createElement('script');
        js.src = holder.getAttribute('data-rpos-leaflet-js')!;
        js.onload = function () { var list = waiting; waiting = []; for (var i = 0; i < list.length; i++) { list[i](); } };
        js.onerror = function () { loading = null; };
        document.head.appendChild(js);
    }

    function tiles() {
        return window.L.tileLayer(TILES, { maxZoom: 19, attribution: ATTRIBUTION, referrerPolicy: 'strict-origin-when-cross-origin' });
    }

    function dot(draggable: boolean) {
        return { icon: window.L.divIcon({ className: 'rpos-spot-dot', iconSize: [22, 22], iconAnchor: [11, 11] }), draggable: !!draggable, keyboard: !!draggable, autoPan: true };
    }

    function ring(at: Leaflet.LatLngExpression, radius: number) {
        return window.L.circle(at, { radius: radius, color: '#d97706', weight: 2, fillColor: '#fbbf24', fillOpacity: 0.18, interactive: false });
    }

    // ---- the small maps: each branch's spot, to look at only
    function preview(el: HTMLElement) {
        el.setAttribute('data-ready', '1');
        var at: Leaflet.LatLngTuple = [parseFloat(el.getAttribute('data-lat')!), parseFloat(el.getAttribute('data-lng')!)];
        var radius = parseInt(el.getAttribute('data-radius')!, 10) || 100;
        var map = window.L.map(el, { zoomControl: false, dragging: false, scrollWheelZoom: false, doubleClickZoom: false, boxZoom: false, keyboard: false, touchZoom: false, tap: false, attributionControl: true } as SpotMapOptions);
        // the view first (a layer on a map with no view yet has nothing to measure against), the spot and its ring in it
        map.fitBounds(window.L.latLng(at[0], at[1]).toBounds(radius * 2), { padding: [10, 10] });
        tiles().addTo(map);
        ring(at, radius).addTo(map);
        window.L.marker(at, dot(false)).addTo(map);
    }

    // ---- the slide-over's map: the spot set
    function editor(form: HTMLElement) {
        form.setAttribute('data-ready', '1');
        // spot_form.php's parts, all there
        var mapEl = form.querySelector<HTMLElement>('[data-rpos-spot-map]')!;
        var latIn = form.querySelector<HTMLInputElement>('[data-rpos-spot-lat]')!;
        var lngIn = form.querySelector<HTMLInputElement>('[data-rpos-spot-lng]')!;
        var pinText = form.querySelector<HTMLElement>('[data-rpos-spot-pin]')!;
        var radiusIn = form.querySelector<HTMLInputElement>('[data-rpos-spot-radius]')!;
        var radiusOut = form.querySelector<HTMLOutputElement>('[data-rpos-spot-radius-value]')!;
        var q = form.querySelector<HTMLInputElement>('[data-rpos-spot-q]')!;
        var findBtn = form.querySelector<HTMLButtonElement>('[data-rpos-spot-search]')!;
        var status = form.querySelector<HTMLElement>('[data-rpos-spot-status]')!;
        var results = form.querySelector<HTMLUListElement>('[data-rpos-spot-results]')!;
        var here = form.querySelector<HTMLElement>('[data-rpos-spot-here]')!;
        var hereBtn = form.querySelector<HTMLButtonElement>('[data-rpos-spot-here-button]')!;
        var t = function (name: string) { return form.getAttribute('data-t-' + name) || ''; };
        var lang = form.getAttribute('data-lang') || 'en';

        var has = latIn.value !== '' && lngIn.value !== '';
        var start: Leaflet.LatLngTuple = has ? [parseFloat(latIn.value), parseFloat(lngIn.value)] : PH;
        var map = window.L.map(mapEl, { scrollWheelZoom: true, tap: true } as SpotMapOptions);
        tiles().addTo(map);
        map.setView(start, has ? 17 : 6);
        var marker: Leaflet.Marker | null = null;
        var circle: Leaflet.Circle | null = null;
        var radius = function () { return Math.max(30, Math.min(1000, parseInt(radiusIn.value, 10) || 100)); };

        var put = function (at: Leaflet.LatLngTuple, zoom?: number) {
            var ll = window.L.latLng(at[0], at[1]);
            if (!marker) {
                marker = window.L.marker(ll, dot(true)).addTo(map);
                marker.on('dragend', function () { var p = marker!.getLatLng(); put([p.lat, p.lng]); });
                circle = ring(ll, radius()).addTo(map);
            } else {
                marker.setLatLng(ll);
                // made with the marker
                circle!.setLatLng(ll);
            }
            latIn.value = ll.lat.toFixed(7);
            lngIn.value = ll.lng.toFixed(7);
            pinText.textContent = ll.lat.toFixed(5) + ', ' + ll.lng.toFixed(5);
            pinText.className = 'rpos-spot-pin is-set';
            if (zoom) { map.setView(ll, zoom); }
        };
        if (has) { put(start); }
        map.on('click', function (e) { put([e.latlng.lat, e.latlng.lng]); });

        radiusIn.addEventListener('input', function () {
            radiusOut.textContent = radius() + ' m';
            if (circle) { circle.setRadius(radius()); }
        });

        // the dialog slides in: the map measures itself again once it is in place, and when the window changes
        var fit = function () { map.invalidateSize(); };
        setTimeout(fit, 120);
        setTimeout(fit, 450);
        window.addEventListener('resize', fit);

        // ---- find the address: only when Find (or Enter) is pressed, never as one types; at most once a second
        var timer: number | null = null;
        var say = function (text: string) { status.textContent = text; };
        var show = function (list: NominatimPlace[]) {
            results.innerHTML = '';
            for (var i = 0; i < list.length; i++) {
                (function (place) {
                    var li = document.createElement('li');
                    var b = document.createElement('button');
                    b.type = 'button';
                    b.className = 'rpos-spot-result';
                    b.textContent = place.display_name;
                    b.addEventListener('click', function () {
                        put([parseFloat(place.lat), parseFloat(place.lon)], 18);
                        results.hidden = true;
                        say('');
                    });
                    li.appendChild(b);
                    results.appendChild(li);
                }(list[i]));
            }
            results.hidden = list.length === 0;
        };
        var ask = function (text: string, everywhere: boolean) {
            var wait = Math.max(0, lastAsk + 1000 - Date.now());
            setTimeout(function () {
                lastAsk = Date.now();
                var url = SEARCH + '?format=jsonv2&limit=5&addressdetails=0&accept-language=' + encodeURIComponent(lang)
                    + (everywhere ? '' : '&countrycodes=ph') + '&q=' + encodeURIComponent(text);
                fetch(url, { mode: 'cors', credentials: 'omit', referrerPolicy: 'origin' })
                    .then(function (r) { if (!r.ok) { throw new Error(String(r.status)); } return r.json(); })
                    .then(function (list: NominatimPlace[]) {
                        if ((!list || list.length === 0) && !everywhere) { ask(text, true); return; }
                        show(list || []);
                        say(list && list.length ? '' : t('none'));
                    })
                    .catch(function () { show([]); say(t('error')); });
            }, wait);
        };
        var find = function () {
            var text = (q.value || '').trim();
            if (text.length < 3) { say(t('short')); return; }
            if (timer) { clearTimeout(timer); }
            say(t('searching'));
            timer = setTimeout(function () { ask(text, false); }, 300);
        };
        findBtn.addEventListener('click', find);
        q.addEventListener('keydown', function (e) {
            if (e.key === 'Enter') {
                // Enter finds here; it never saves the dialog
                e.preventDefault();
                e.stopPropagation();
                find();
            }
        });

        // ---- this PC's own location, only where the browser can give one
        var policy = (document as PolicyDocument).featurePolicy || (document as PolicyDocument).permissionsPolicy;
        if (navigator.geolocation && (!policy || !policy.allowsFeature || policy.allowsFeature('geolocation'))) {
            here.hidden = false;
            hereBtn.addEventListener('click', function () {
                say(t('locating'));
                navigator.geolocation.getCurrentPosition(function (p) {
                    put([p.coords.latitude, p.coords.longitude], 18);
                    say(t('accuracy').replace('%1', String(Math.round(p.coords.accuracy))));
                }, function () { say(t('here_failed')); }, { enableHighAccuracy: true, timeout: 15000, maximumAge: 0 });
            });
        }
    }

    function within(scope: SpotScope, selector: string) {
        var found: HTMLElement[] = Array.prototype.slice.call(scope.querySelectorAll(selector));
        if (scope.matches && scope.matches(selector)) { found.unshift(scope as HTMLElement); }
        return found;
    }

    function scan(root: Document | Element) {
        // the code's own check (an htmx:load target is an element, with querySelectorAll)
        var scope = root && (root as Partial<ParentNode>).querySelectorAll ? root : document;
        var previews = within(scope, '[data-rpos-spot-preview]:not([data-ready])');
        var editors = within(scope, '[data-rpos-spot-editor]:not([data-ready])');
        if (previews.length === 0 && editors.length === 0) { return; }
        var holder = editors[0] || document.querySelector('[data-rpos-leaflet-js]');
        if (!holder) { return; }
        withLeaflet(holder, function () {
            var i;
            for (i = 0; i < previews.length; i++) { if (!previews[i].getAttribute('data-ready')) { preview(previews[i]); } }
            for (i = 0; i < editors.length; i++) { if (!editors[i].getAttribute('data-ready')) { editor(editors[i]); } }
        });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', function () { scan(document); });
    } else {
        scan(document);
    }
    // a tab, the slide-over's form or the spots redrawn after a save
    document.addEventListener('htmx:load', function (e) { scan(e.target as Element); });
}());

/// <reference types="qrcode-generator" />
// The libraries the pages load from public/js/lib before these scripts (VENDOR.md), typed by their own packages at the
// vendored versions (package.json, for the types only: the pages still load public/js/lib): htmx.org 2.0.4,
// qrcode-generator 2.0.4 (its global qrcode), Leaflet 1.9.4 (@types/leaflet 1.9). Chartist 0.9.8, jsPDF 1.3.5 and the
// chat preview's libraries ship none for their versions: the few calls made are declared in the file that makes them.
import type htmxLib from "htmx.org";
import type { HtmxBeforeSwapDetails, HtmxRequestConfig } from "htmx.org";
import type * as Leaflet from "leaflet";

declare global {
    var htmx: typeof htmxLib;
    /** Only on the pages with a map (ts/rpos-spot.ts) */
    var L: typeof Leaflet;

    /** What an htmx event carries in event.detail (each event fills its own part: htmx.org's events reference) */
    interface RposHtmxDetail extends Partial<HtmxBeforeSwapDetails> {
        elt: Element;
        target: Element;
        xhr: XMLHttpRequest;
        requestConfig: HtmxRequestConfig;
        /** htmx:configRequest, htmx:confirm */
        parameters?: HtmxRequestConfig["parameters"];
        headers?: Record<string, string>;
        verb?: string;
        path?: string;
        triggeringEvent?: Event | null;
        /** htmx:confirm */
        question?: string | null;
        issueRequest?: (skipConfirmation?: boolean) => void;
        /** htmx:beforeHistorySave */
        historyElt?: Element;
    }
    /** htmx:afterSwap, htmx:load...: on the element, bubbling to the document */
    interface GlobalEventHandlersEventMap {
        [name: `htmx:${string}`]: CustomEvent<RposHtmxDetail>;
    }
}

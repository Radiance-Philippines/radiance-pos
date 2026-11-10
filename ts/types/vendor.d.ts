/// <reference types="qrcode-generator" />
// The libraries the pages load from public/js/lib before these scripts (VENDOR.md), typed by their own packages at the
// vendored versions (package.json, for the types only: the pages still load public/js/lib): htmx.org 2.0.4,
// qrcode-generator 2.0.4 (its global qrcode), Leaflet 1.9.4 (@types/leaflet 1.9). Chartist 0.9.8, jsPDF 1.3.5 and the
// chat preview's libraries ship none for their versions: the few calls made are declared in the file that makes them.
import type htmxLib from "htmx.org";
import type { HtmxAjaxHelperContext, HtmxBeforeSwapDetails, HtmxRequestConfig, HttpVerb } from "htmx.org";
import type * as Leaflet from "leaflet";

declare global {
    /**
     * htmx as the pages load it. htmx.ajax takes the verb in either case (it lowercases it, and the scripts write "GET" and
     * "POST"); htmx.org's own type lists the lowercase ones only
     */
    var htmx: Omit<typeof htmxLib, "ajax"> & {
        ajax: (verb: HttpVerb | Uppercase<HttpVerb>, path: string, context: Element | string | HtmxAjaxHelperContext) => Promise<void>;
    };
    /** Only once ts/rpos-spot.ts has loaded public/js/lib/leaflet on a page with a map (it checks window.L first) */
    var L: typeof Leaflet;

    /** What an htmx event carries in event.detail (each event fills its own part: htmx.org's events reference) */
    interface RposHtmxDetail extends Partial<HtmxBeforeSwapDetails> {
        elt: Element;
        target: Element;
        xhr: XMLHttpRequest;
        /** htmx sets elt on it when it raises htmx:configRequest with it as the detail (the element that asks) */
        requestConfig: HtmxRequestConfig & { elt: Element };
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

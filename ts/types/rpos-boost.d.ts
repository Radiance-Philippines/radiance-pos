// The globals ts/rpos-boost.ts sets (the file that owns this one: change them together)
export {};
declare global {
    /**
     * A page script's start: run now (or at DOMContentLoaded) with the document, then again with each page swapped in
     * (root: that page's new #rpos-page). rposGeneration: rposPage's own mark on it (the swaps it has seen)
     */
    type RposPageStart = ((root: Document | HTMLElement) => void) & { rposGeneration?: number };
    /** "rpos:page" on the document, once a page swapped in has run its scripts and starts */
    interface RposPageDetail {
        root: HTMLElement;
        url: string;
    }
    interface Window {
        rposPage: (fn: RposPageStart) => void;
        /** The loader under the header while a page or a panel loads: on adds one, off takes one away (counted) */
        rposLoading: (on: boolean) => void;
    }
}

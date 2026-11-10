// The globals ts/rpos-boost.ts sets (the file that owns this one: change them together)
export {};
declare global {
    /** A page script's start: run now (or at DOMContentLoaded), then again for each page swapped in (root: that page) */
    type RposPageStart = ((root: Document | Element) => void) & { rposGeneration?: number };
    interface Window {
        rposPage: (fn: RposPageStart) => void;
        /** The loader under the header while a page or a panel loads */
        rposLoading: (on: boolean) => void;
    }
}

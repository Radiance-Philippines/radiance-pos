// The globals ts/rpos-toast.ts sets
export {};
declare global {
    /**
     * A next step under a toast's words (#159), shown when it has a label and one of: href (a page), dialog (the
     * slide-over opens it), post (an action), barcodes (the label sheet's address, for ids: rpos-barcodes.ts)
     */
    interface RposToastNext {
        label: string;
        href?: string;
        dialog?: string;
        post?: string;
        barcodes?: string;
        ids?: (number | string)[];
    }
    /** Sinag says it: type success (default), info, warning, danger (or error); open: a dialog link's selector or a function */
    interface RposToast {
        (message: unknown, type?: string | null, open?: string | (() => void) | null, next?: RposToastNext | RposToastNext[] | null): void;
        /** the bubbles shown again above a dialog opened after them (rpos-dialog.ts) */
        raise: () => void;
    }
    /** "rpos-toast" on any element (the server's HX-Trigger, a script's own): what rposToast takes */
    interface RposToastDetail {
        message?: unknown;
        type?: string | null;
        open?: string | (() => void) | null;
        next?: RposToastNext | RposToastNext[] | null;
    }
    interface Window {
        /** Only on the layout's pages (not the sign-in page): test it first */
        rposToast?: RposToast;
    }
}

// The globals ts/rpos-toast.ts sets
export {};
declare global {
    /** A next step under a toast's words (#159): a page, a slide-over dialog, an action, or the label sheet */
    interface RposToastNext {
        label: string;
        href?: string;
        dialog?: string;
        post?: string;
        barcodes?: string;
        ids?: string | number[];
    }
    interface Window {
        /** Sinag says it: type success (default), info, warning or danger; open: a dialog link's selector or a function */
        rposToast: (message: unknown, type?: string | null, open?: string | (() => void) | null, next?: RposToastNext | RposToastNext[] | null) => void;
    }
}

// The globals ts/rpos-dialog.ts sets
export {};
declare global {
    /** "rpos-dialog-action" on the dialog's form (bubbles, cancelable: cancelled, the form takes the button itself) */
    interface RposDialogActionDetail {
        /** the footer button's data-rpos-dialog-action (submit, new, next, back...) */
        action: string;
    }
    interface Window {
        /** A button's glyph and label (the slide-over's footer buttons); returns the button */
        rpos_button_label: <T extends HTMLElement>(button: T, icon: string, label: string) => T;
        /** Draws the slide-over's footer from the form's [data-rpos-dialog-buttons] (a form in steps, #212) */
        rposDialogFooter: () => void;
    }
}

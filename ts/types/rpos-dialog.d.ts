// The globals ts/rpos-dialog.ts sets
export {};
declare global {
    interface Window {
        /** A button's glyph and label (the slide-over's footer buttons); returns the button */
        rpos_button_label: <T extends HTMLElement>(button: T, icon: string, label: string) => T;
        /** Draws the slide-over's footer from the form's [data-rpos-dialog-buttons] (a form in steps, #212) */
        rposDialogFooter: () => void;
    }
}

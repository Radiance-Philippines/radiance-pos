// The globals ts/rpos.ts sets
export {};
declare global {
    interface Window {
        /**
         * Focus a box (the register's item box) without raising a touch screen's keyboard (it shows when the box is
         * tapped); options go to its focus(). null: nothing happens
         */
        rposQuietFocus: (input: HTMLElement | null, options?: FocusOptions) => void;
    }
}

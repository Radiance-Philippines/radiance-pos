// The globals ts/rpos.ts sets
export {};
declare global {
    interface Window {
        /** Focus the register's item box without raising a touch screen's keyboard (it shows when the box is tapped) */
        rposQuietFocus: (input: HTMLInputElement | null, options?: { select?: boolean }) => void;
    }
}

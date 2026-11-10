// What the page templates set for the scripts (modules/templates/views/radiance.php)
export {};
declare global {
    interface Window {
        /** The height of what sticks at the top (the header, the menu): a sticky table header sits under it */
        radiance_sticky_offset?: () => number;
    }
}

// The globals ts/rpos-loading.ts sets
export {};
declare global {
    interface Window {
        /** Sinag the loader (small: the one for a field or a suggestion), or null on a page without its template */
        rposLoadingSinag: (small?: boolean) => HTMLSpanElement | null;
    }
}

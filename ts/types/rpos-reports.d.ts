// The globals ts/rpos-reports.ts sets
export {};
declare global {
    interface Window {
        /** A report's height: from the top of top to the bottom of the window, less what is under it (at least min) */
        radiance_report_height: (top: string | Element | null, below?: string | Element | null, min?: number) => number;
    }
}

// The globals ts/rpos-reports.ts sets
export {};
declare global {
    interface Window {
        /**
         * A report's height: from the top of top to the bottom of the window, less what is under it (below's height and
         * margins) and 16 px, at least min (300); null without a top or under 768 px wide (the page scrolls there)
         */
        radiance_report_height: (top: string | Element | null, below?: string | HTMLElement | null, min?: number) => number | null;
    }
}

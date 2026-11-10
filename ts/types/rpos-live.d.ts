// The globals ts/rpos-live.ts sets
export {};
declare global {
    interface Window {
        rposLive: {
            /** The last live event's id seen */
            last: () => number;
            /** A count badge: 99+ over 99, hidden at 0, a pop when it is new */
            badge: (selector: string, count: number | string) => void;
        };
    }
}

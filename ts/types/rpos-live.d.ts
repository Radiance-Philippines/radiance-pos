// The globals ts/rpos-live.ts sets
export {};
declare global {
    /** The live events' types (the stream's event names) */
    type RposLiveType = 'notice' | 'chat' | 'chat_read' | 'scan';
    /** A live event (#30): the detail of "rpos:live" and "rpos:live:<type>" on the document; data: the server's JSON for it */
    interface RposLiveEvent<D = unknown> {
        id: number;
        type: RposLiveType;
        data: D;
    }
    interface Window {
        /** Only with live updates on (the page's rpos-live meta) in a browser with EventSource: test it first */
        rposLive?: {
            /** The last live event's id seen */
            last: () => number;
            /** A count badge: 99+ over 99, hidden at 0, a pop when it is new */
            badge: (selector: string, count: number | string) => void;
        };
    }
}

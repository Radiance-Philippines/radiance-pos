// The globals ts/rpos-presence.ts sets
export {};
declare global {
    /** on: online now; away: active a while ago; seen: last seen (Chat_presence::state) */
    type RposPresenceState = 'on' | 'away' | 'seen';
    /** One person's presence: [state, the words: "Online", "Active 5 min ago"...] (Chat_presence::wire) */
    type RposPresenceEntry = [state: RposPresenceState, words: string];
    /** Person id => their presence: the detail of "rpos:presence" on the document */
    type RposPresenceMap = Record<string, RposPresenceEntry>;
    interface Window {
        /** Only with presence on (the rpos-live meta's presence) in a browser with fetch: test it first */
        rposPresence?: { get: (id: number | string) => RposPresenceEntry | null };
    }
}

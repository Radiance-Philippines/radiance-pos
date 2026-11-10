// The globals ts/rpos-presence.ts sets
export {};
declare global {
    interface Window {
        rposPresence: { get: (id: number | string) => unknown };
    }
}

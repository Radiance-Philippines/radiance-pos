// The globals ts/rpos-passkey.ts sets
export {};
declare global {
    interface Window {
        rposPasskey: { supported: boolean };
    }
}

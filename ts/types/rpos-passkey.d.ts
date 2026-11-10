// The globals ts/rpos-passkey.ts sets
export {};
declare global {
    interface Window {
        /** supported: this browser can use passkeys (the sign-in page's and Profile's passkey parts show) */
        rposPasskey: { supported: boolean };
    }
}

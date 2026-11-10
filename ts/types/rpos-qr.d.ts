// The globals ts/rpos-qr.ts sets
export {};
declare global {
    interface Window {
        /** Draws the QR code in a box ([data-rpos-qr]) */
        rposQr: (box: Element) => void;
    }
}

// The globals ts/rpos-printer.ts sets (the file that owns this one: change them together)
export {};
declare global {
    /** What this device remembers of its direct printer (localStorage "rpos_direct_printer"; never saved in the shop) */
    interface RposPrinterSaved { kind: 'usb' | 'ble' | 'serial'; name: string; vid?: number; pid?: number; serial?: string; id?: string }
    interface Window {
        /** Direct ESC/POS printing over WebUSB, Web Bluetooth LE and Web Serial (docs/PRINTERS.md) */
        RposPrinter?: {
            support: () => { usb: boolean; ble: boolean; serial: boolean };
            saved: () => RposPrinterSaved | null;
            isSet: () => boolean;
            paper: () => 58 | 80;
            cut: () => boolean;
            setPaper: (paper: 58 | 80) => void;
            setCut: (on: boolean) => void;
            /** idle, printing or error (with the reason); "rpos-printer" on the document says it changed */
            state: () => { state: string; error: string };
            present: () => Promise<boolean>;
            refused: (e: unknown) => boolean;
            /** The words a failure gets: usb_held, usb_busy, no_bluetooth, serial_open, cancelled, denied or error (#402) */
            reason: (e: unknown) => string;
            connect: (kind: 'usb' | 'ble' | 'serial') => Promise<RposPrinterSaved>;
            test: (shop: string, time: string) => Promise<RposPrinterSaved>;
            forget: () => Promise<void>;
            printFeed: (feed?: Element | null, prompt?: boolean) => Promise<boolean>;
            print: (gesture: boolean, done?: () => void) => void;
        };
    }
}

// The globals ts/rpos-escpos.ts sets (the file that owns this one: change them together)
export {};
declare global {
    /** [text, bold 0|1] */
    type RposRun = [string, number];
    /** [runs, span, align l|c|r, size in percent, rule above, rule below, id] */
    type RposCell = [RposRun[], number, string, number, string, string, string];
    /** The blocks radiance-pos-apps' gen_p310.php defines (docs/PRINTERS.md) */
    type RposBlock =
        | ['L', RposCell]
        | ['R', number, RposCell[], string]
        | ['G', string]
        | ['B', string, number, number, number[]]
        | ['V', RposCell[]];
    /** A one-bit picture: rows of ceil(width / 8) bytes, the left pixel the high bit, 1 = black */
    interface RposBitmap { width: number; height: number; data: Uint8Array }
    interface RposEscposOptions { paper: 58 | 80; cut: boolean; logo?: RposBitmap | null }
    interface Window {
        /** The reference ESC/POS encoder and the page reader (ts/rpos-escpos.ts) */
        RposEscpos?: {
            encode: (blocks: RposBlock[], options: RposEscposOptions) => Uint8Array;
            readFeed: (feed: Element | null) => RposBlock[] | null;
            testBlocks: (shop: string, time: string, paper: 58 | 80) => RposBlock[];
            /** The paper the bytes print: dots (8 to the mm), mm, and ms at `speed` mm a second (#388) */
            paperDots: (bytes: Uint8Array) => number;
            paperMm: (bytes: Uint8Array) => number;
            feedMs: (bytes: Uint8Array) => number;
            speed: number;
        };
    }
}

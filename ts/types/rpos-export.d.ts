// The globals ts/rpos-export.ts sets
export {};
declare global {
    interface RposExportFile {
        name: string;
        type: string;
        data: string | Blob;
    }
    interface Window {
        /** The Export data menu's file of one type for a list ([data-rpos-table]) */
        rposExport: { file: (root: Element, type: string) => Promise<RposExportFile> };
    }
}

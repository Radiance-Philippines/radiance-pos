// The globals ts/rpos-export.ts sets
export {};
declare global {
    /** The Export data menu's types (data-rpos-export-type) */
    type RposExportType = 'json' | 'xml' | 'csv' | 'txt' | 'sql' | 'excel' | 'pdf';
    interface RposExportFile {
        /** the list's export name and the type's extension: items.csv */
        name: string;
        /** its MIME type */
        type: string;
        /** the text, or a PDF's Blob */
        data: string | Blob;
    }
    interface Window {
        /** The Export data menu's file of one type for a list ([data-rpos-table] holding its [data-rpos-grid]) */
        rposExport: { file: (root: Element, type: RposExportType) => Promise<RposExportFile> };
    }
}

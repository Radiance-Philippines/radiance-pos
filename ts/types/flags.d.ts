// The "already started" flags a page-specific script sets once (the file named beside each owns its line)
export {};
declare global {
    interface Window {
        rposCatalogue?: boolean; // ts/rpos-catalogue.ts
        rposConfig?: boolean; // ts/rpos-config.ts
        rposDrafts?: boolean; // ts/rpos-drafts.ts
        rposPapersOcr?: boolean; // ts/rpos-papers-ocr.ts
        rposPrinterSettings?: boolean; // ts/rpos-printer-settings.ts
        rposScanPhotos?: boolean; // ts/rpos-scan-photos.ts
        rposSysinfoReady?: boolean; // ts/rpos-system-info.ts
    }
}

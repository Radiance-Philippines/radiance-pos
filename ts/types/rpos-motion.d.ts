// The globals ts/rpos-motion.ts sets
export {};
declare global {
    interface RposBusyOptions {
        class?: string;
        count?: number;
        extra?: string;
        now?: boolean;
    }
    interface Window {
        rposMotion: {
            /** ms before a skeleton shows (a quick load shows none) */
            WAIT: number;
            /** The skeleton's markup for a shape ("lines", "rows", "fields", "suggest", "a+b") */
            skeleton: (shape?: string, n?: number, extra?: string) => string;
            enter: (el: Element | null, kind: string) => void;
            /** el busy with a skeleton over it; returns stop() */
            busy: (el: Element | null, shape?: string, options?: RposBusyOptions) => () => void;
            /** after 0.2 s el shimmers in place; returns stop() */
            pending: (el: Element | null, className?: string) => () => void;
            fly: (from: Element | null, to: Element | null) => void;
        };
    }
}

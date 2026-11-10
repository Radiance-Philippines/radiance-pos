// The globals ts/rpos-motion.ts sets
export {};
declare global {
    /** How new content comes in: fade (in place of a skeleton), refresh (the same panel, other data), rise (something new), drop (a list opening) */
    type RposEnterKind = 'fade' | 'refresh' | 'rise' | 'drop';
    interface RposBusyOptions<E extends Element = Element> {
        /** more classes on the skeleton's overlay */
        className?: string;
        /** how many rows, fields, cards...: a number, or worked out from the element as the skeleton shows */
        count?: number | ((el: E) => number);
        /** the shape's second word: "cards" for rows drawn as cards, the list's own classes for suggest */
        extra?: string;
        /** at once, not after WAIT */
        now?: boolean;
    }
    interface Window {
        rposMotion: {
            /** ms before a skeleton shows (a quick load shows none) */
            WAIT: number;
            /**
             * The loading state's markup: Sinag (#241), or on a page without his template the grey shape ("lines",
             * "rows", "fields", "cards", "tables", "board", "suggest", or "a+b" one under the other; default lines)
             */
            skeleton: (shape?: string, n?: number, extra?: string) => string;
            enter: (el: Element | null, kind: RposEnterKind) => void;
            /** after WAIT (now: at once) a skeleton over el, its content kept under it; returns stop() */
            busy: <E extends Element>(el: E | null, shape?: string, options?: RposBusyOptions<E>) => () => void;
            /** after WAIT el's figures shimmer in place (className: rpos-pending-text, or rpos-pending-field for a field); returns stop() */
            pending: (el: Element | null, className?: string) => () => void;
            /** a copy of from flies on an arc to to (the register's tiles into the cart) */
            fly: (from: Element | null, to: Element | null) => void;
        };
    }
}

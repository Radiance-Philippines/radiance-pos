<?php
namespace Radiance\Pos;

/**
 * The BIR machine a sale is rung on (#86, owner 2026-10-25: "do all that" to "Build per-machine invoice numbers,
 * persistent counters and a Z that closes the day?"): the register's device names it (modules/reports/bir/Bir_device),
 * modules/reports/bir/Bir_counter does the numbering. A shop or a device without a machine has none (null), and then
 * nothing here runs: the sale saves exactly as before.
 */
interface MachineCounter
{
    /** The receipt a return was rung from ("POS 123" in return mode), for the return's own document; null: none */
    public function returning(?int $sale_id): void;

    /**
     * Inside SaveRows::save's transaction, after every row of the sale is written: a completed sale, invoice or return
     * takes the machine's next number and adds its gross to the grand total; one that has its number already keeps
     * it. Throws StoreError when the number cannot be written (the whole sale is then undone).
     */
    public function saved(int $sale_id, int $status, int $sale_type, string $now): void;
}

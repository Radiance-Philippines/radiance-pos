# Study #168: the drawer vs the wallet, and where an expense is paid from

The owner, 2026-10-29: "a drawer is different from wallet. wallet === owners / business accumulated sales cash + gcash.
drawer is cash only. one thing. some shops allows gcash as payment on a product. we need to study the best approach."
The dialog answer was "Study more first", so nothing in the app changes until the owner decides.

**Since #211 (owner's dialog, 2026-11-02):** only expenses paid in **Cash** come off a drawer (GCash and other
e-wallets never do; a count closed before keeps the figures it was closed with), and an expense has a **branch** (whose
cost it is, for the reports' "Include expenses"). The rest of this study (where an expense is paid from, the Wallet)
is still the owner's to decide; "What the app does today" below is how it was before #211.

## What the app does today

- **The expected cash** is worked out by `Cashup_store::closing`: opening cash + the shift's Cash payments − cash
  refunds + In/Out Cash − "cash expenses".
- **The bug: "cash expenses" includes GCash.** It means every expense whose payment type *contains* "Cash"
  (`LIKE '%Cash%'`), so a **GCash** expense counts too. Two
  effects:
  - a GCash expense lowers the drawer's expected cash, so the drawer looks over;
  - the same figure is the BIR Z-Reading's "Less withdrawal" (`Bir_sales::drawer`).
- **Expenses never change sales or profit** (profit = total − cost). Besides the cash count and the Z, they show only
  in the Expenses list and the Expense categories report.
- **A GCash sale is already kept apart.** It shows under the shift's "other payments" and, since #166, is checked
  against the GCash app at closing.
- **Branches:** since #165 each branch has its own drawer. Expenses had no branch (since #211 they have one, whose cost
  it is, not which drawer paid it), so for now a branch's drawer pays only the cash expenses its own cashier records.

## How other POS systems separate them

- **The drawer's expected cash** is opening float + cash sales − cash refunds ± cash put in or paid out of the drawer
  (Loyverse's shift report: pay in / pay out; the usual paid-out practice).
- **Paid-outs** come from the drawer, each with a reason and a receipt.
- **Non-cash channels** (cards, e-wallets) are matched against their own app or account, never the drawer.
- **Business expenses** paid by bank or e-wallet belong to the business's books, not to a shift.

## The proposal: three screens

1. **Expense form, "Paid from"** ([expense.png](expense.png)):
   - every new expense picks where the money came from: a branch's drawer (with the shift open there), or the
     wallet (cash, GCash, bank);
   - only "a drawer" takes the money out of that drawer's count and the Z's withdrawal line;
   - the payment type stays as it is.
2. **Cash count closing** ([drawer.png](drawer.png)):
   - the drawer is cash only: opening + cash sales − refunds − paid out of this drawer;
   - GCash is checked beside it (built in #166).
3. **Wallet, owner only** ([wallet.png](wallet.png)):
   - three totals: cash handed over by the drawers, GCash received less GCash paid, and bank;
   - the movements, newest first.

## Questions for the owner (in a dialog)

- **Handing over:** is the cash handed over at closing the counted cash less the next shift's opening fund, or all
  of it?
- **Bank:** is it tracked in the wallet, or only cash and GCash?
- **Who sees the Wallet:** the owner only, or managers too?
- **Old expenses:** they stay as they are. Going forward, should the default "Paid from" be the drawer for a cashier
  and the wallet for the owner?

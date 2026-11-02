# Study #212: GCash management under Cash count

The owner, 2026-11-02: "nauso na sa pilipinas ang cash in and cash out service tapos chachargean nalang. kaya dapat
kasama den ang gcash management no??? or i am not sure. ngayon pede ba magbayad ng bills through cash? through
gcash??? dapat pede basta naka account lang." Dialog: put it **under the Cash count (cashups) page**. Design first:
nothing in the app changes until the owner approves the screens and the rules below.

Screens: [mockups.html](mockups.html) (open it in a browser; `?mode=dark` for the dark mode, `?lang=tl` for sections 1
and 2 in Taglish). Six screens, each drawn at 1536, 820 and 390 px, light and dark.

## What the app does today (main at 72bc812, with #211)

- **The drawer** (`Cashup_store::closing`): opening cash + the shift's Cash payments − cash refunds + In/Out Cash −
  cash expenses. Since #211 only the payment type **Cash** comes off (GCash never); a count closed before keeps its rule
  (`rpos_cash_rules`).
- **GCash at closing (#166):** the cashier types what the GCash app shows *received* during the shift; it is checked
  against the shift's GCash payments (`rpos_cash_shifts.gcash_counted`). Nothing tracks the shop's GCash *balance*.
- **Payment types** are stored as their English label in `sales_payments.payment_type`: "Cash", "GCash" (the
  `cashgcash` order), "Gift Card:…", "Withholding Tax", … There is no "Maya".
- **Expenses** have a branch since #211 (whose cost it is). A GCash expense comes off nothing.
- **The X/Z-Reading** (`Bir_sales::drawer`, `Bir_page::drawer_lines`): Less Withdrawal = cash expenses − In/Out Cash;
  SHORT/OVER = drawer − (opening − withdrawal + payments received). PAYMENTS RECEIVED lists every tender under its own
  name (CASH, CHEQUE, CREDIT CARD, then GCASH, …).

**The problem (the issue):** a cash-in (the customer hands ₱1,010 cash, the shop sends ₱1,000 from its own GCash) puts
cash in the drawer with no sale, so the drawer looks OVER, and the Z-Reading's SHORT/OVER says the same; a cash-out
does the opposite. The fee is earned but recorded nowhere. The shop's GCash balance moves with sales, cash-ins,
cash-outs and bills paid by GCash, and no screen follows it.

## What we found

### How shops run cash-in and cash-out

- **Official partner outlets.** GCash's own program is the **GCash Pera Outlet (GPO)**: sari-sari stores, groceries,
  pharmacies and others sign up through a GCash distributor, pass an AMLA module and exam, and work from a **separate
  GPO wallet** (now the "GCash Pera Outlet Plus" app; its balance is apart from the owner's GCash) funded through a
  distributor (up to 0.5% fund-in fee), 7-Eleven, ECPay or online banking.
  [GPO Plus](https://help.gcash.com/hc/en-us/articles/37831595333017-What-is-GCash-Pera-Outlet-GPO-Plus),
  [how to apply](https://help.gcash.com/hc/en-us/articles/4408281111577-Mag-apply-bilang-isang-GCash-Pera-Outlet-Partner)
- **Fees.** GCash suggests **1% for cash-in** (minimum transaction ₱100) and **2% for cash-out**, and says "the final fee
  is set by each GPO". Cash-in: the customer pays ₱1,010 cash and gets ₱1,000 in the wallet. Cash-out: the customer's
  wallet is charged ₱1,020 (amount + fee) and they get ₱1,000 cash. The outlet's commission is the same 1% / 2%; for
  bills it is about ₱3 of a ₱10 customer fee.
  [Cash-in fees](https://help.gcash.com/hc/en-us/articles/360017595774-Cash-in-fees),
  [cash out through a GPO](https://help.gcash.com/hc/en-us/articles/51408143354521-How-to-cash-out-through-a-GPO),
  [GPO commissions and fees](https://help.gcash.com/hc/en-us/articles/45731364203801-GCash-Pera-Outlet-GPO-Commissions-and-Fees)
- **Informal service from the shop's own GCash.** Many stores just use their own account (Express Send, which is free
  between GCash accounts). Figures like "₱20 per ₱1,000" or "₱10 per ₱500" appear only in third-party guides
  ([example](https://filipiknow.net/how-to-withdraw-money-from-gcash/)); **unverified**. GCash's pages name its partner
  outlets as the places authorised for cash-in and cash-out; we found no GCash rule that allows or forbids a store doing
  it from a personal account (**unverified**). A personal account's monthly limits apply (fully verified: ₱1,000,000
  in and out a month, from October 1, 2026)
  ([limits](https://help.gcash.com/hc/en-us/articles/360021112894-What-are-my-GCash-wallet-and-transaction-limits)).
- **Maya** runs the same kind of agents ("Maya Center", formerly Smart Padala). Maya's own pages did not load for us;
  secondary sources give a free or 1.5–2% customer fee and no public agent commission
  ([Maya Center guide](https://www.moneymax.ph/personal-finance/articles/smart-padala-guide)); **unverified**.

### BIR treatment

- **The amount sent or paid out is not a sale.** The shop exchanges the customer's cash for e-money of the same value;
  its earning is the fee. GCash itself calls the outlet's earning a commission on each transaction (above). We found
  **no BIR issuance that speaks of store cash-in/cash-out agents directly**; by analogy, BIR treats agents' commissions
  as their income, subject to income tax, VAT or percentage tax
  ([RMC 25-2022](https://bir-cdn.bir.gov.ph/local/pdf/RMC%20No.%2025-2022%20(1).pdf), on e-sabong agents). To confirm.
- **The fee is a sale of a service and needs an invoice.** Since the EOPT Act, the invoice is the one document of a sale
  of goods *or services* (RR 7-2024). RMC 77-2024: a **VAT-registered** seller issues a VAT invoice "for every sale …
  of services regardless of the amount"; a **non-VAT** seller issues one for a sale of ₱500 or more, whenever the buyer
  asks, and once a day for the day's smaller sales when they add up to more than ₱500.
  [RR 7-2024 digest](https://bir-cdn.bir.gov.ph/BIR/pdf/RR%207-2024%20(final).pdf),
  [RMC 77-2024 digest](https://bir-cdn.bir.gov.ph/BIR/pdf/RMC%20No.%2077-2024%20Digest.pdf)
- **Tax on the fee.** VAT-registered: 12% VAT on the gross sales of services "for a fee, remuneration or consideration"
  (NIRC Sec. 108 as restated by [RA 12023](https://bir-cdn.bir.gov.ph/BIR/pdf/RA12023.pdf)), so 12% is inside each fee.
  Non-VAT: 3% percentage tax on quarterly gross sales since July 1, 2023
  ([RMC 69-2023](https://bir-cdn.bir.gov.ph/local/pdf/RMC%20No.%2069-2023%20v2.pdf)), or the 8% income tax option in its
  place. Fees count toward the ₱3,000,000 VAT threshold
  ([RR 13-2018 digest](https://bir-cdn.bir.gov.ph/local/pdf/Digest%20RR%2013-2018.pdf)).
- **Invoice names and series.** RMC 77-2024 lets a seller call its invoice "Invoice", "Service Invoice", or use a
  "Miscellaneous Invoice" for other income, but **each kind needs its own serial series** (and its own ATP or POS
  registration). Ringing the fee on the POS's own invoice keeps one series.
- **Supplementary documents** carry "THIS DOCUMENT IS NOT VALID FOR CLAIM OF INPUT TAX" (RMC 77-2024's wording for
  receipts that are not invoices); a service slip for the customer would print it.
- **E-wallet payouts to merchants.** RR 16-2023: digital financial services providers withhold **1% on one-half** of
  gross remittances to merchants for goods or services paid through them, unless the merchant's remittances stay at
  ₱500,000 a year or less. GCash applies it to its registered merchants since October 13, 2024.
  [RR 16-2023](https://bir-cdn.bir.gov.ph/BIR/pdf/RR%2016-2023.pdf),
  [GCash advisory](https://help.gcash.com/hc/en-us/articles/31622004752153-Advisory-on-Revenue-Regulation-16-2023).
  A later change for e-marketplaces (½%, RR 5-2025 / RMO 33-2025) is **unverified**.

### E-wallets on the X/Z-Reading

RMO 24-2023's samples list only **CASH, CHEQUE, CREDIT CARD** (and GIFT CERTIFICATE on the Z) under PAYMENTS RECEIVED
and TRANSACTION SUMMARY, and say the format "may be changed by the taxpayer provided that all the required information
are indicated" ([Annex D-1](https://bir-cdn.bir.gov.ph/local/pdf/RMO%2024-2023%20Annex%20D-1_Sample%20X-Reading.pdf),
[Annex D-2](https://bir-cdn.bir.gov.ph/local/pdf/RMO%2024-2023%20Annex%20D-2_Sample%20Z-Reading.pdf)). So BIR does
**not** require e-wallets as their own line; our readings already show GCASH as its own payment line, which the note
allows. Nothing in the design changes the readings' lines or words.

## The design

### Rules it never breaks

- **The amount sent or paid out is never a sale**: no sales row, no invoice line, no Z or E-1 figure, no 2550Q/2551Q.
- **The fee is a sale**: one invoiced service line, rung through the register's own code, so it is in every sales and
  BIR figure like any other sale.
- **Never changed:** existing sales and receipts; closed cash counts (their figures, slips, SHORT/OVER and the X/Z
  drawer lines); expenses recorded before (no wallet); #211's rules; a shop with no wallet (everything as today,
  #166's "GCash received" check included).
- Additive migrations only; off until the owner or an admin adds a wallet; the demo first.

### Where it lives (Cash count, screen 1)

The Cash count page keeps its shift buttons and history. When the branch has a wallet it adds:

- an **E-wallet bar** under the shift button: the wallet's name and last 4 digits, **Cash-in**, **Cash-out**, and
  **Move money** (owner/admin);
- in the open shift's card, "GCash: should be now";
- two cards side by side, **Drawer now (cash)** and **the wallet now**, each line by line (on a phone each is one line,
  the amount and "Lines");
- **Cash-in and cash-out today**: time, kind, amount, fee, how the fee was paid, reference no., invoice no., who;
  voided ones struck through with their reason (on a phone, compact cards, no tick boxes).

### The two balances

The wallet, between two counts (the balance the app showed at the last opening or closing):

| | |
|---|---|
| Opening balance | the last count, as typed from the app |
| + GCash sales | this branch's sales paid with the wallet's payment type, refunds taken off (only for the wallet that takes sales) |
| + Fees paid in GCash | the fee invoices paid with the wallet (shown apart; they are GCash payments too) |
| − Cash-in sent | each cash-in's amount |
| + Cash-out received | each cash-out's amount |
| − GCash expenses | expenses whose "Paid from wallet" is this wallet |
| ± Moved by the owner | top-ups, transfers out, adjustments (with a reason) |
| = Should be in GCash | against the balance the app shows: SHORT / OVER |

The drawer gains one line, for counts opened from #212 on: **± Cash-in and cash-out (net cash)** = cash-ins' amounts −
cash-outs' amounts − cash taken from the drawer to top up a wallet. Fees paid in cash are already in "Cash sales" (they
are sales). A closed count has no entries (entries need an open shift and are voided only while it is open), so its
figures never move.

### Recording a cash-in or cash-out (screen 2)

One dialog, opened from the E-wallet bar on Cash count **and** from a **Cash-in / Cash-out** button on the register
(beside Daily Sales), in two steps:

1. **Amount.** Cash-in or Cash-out (the segmented pill); the wallet (a choice only when the branch has several); the
   amount; the fee, filled in from the wallet's fee table (editable if the owner allows it; a change is logged); for a
   cash-out, how the fee is paid (**in GCash, with the amount**, GCash's own way, or in cash). It then says plainly:
   *Collect ₱1,010.00 cash · Send ₱1,000.00 from Lacson GCash · Invoice ₱10.00*, and whether the wallet (cash-in) or the
   drawer (cash-out) should hold enough (a warning, never a block: the app may know less than the phone).
2. **Send and reference.** What to do in the GCash app, then the **reference no.** (required; a number already used on
   this wallet is refused, so one transfer is never recorded twice) and, optionally, the customer's number's **last 4
   digits** (Data Privacy Act: nothing more is kept). **Save and print invoice.**

Saving, in one transaction: the entry, and the fee's sale through `core/Pos/Register` on a register state of its own
(the cashier's open cart is never touched): a non-stock, amount-entry item per service ("E-wallet cash-in service
fee"), paid Cash or with the wallet's payment type, the device's BIR machine number when it is one. A ₱0.00 fee makes no
sale. It needs the branch's shift open (the drawer moves), like selling does with "Ask for the opening cash".

**Mistakes:** **Void** (with a reason, the Void permission `sales_delete`) while the shift is open; it voids the fee's
invoice the same way (#97). After the shift closes nothing changes; the owner or an admin records an adjustment in the
open shift, with its reason.

### The fee (screen 4)

An invoiced service sale on the POS's own invoice series: description "E-wallet cash-in service fee", the shop's tax
(12% VAT inside for a VAT-registered shop; none for a non-VAT shop). A service slip for the customer (optional) prints
after it: the amount, the masked number, the reference no., the fee's invoice no., and "THIS DOCUMENT IS NOT VALID FOR
CLAIM OF INPUT TAX".

### The Z-Reading

No new line and no new word. The shift's net cash of cash-in and cash-out goes into **Less Withdrawal**, the same way
"Cash in/out" already does (withdrawal = cash expenses − In/Out Cash − net service cash), so the Z's SHORT/OVER equals
the cash count's. The sales lines and PAYMENTS RECEIVED stay as they are (the fees are sales either way). On a busy
cash-in day Less Withdrawal can be negative (the sample: −1,250.00): a question for the accountant.

### Closing and opening (screen 3)

With a wallet at the branch, "Verify the closing cash — Shift n" becomes three steps: **Cash** (today's count) ·
**GCash** (the balance in the app now, with the wallet's lines and SHORT/OVER) · **Check** (both verdicts, the drawer
lines with the new one, and a remark only when one is off). The opening asks the app's balance beside the opening cash;
a difference from the last count and the recorded moves since asks a remark too. A wallet short or over alerts the
owner's phone as a drawer does (#175). Each count stores the figure it was checked against.

### One wallet or several (screen 5)

Several, per branch, in **Settings › General › Cash count › E-wallets** (owner/admin, tiles, full width):

- kind (GCash, Maya, another e-wallet), branch (or the whole shop), name, last 4 digits;
- **takes sales**: this branch's sales paid with its payment type land in it (one per branch and payment type);
- **partner outlet** (a GPO or Maya Center wallet, usually services only);
- services and fees: Cash-in and Cash-out, each **a percent with a minimum** (GCash's suggested 1% / 2%, at least ₱10)
  or **₱X per ₱Y or part of it**; whole pesos, rounded up; how a cash-out's fee is usually paid; Bills payment off
  (see the decisions);
- the starting balance, typed from the app (the first count);
- archived, never deleted.

Three steps: the wallet · services and fees · starting balance.

### GCash expenses and moving money (screen 6)

- **Expense form:** with Payment type GCash (or a wallet's type), a new **Paid from wallet** choice: the branch's
  wallet (the default), another wallet, or **Not a shop wallet** (the owner's own GCash; every older expense is this).
  Only that wallet goes down; a drawer never does (#211).
- **Move money** (owner/admin): top up from this drawer (cash taken and amount added; the difference is the fund-in
  fee), top up from outside, transfer out (to the bank or the owner), wallet to drawer, and an adjustment with its
  reason (GCash's own fee, tax withheld by GCash under RR 16-2023, a correction).

### Data (additive: migrations/0039, after #211's 0038)

- `rpos_wallets`: `wallet_id`, `name`, `provider` (gcash / maya / other), `payment_type` (the stored sales type, e.g.
  "GCash"), `takes_sales`, `location_id` (0 = the shop), `number_last4`, `partner_outlet`, `services` (JSON: per
  service on/off, percent or step, minimum, usual fee payment), `fee_editable`, `service_slip`, `archived`,
  `created_at`, `created_by`. STRICT.
- `rpos_wallet_entries` (append-only): `entry_id`, `wallet_id`, `kind` (cash_in, cash_out, top_up_drawer,
  top_up_outside, transfer_out, to_drawer, adjust), `amount`, `fee`, `fee_paid` (cash / wallet), `wallet_delta` and
  `drawer_delta` (signed, the fee left out: it moves through its sale's payment), `cashup_id` (the open shift, for any
  drawer move), `sale_id` (the fee's invoice), `reference`, `customer_last4`, `reason`, `employee_id`, `created_at`,
  `voided_at`, `voided_by`, `void_reason`. A unique index on (wallet, reference) among entries not voided.
- `rpos_wallet_counts`: `count_id`, `wallet_id`, `cashup_id`, `moment` (start / opening / closing), `counted`,
  `expected` (stored, so it never moves), `employee_id`, `counted_at`, `remark`.
- `expenses.wallet_id` (nullable: NULL = not a shop wallet).
- The fee items are made when the first wallet is saved (category "E-wallet services", non-stock, amount entry, kept
  out of the register's item search), so a shop without a wallet gets nothing.

Code: `Cashup_store::closing()` adds `wallet_cash` (the shift's entries' `drawer_delta`); `reconcile()` its line;
`Bir_sales::cashups_between()` passes it and `drawer()` takes it off the withdrawal. The wallet's arithmetic is a new
`Wallet_store` beside `Cashup_store`.

### Permissions and the activity log

- **New permission** `cashups_ewallet` ("Cash-in and cash-out"), given by the migration to everyone who holds both the
  Cash count and a Sales grant (grants are only added; the owner takes it off per person).
- Wallet settings, Move money and adjustments: the Settings grant (`config`), as correcting a closed count is (#153).
- Void: `sales_delete`, only while the shift is open. Seeing a wallet: whoever sees its branch's Cash count; the
  report: Reports with the whole shop's sales (#96).
- Activity (`rpos_activity`): `wallet.created`, `wallet.changed`, `wallet.archived`, `wallet.entry` (with the fee
  invoice id and the reference), `wallet.entry.voided` (with the reason), `wallet.counted` (opening / closing: counted,
  expected, difference), `wallet.fee_changed` (fee typed ≠ the table's), and the expense's own log for `wallet_id`.

### Reports it feeds

- The **cash count slip** (80 mm / A4): an E-wallet section per wallet (lines, app balance, SHORT/OVER, services and
  fees); the History list marks a wallet SHORT/OVER.
- **Reports › Sales › E-wallet services** (new): per day and wallet: cash-in and cash-out (how many, how much), fees
  earned, opening and closing balances, the check; print and CSV; branch and wallet filters.
- **Every sales report**: the fees as items of "E-wallet services" (profit = the fee); so "After expenses" (#211) too.
- **BIR**: the fees in the X/Z, E-1, 2550Q and 2551Q as sales; the amounts never; the Z's Less Withdrawal as above.
- Later: the Investigation's per-person checks (#131) can read wallet SHORT/OVER like the drawer's.

### Words (EN / Taglish)

| English | Taglish |
|---|---|
| Cash-in / Cash-out | Cash-in / Cash-out |
| Move money | Ilipat ang pera |
| Cash-in and cash-out today | Mga cash-in at cash-out ngayon |
| Should be in GCash now | Dapat nasa GCash ngayon |
| Balance in the GCash app now | Balance sa GCash app ngayon |
| Cash-in sent / Cash-out received | Naipadalang cash-in / Natanggap na cash-out |
| Collect from the customer (cash) | Singilin sa customer (cash) |
| Send from Lacson GCash | Ipadala mula sa Lacson GCash |
| Save and print invoice | I-save at i-print ang invoice |
| Paid from wallet / Not a shop wallet | Binayaran mula sa wallet / Hindi wallet ng shop |
| Cash-in and cash-out (net cash) | Cash-in at cash-out (net na cash) |

BIR's own labels (the invoice, the readings) stay in English in both languages, as today.

## Decisions for the owner (in a dialog; recommended first)

1. **The fee:** an invoiced service sale on the POS (recommended) · other income, no invoice (risk: a VAT-registered
   shop must invoice every sale) · a separate "Miscellaneous Invoice" series (its own serial numbers and registration).
2. **The Z-Reading:** the net cash of cash-in and cash-out inside "Less Withdrawal", layout unchanged (recommended) ·
   two new lines on the tape.
3. **Where to record:** both the Cash count page and a register button, one dialog (recommended) · Cash count only.
4. **Wallets:** several per branch, GCash, Maya and partner-outlet wallets (recommended) · one GCash for the shop.
5. **Maya as a register payment** when a Maya wallet takes sales (recommended: yes) · Maya for cash-in/out only.
6. **Closing:** with a wallet, the app's balance replaces #166's "GCash received" (recommended) · ask both.
7. **Opening:** ask the app's balance at every opening (recommended) · only at closing.
8. **Default fees:** GCash's suggested 1% cash-in / 2% cash-out, at least ₱10, the shop may change them (recommended) ·
   the shop types its own table first.
9. **Cash-out fee:** paid in GCash with the amount by default (recommended) · in cash by default.
10. **Cashiers may change a fee** for one customer, logged (recommended) · fixed to the table.
11. **Customers' bills payment** as a third service: later, after the accountant answers point 5 below (recommended) ·
    now.
12. **Who records:** everyone with Cash count and Sales, through the new permission (recommended) · only people the
    owner picks.
13. **Move money and adjustments:** owner/admin only (recommended) · cashiers may top up from the drawer.
14. **Service slip** (not an invoice) for the customer: on by default (recommended) · off.
15. **Fund-in fees** (top-up from the drawer): shown in the E-wallet report only (recommended) · also recorded as an
    expense.

## BIR and legal points for the owner or an accountant

No client may ever get a BIR penalty, so nothing ships to a paying shop before these are answered:

1. The cash-in / cash-out **amount is not the shop's sale or income** (no BIR issuance on store e-wallet agents found;
   GCash calls the outlet's earning a commission).
2. The **fee is a sale of a service**: an invoice for every fee at a VAT-registered shop, and at a non-VAT shop when the
   day's small sales pass ₱500 (RMC 77-2024); the POS invoices every sale, so both are met. Is the POS's own Sales
   Invoice right for it, or must fees go on a separate Service/Miscellaneous Invoice series?
3. **VAT** 12% inside the fee (VAT-registered) or **3% percentage tax** (non-VAT, or the 8% option); fees count toward
   the ₱3,000,000 threshold.
4. **Less Withdrawal** carrying the net cash-in/out (negative on a busy cash-in day) on a registered machine's Z; does
   this change need any notice to the RDO under RMO 24-2023 (the layout and words do not change)?
5. **Bills payment:** is the shop's sale the whole fee the customer pays (₱10) or only its commission (about ₱3; GCash
   keeps the rest)?
6. **GPO commissions:** does GCash or the distributor withhold tax on them (a Form 2307 to claim)? Unverified.
7. **RR 16-2023:** if a wallet is a GCash for Business merchant account above ₱500,000 a year, a customer's cash-out sent
   to it may be withheld on like a payment (1% of one-half). Keep cash-out on a personal or GPO wallet, or record the
   withholding as an adjustment and claim the 2307. The later ½% rate is unverified.
8. The **service slip** printed from the POS with "THIS DOCUMENT IS NOT VALID FOR CLAIM OF INPUT TAX": allowed as a
   supplementary document?
9. **Books:** the wallets' balances are the shop's assets and the amounts in and out are not income; the accountant
   books them (cash ↔ e-money).
10. **Not BIR:** GCash names its partner outlets as the places authorised for cash-in/out (with AMLA training). Whether
    a shop may offer the service from its own personal account is for GCash to answer; personal limits apply.

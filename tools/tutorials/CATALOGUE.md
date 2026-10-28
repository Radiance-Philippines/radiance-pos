# The tutorials' catalogue (#146)

Owner, 2026-10-28: "the tutorial vids are not enough"; dialog: Cashier extras, Items and stock, Customers, For the
owner, and "pls check all capabilities / menus / how the behaviour changes in the config/office/settings. The office
is not yet covered for admins / owners." Each clip is recorded in Taglish and English (`<id>.mp4`, `<id>.en.mp4`)
with Sinag's voice (#145), and shown only to the people with its screen (`core/Tutorials::ALL`: the module it needs).

Built from a read of every menu, screen and setting (2026-10-28). ✅ = recorded.

## At the cashier (sales)
| id | The task | Needs | |
|---|---|---|---|
| benta | Ring a sale | sales | ✅ |
| sc-pwd | A senior or PWD sale | sales | ✅ |
| return | A return | sales | ✅ |
| cash-count | The shift's cash count | cashups | ✅ |
| suspend | Hold a sale (Suspend) and finish it later (Suspended) | sales | |
| void | Void a sale with its reason, the VOID slip (before the day's Z) | sales_delete | |
| reprint | Find a sale in Daily Sales and print its receipt again | reports_sales | |
| quote | A quote or a work order, printed or emailed (when Settings > Invoice has them on) | sales + invoice_enable | |
| giftcard | Sell a gift card, and pay with one | giftcards | |
| new-customer-at-register | A new customer from the register (SC/PWD code and ID) | customers | |

## Stock (items, receivings)
| id | The task | Needs | |
|---|---|---|---|
| receiving | Receive a delivery | receivings | ✅ |
| supplier-order | Order from suppliers (Start from low stock) | receivings | ✅ |
| update-stock | Update an item's inventory by hand | items | ✅ |
| new-item | A new item with its barcode, cost, price and category | items | |
| barcodes | Print barcode labels for items | items | |
| stock-card | An item's stock card: every sale, receiving and count (Inventory Count Details) | items | |
| transfer | Move stock to another branch (Receivings > Requisition; 2+ branches) | receivings + both branches | |
| supplier-papers | File a supplier's DR with the photo reader, see what was not received | config | |
| special-discounts | Which categories get SC/PWD/NAAC/SP; the VAT-exempt medicine notice | items | |

## Customers
| id | The task | Needs | |
|---|---|---|---|
| customers | A customer's record: SC/PWD code and buyer ID, rewards, their sales | customers | |

## For the owner (Office, Reports, Settings)
| id | The task | Needs | |
|---|---|---|---|
| bir-z | The BIR forms and the Z-Reading | reports | ✅ |
| reports | The reports: today, a range, by item / person / payment; export and print | reports | |
| remittance | My Remittance and Daily Sales: each person's takings | everyone / reports_sales | |
| employees | A new employee: sign-in, language, permissions, menus, branches, "see the whole shop's sales" | employees | |
| settings-receipt | Receipt settings: the receipt type, print after sale, auto-return | config | |
| settings-cash | The opening fund: ask for the opening cash before selling | config | |
| settings-payments | The register's payment buttons (Cash / GCash) and cash rounding | config | |
| bir-setup | BIR setup: the shop's TIN and VAT, the machines, "Use this device", the footer's BIR badge | config | |
| notices | Post a notice on the Notice Board, and who sees it | notices | |
| expenses | Record an expense and its category | expenses | |
| activity-log | The activity log: who did what, printed for the BIR | config | |
| nte | A Notice to Explain from a person's records | employees | |
| training | Ask Radiance for a free training visit | config | |

## The team
| id | The task | Needs | |
|---|---|---|---|
| chat | The team's chat | anyone | ✅ |
| profile | Your profile: your language and your password | anyone | |

Left for Radiance (not the shop's): the setup wizard switch, branches, support access, the shop modes.

# The tutorials' catalogue (#146)

Owner, 2026-10-28: "the tutorial vids are not enough"; dialog: Cashier extras, Items and stock, Customers, For the
owner, and "pls check all capabilities / menus / how the behaviour changes in the config/office/settings. The office
is not yet covered for admins / owners." Each clip is recorded in Taglish and English (`<id>.mp4`, `<id>.en.mp4`)
with Sinag's voice (#145), and shown only to the people with its screen (`core/Tutorials::ALL`: the module it needs).
Posting a notice and the Settings tabs Tax and Email are Radiance support's alone (#275, owner, 2026-11-09): those clips
(`core/Tutorials::SYSTEM_ONLY`, marked "support" below) are offered to the system user only. The shop's own Settings tabs
are anyone's with Settings again since #320 (owner, 2026-11-11: "Ilang tab lang", "Anyone with Settings";
`core/SettingsTabs`): their clips are offered to whoever may save the tab (`Tutorials::SETTINGS_TABS`).

Built from a read of every menu, screen and setting, then a read-only sweep of every screen as the owner and as a
cashier (`sweep.cjs`, #151: 166 screens, 45 dialogs), 2026-10-28. ✅ = recorded with Sinag's voice (#145) in both languages.

## At the cashier (sales)
| id | The task | Needs | |
|---|---|---|---|
| benta | Ring a sale | sales | ✅ |
| sc-pwd | A senior or PWD sale | sales | ✅ |
| return | A return | sales | ✅ |
| cash-count | The shift's cash count | cashups | ✅ |
| suspend | Hold a sale (Suspend) and finish it later (Suspended) | sales | ✅ |
| void | Void a sale with its reason, the VOID slip (before the day's Z) | sales_delete | ✅ |
| reprint | Find a sale in Daily Sales and print its receipt again | reports_sales | ✅ |
| giftcard | Sell a gift card, and pay with one | giftcards | ✅ |
| shortcuts | The keyboard shortcuts: a whole sale with Alt + 1 to Alt + 9 | sales | ✅ |
| quote-invoice | A quote or an invoice from Register Mode; printed or emailed | sales + invoice_enable | ✅ |
| email-receipt | Email a receipt (Preview email), and share a sale in the chat | sales | ✅ |
| sale-note | A note on a completed sale (Daily Sales > the sale > Add note) | reports_sales | ✅ |

## Stock (items, receivings)
| id | The task | Needs | |
|---|---|---|---|
| receiving | Receive a delivery | receivings | ✅ |
| supplier-order | Order from suppliers (Start from low stock) | receivings | ✅ |
| update-stock | Update an item's inventory by hand | items | ✅ |
| new-item | A new item with its barcode, cost, price and category | items | ✅ |
| barcodes | Print barcode labels for items | items | ✅ |
| stock-card | An item's stock card: every sale, receiving and count (Inventory Count Details) | items | ✅ |
| transfer | Move stock to another branch (Receivings > Requisition; 2+ branches) | receivings + both branches | ✅ |
| supplier-papers | A delivery's DR on its receiving (Attach its DR, #205); the monthly statements in Supplier papers | config | ✅ |
| special-discounts | Which categories get SC/PWD/NAAC/SP; the VAT-exempt medicine notice | items | ✅ |
| items-import | Items from a CSV file (the template, the import, the errors it lists) | items | ✅ |
| bulk-edit | Change many items at once (Bulk Edit) | items | ✅ |
| item-kits | Item kits: one item made of several, sold together | item_kits | ✅ |
| attributes | Item attributes: hidden in every shop since #155 (owner: "Hide, keep data"), no tutorial | attributes | — |
| new-supplier | A new supplier with its BIR details: TIN, VAT, the ATC for the 2307 | suppliers | ✅ |
| return-to-supplier | Return goods to the supplier (Receivings > Return) | receivings | ✅ |
| receive-order | Receive a supplier order: the order's lines filled in | receivings | ✅ |
| receiving-fix | Reprint, change or delete a receiving | reports_receivings | ✅ |
| acknowledge | A stock or price update notice: read it and Acknowledge | notices | ✅ |

## Customers
| id | The task | Needs | |
|---|---|---|---|
| customers | A customer's record: SC/PWD code and buyer ID, rewards, their sales | customers | ✅ |
| customer-stats | A customer's Stats: their sales, total, average | customers | ✅ |
| customers-import | Customers from a CSV file | customers | ✅ |

## For the owner (Office, Reports, Settings)
| id | The task | Needs | |
|---|---|---|---|
| bir-z | The BIR forms and the Z-Reading | reports | ✅ |
| reports | The reports: today, a range, by item / person / payment; export and print | reports | ✅ |
| remittance | My Remittance and Daily Sales: each person's takings | everyone / reports_sales | ✅ |
| employees | A new employee, step by step (#253): sign-in, language, the job and the branch; the job decides what they may do (#275) | employees | ✅ |
| settings-receipt | Receipt settings: the receipt type, print after sale, auto-return | config | ✅ |
| settings-cash | The opening fund: ask for the opening cash before selling | config | ✅ |
| settings-payments | The register's payment buttons (Cash / GCash) and cash rounding | config | ✅ |
| bir-setup | BIR setup: the shop's TIN and VAT, the machines, "Use this device", the footer's BIR badge | config, support | ✅ |
| notices | Post a notice on the Notice Board, and who sees it | notices, support | ✅ |
| expenses | Record an expense and its category | expenses | ✅ |
| activity-log | The activity log: who did what, printed for the BIR | config | ✅ |
| nte | A Notice to Explain from a person's records | employees | ✅ |
| training | Ask Radiance for a free training visit | config | ✅ |
| home-cards | The Home screen: today, the week, low stock to order, best sellers, when the shop sells | anyone | ✅ |
| heatmap | When the shop sells: the suggested opening and closing time | reports_operations | ✅ |
| bir-books | The BIR books: X-Reading per cashier, SC/PWD/NAAC/SP sales books, 2550Q, 2551Q, 2307, the inventory list | reports | ✅ |
| settings-info | The shop's information on every receipt: name, address, logo, return policy | config | ✅ |
| settings-invoice | Turn on quotes, invoices and work orders, and their numbers | config | ✅ |
| settings-reward | Customer rewards: packages and points | config | ✅ |
| settings-email | Email for receipts and supplier orders (Setup & Conf > Email) | config, support | ✅ |
| backup | Download a backup of the shop now (General) | config | ✅ |

## The team
| id | The task | Needs | |
|---|---|---|---|
| chat | The team's chat | anyone | ✅ |
| profile | Your profile: your language and your password | anyone | ✅ |
| time-clock | Time in and out on the branch's PC with your own phone (Radiance Kasama scans the QR), and where the owner sees the hours (#220) | anyone, while the shop's time clock is on and phones may time in (hidden while `TimeClock::PHONES_PAUSED`, #344) | ✅ |

Left for Radiance (not the shop's): the setup wizard switch, branches, support access, the shop modes.

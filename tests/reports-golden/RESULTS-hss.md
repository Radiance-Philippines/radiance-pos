# Report golden master: hss

rpos-report against the reference app at 17ace1a (28 reports: summary_sales, summary_categories, summary_customers, summary_suppliers, summary_items, summary_employees, summary_taxes, summary_sales_taxes, detailed_sales, summary_discounts, summary_payments, summary_expenses_categories, summary_dashboards, graphical_summary_sales, graphical_summary_categories, graphical_summary_customers, graphical_summary_suppliers, graphical_summary_items, graphical_summary_employees, graphical_summary_taxes, graphical_summary_sales_taxes, graphical_summary_payments, graphical_summary_discounts, graphical_summary_expenses_categories, specific_customer, specific_employee, specific_supplier, specific_discount); 850e450 (4 reports: detailed_receivings, inventory_low, inventory_summary, inventory_rating), PHP 7.4.33 ICU 67.1, MariaDB 11.4.13-MariaDB, on the same shop, 2026-10-22.
Counts only (the fixtures hold client data and stay outside git). figures = displayed numbers compared, exact = model values compared, texts = displayed texts and dates, xss = texts the reference app's page shows altered by its xss_clean (a tab as a space, a percent sign cut) where the model text equals the engine text, pays = payment lists of multi-payment sales with the same payments in another order (MariaDB concatenates them in the order of its unstable filesort), ties = runs where the reference app ordered equal sort keys its own way (rows matched by content), REF! = the reference app failed and the engine answered, both! = both refused, DIFF = differences.

| report                                 |  runs | equal |   figures |     exact |   texts |   xss |  pays |  ties |   REF! | both! |  DIFF |
|----------------------------------------|------:|------:|----------:|----------:|--------:|------:|------:|------:|-------:|------:|------:|
| detailed_receivings                    |   100 |   100 |    780886 |   1012226 |  805482 |     0 |     0 |     0 |      0 |     0 |     0 |
| detailed_sales                         |    37 |    37 |   2662243 |   2509410 | 1826788 |     0 |     0 |     0 |      0 |     0 |     0 |
| graphical_summary_categories           |    10 |     8 |        47 |        53 |     106 |     0 |     0 |     0 |      2 |     0 |     0 |
| graphical_summary_customers            |    10 |     8 |        47 |      1116 |    1116 |     0 |     0 |     4 |      2 |     0 |     0 |
| graphical_summary_discounts            |    20 |    16 |        94 |        14 |      14 |     0 |     0 |     0 |      4 |     0 |     0 |
| graphical_summary_employees            |    10 |     8 |        47 |        55 |     110 |     0 |     0 |     2 |      2 |     0 |     0 |
| graphical_summary_expenses_categories  |    10 |    10 |        20 |         0 |       0 |     0 |     0 |     0 |      0 |     0 |     0 |
| graphical_summary_items                |    10 |     8 |        47 |      4646 |    4646 |     0 |     0 |     2 |      2 |     0 |     0 |
| graphical_summary_payments             |    11 |     8 |        47 |         8 |      16 |     0 |     0 |     0 |      2 |     1 |     0 |
| graphical_summary_sales                |    10 |     8 |        47 |       795 |    1590 |     0 |     0 |     0 |      2 |     0 |     0 |
| graphical_summary_sales_taxes          |    10 |     8 |        46 |         6 |      12 |     0 |     0 |     0 |      2 |     0 |     0 |
| graphical_summary_suppliers            |    10 |     8 |        47 |        16 |      32 |     0 |     0 |     0 |      2 |     0 |     0 |
| graphical_summary_taxes                |    10 |     8 |        46 |        10 |      20 |     0 |     0 |     0 |      2 |     0 |     0 |
| inventory_low                          |     1 |     1 |      2770 |      2770 |    4155 |     0 |     0 |     1 |      0 |     0 |     0 |
| inventory_rating                       |     5 |     5 |      7096 |      7096 |    1774 |     5 |     0 |     5 |      0 |     0 |     0 |
| inventory_summary                      |    15 |    15 |     32620 |     32620 |   26048 |     0 |     0 |     4 |      0 |     0 |     0 |
| specific_customer                      |   138 |   138 |      6126 |      5834 |    3370 |     0 |     0 |     0 |      0 |     0 |     0 |
| specific_discount                      |    94 |    94 |    875022 |    825505 |  598706 |     0 |     0 |     0 |      0 |     0 |     0 |
| specific_employee                      |    66 |    66 |    882876 |    832343 |  554812 |     0 |     0 |     0 |      0 |     0 |     0 |
| specific_supplier                      |   105 |    84 |       748 |       648 |     190 |     0 |     0 |     0 |     21 |     0 |     0 |
| summary_categories                     |    55 |    44 |      1270 |      1246 |     171 |     0 |     0 |     0 |     11 |     0 |     0 |
| summary_customers                      |    55 |    44 |     15980 |     15956 |    2248 |     0 |     0 |    11 |     11 |     0 |     0 |
| summary_dashboards                     |     5 |     5 |        60 |        60 |      15 |     0 |     0 |     0 |      0 |     0 |     0 |
| summary_discounts                      |   110 |    88 |       562 |       514 |      37 |     0 |     0 |     0 |     22 |     0 |     0 |
| summary_employees                      |    55 |    44 |      1189 |      1165 |     135 |     0 |     0 |     3 |     11 |     0 |     0 |
| summary_expenses_categories            |     5 |     5 |        10 |        10 |       0 |     0 |     0 |     0 |      0 |     0 |     0 |
| summary_items                          |    57 |    46 |     91795 |     91769 |   26154 |     0 |     0 |     5 |     11 |     0 |     0 |
| summary_payments                       |     8 |     7 |       121 |       115 |      32 |     0 |     0 |     0 |      1 |     0 |     0 |
| summary_sales                          |    58 |    47 |     13793 |     13766 |    1933 |     0 |     0 |     0 |     11 |     0 |     0 |
| summary_sales_taxes                    |    55 |    44 |       319 |       286 |      99 |     0 |     0 |     0 |     11 |     0 |     0 |
| summary_suppliers                      |    55 |    44 |       508 |       484 |      44 |     0 |     0 |     0 |     11 |     0 |     0 |
| summary_taxes                          |    57 |    46 |       497 |       462 |     116 |     0 |     0 |     0 |     11 |     0 |     0 |
| **total**                              |  1257 |  1102 |   5377026 |   5361004 | 3859971 |     5 |     0 |    37 |    154 |     1 |     0 |

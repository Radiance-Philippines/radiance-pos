# Report golden master: pgt

rpos-report against the reference app at 15024df (4 reports: detailed_receivings, inventory_low, inventory_summary, inventory_rating); 17ace1a (28 reports: summary_sales, summary_categories, summary_customers, summary_suppliers, summary_items, summary_employees, summary_taxes, summary_sales_taxes, detailed_sales, summary_discounts, summary_payments, summary_expenses_categories, summary_dashboards, graphical_summary_sales, graphical_summary_categories, graphical_summary_customers, graphical_summary_suppliers, graphical_summary_items, graphical_summary_employees, graphical_summary_taxes, graphical_summary_sales_taxes, graphical_summary_payments, graphical_summary_discounts, graphical_summary_expenses_categories, specific_customer, specific_employee, specific_supplier, specific_discount), PHP 7.4.33 ICU 67.1, MariaDB 11.4.13-MariaDB, on the same shop, 2026-10-22.
Counts only (the fixtures hold client data and stay outside git). figures = displayed numbers compared, exact = model values compared, texts = displayed texts and dates, xss = texts the reference app's page shows altered by its xss_clean (a tab as a space, a percent sign cut) where the model text equals the engine text, pays = payment lists of multi-payment sales with the same payments in another order (MariaDB concatenates them in the order of its unstable filesort), ties = runs where the reference app ordered equal sort keys its own way (rows matched by content), REF! = the reference app failed and the engine answered, both! = both refused, DIFF = differences.

| report                                 |  runs | equal |   figures |     exact |   texts |   xss |  pays |  ties |   REF! | both! |  DIFF |
|----------------------------------------|------:|------:|----------:|----------:|--------:|------:|------:|------:|-------:|------:|------:|
| detailed_receivings                    |    40 |    40 |     47296 |     56692 |   52704 |    28 |     0 |     0 |      0 |     0 |     0 |
| detailed_sales                         |    43 |    43 |    508582 |    482119 |  343352 |    24 |     8 |     0 |      0 |     0 |     0 |
| graphical_summary_categories           |    10 |    10 |        60 |        92 |     184 |     0 |     0 |     0 |      0 |     0 |     0 |
| graphical_summary_customers            |    10 |    10 |        60 |         6 |       6 |     0 |     0 |     0 |      0 |     0 |     0 |
| graphical_summary_discounts            |    20 |    20 |       120 |        14 |      14 |     0 |     0 |     0 |      0 |     0 |     0 |
| graphical_summary_employees            |    10 |    10 |        60 |        18 |      36 |     0 |     0 |     1 |      0 |     0 |     0 |
| graphical_summary_expenses_categories  |    10 |    10 |        20 |         0 |       0 |     0 |     0 |     0 |      0 |     0 |     0 |
| graphical_summary_items                |    10 |    10 |        60 |      2878 |    2878 |     0 |     0 |     4 |      0 |     0 |     0 |
| graphical_summary_payments             |    11 |    10 |        60 |        20 |      40 |     0 |     0 |     0 |      0 |     1 |     0 |
| graphical_summary_sales                |    10 |    10 |        60 |      1374 |    2748 |     0 |     0 |     0 |      0 |     0 |     0 |
| graphical_summary_sales_taxes          |    10 |    10 |        60 |        10 |      20 |     0 |     0 |     0 |      0 |     0 |     0 |
| graphical_summary_suppliers            |    10 |    10 |        60 |        22 |      44 |     0 |     0 |     0 |      0 |     0 |     0 |
| graphical_summary_taxes                |    10 |    10 |        60 |        16 |      32 |     0 |     0 |     0 |      0 |     0 |     0 |
| inventory_low                          |     1 |     1 |      1756 |      1756 |    2634 |     2 |     0 |     0 |      0 |     0 |     0 |
| inventory_rating                       |     5 |     5 |     21440 |     21440 |    5360 |     5 |     0 |     5 |      0 |     0 |     0 |
| inventory_summary                      |     6 |     6 |     28904 |     28904 |   23104 |    12 |     0 |     5 |      0 |     0 |     0 |
| specific_customer                      |   130 |   130 |      1334 |      1274 |     432 |     0 |     0 |     0 |      0 |     0 |     0 |
| specific_discount                      |   150 |   150 |    376193 |    356582 |  253658 |    18 |     6 |     0 |      0 |     0 |     0 |
| specific_employee                      |   107 |   107 |    382937 |    362992 |  238407 |    18 |     6 |     0 |      0 |     0 |     0 |
| specific_supplier                      |   105 |   105 |      1560 |      1281 |     630 |     0 |     0 |     1 |      0 |     0 |     0 |
| summary_categories                     |    40 |    40 |      1364 |      1340 |     190 |     0 |     0 |     0 |      0 |     0 |     0 |
| summary_customers                      |    40 |    40 |       308 |       284 |      12 |     0 |     0 |     0 |      0 |     0 |     0 |
| summary_dashboards                     |     5 |     5 |        30 |        30 |       5 |     0 |     0 |     0 |      0 |     0 |     0 |
| summary_discounts                      |    80 |    80 |       504 |       456 |      28 |     0 |     0 |     0 |      0 |     0 |     0 |
| summary_employees                      |    40 |    40 |       504 |       480 |      40 |     0 |     0 |     6 |      0 |     0 |     0 |
| summary_expenses_categories            |     5 |     5 |        10 |        10 |       0 |     0 |     0 |     0 |      0 |     0 |     0 |
| summary_items                          |    42 |    42 |     42957 |     42931 |   12206 |    16 |     0 |     8 |      0 |     0 |     0 |
| summary_payments                       |     8 |     8 |       173 |       165 |      50 |     0 |     0 |     0 |      0 |     0 |     0 |
| summary_sales                          |    43 |    43 |     19751 |     19724 |    2787 |     0 |     0 |     0 |      0 |     0 |     0 |
| summary_sales_taxes                    |    40 |    40 |       320 |       280 |     120 |     0 |     0 |     0 |      0 |     0 |     0 |
| summary_suppliers                      |    40 |    40 |       488 |       464 |      44 |     0 |     0 |     0 |      0 |     0 |     0 |
| summary_taxes                          |    42 |    42 |       516 |       474 |     132 |     0 |     0 |     0 |      0 |     0 |     0 |
| **total**                              |  1133 |  1132 |   1437607 |   1384128 |  941897 |   123 |    20 |    30 |      0 |     1 |     0 |

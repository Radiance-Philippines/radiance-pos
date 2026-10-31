# Report golden master: hss2y

rpos-report against the reference app at 17ace1a (2 reports: summary_sales, detailed_sales), PHP 7.4.33 ICU 67.1, MariaDB 11.4.13-MariaDB, on the same shop, 2026-10-22.
Counts only (the fixtures hold client data and stay outside git). figures = displayed numbers compared, exact = model values compared, texts = displayed texts and dates, xss = texts the reference app's page shows altered by its xss_clean (a tab as a space, a percent sign cut) where the model text equals the engine text, pays = payment lists of multi-payment sales with the same payments in another order (MariaDB concatenates them in the order of its unstable filesort), ties = runs where the reference app ordered equal sort keys its own way (rows matched by content), REF! = the reference app failed and the engine answered, both! = both refused, DIFF = differences.

| report                                 |  runs | equal |   figures |     exact |   texts |   xss |  pays |  ties |   REF! | both! |  DIFF |
|----------------------------------------|------:|------:|----------:|----------:|--------:|------:|------:|------:|-------:|------:|------:|
| detailed_sales                         |     1 |     1 |   3873239 |   3650462 | 2658828 |     0 |     0 |     0 |      0 |     0 |     0 |
| summary_sales                          |     2 |     1 |      5088 |      5087 |     726 |     0 |     0 |     0 |      1 |     0 |     0 |
| **total**                              |     3 |     2 |   3878327 |   3655549 | 2659554 |     0 |     0 |     0 |      1 |     0 |     0 |

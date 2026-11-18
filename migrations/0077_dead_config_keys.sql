-- radiance-pos migration 0077: 12 configuration keys nothing reads any more come out of every shop (owner, 2026-11-18,
-- #393: "Oo, alisin"). Their fields are gone from the Configuration screens and their code from the app:
--   login_form, fax, currency_code, recv_invoice_format,
--   bir_ptu_date (the PTU date lives on each machine, rpos_machines.ptu_date),
--   print_silently, print_header, print_footer, print_top_margin, print_left_margin, print_bottom_margin,
--   print_right_margin (what jsPrintSetup used to take).
-- The old values stay in the release backup that deploy/activate.sh takes before the migrations. Only these keys are
-- deleted; default_tax_1_name / _rate and default_tax_2_name / _rate are NOT in the list (new items and the wallet fees
-- still read them). Running it again deletes nothing.
DELETE FROM "app_config" WHERE "key" IN (
    'login_form', 'fax', 'currency_code', 'recv_invoice_format', 'bir_ptu_date',
    'print_silently', 'print_header', 'print_footer', 'print_top_margin', 'print_left_margin', 'print_bottom_margin', 'print_right_margin'
);

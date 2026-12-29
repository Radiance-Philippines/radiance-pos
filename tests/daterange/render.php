<?php
// The date range field as the pages draw it (Table_list::date_range), for tests/daterange/daterange.test.mjs:
//   php tests/daterange/render.php [time]   (time: a shop reporting by date and time)
require __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../../modules/table/Table_query.php';
require_once __DIR__ . '/../../modules/table/Table_list.php';
$time = ($argv[1] ?? '') === 'time';
$day = '2026-11-05'; // the calendars open on November 2026 (and December)
$from = $time ? ' 00:00:00' : '';
$to = $time ? ' 23:59:59' : '';
echo Table_list::date_range($day . $from, $day . $to, ['Today' => [$day . $from, $day . $to], 'Last month' => ['2026-11-01' . $from, '2026-11-30' . $to]],
    'm/d/Y', $time ? 'h:i:s A' : '', ['local' => true]);

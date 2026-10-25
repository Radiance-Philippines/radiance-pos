<?php
/*
 * "Date and time" (#90; Settings > Wika at rehiyon): Philippine time first (Asia/Manila), the date and time formats
 * each shown with today in that format (AM/PM only: owner 2026-10-21, register C-054), the date filter and the fiscal
 * year. A zone the shop saved that the list lacks stays chosen, so saving the tab does not move the shop's clock.
 */
use RposConfig\Form;
use RposConfig\Options;

$rpos_zone = $v('timezone') !== '' ? $v('timezone') : date_default_timezone_get();
$rpos_zones = ['Asia/Manila' => \Radiance\Lang::line('rpos_setup_timezone_manila')] + Options::timezones();
if (!isset($rpos_zones[$rpos_zone])) {
    $rpos_zones = [$rpos_zone => $rpos_zone] + $rpos_zones;
}
$rpos_now = new DateTimeImmutable('now');
$rpos_dates = [];
foreach (Options::DATEFORMATS as $rpos_format => $rpos_pattern) {
    $rpos_dates[$rpos_format] = $rpos_now->format($rpos_format) . ' (' . $rpos_pattern . ')';
}
$rpos_times = [];
foreach (Options::TIMEFORMATS as $rpos_format => $rpos_pattern) {
    $rpos_times[$rpos_format] = $rpos_now->format($rpos_format) . ' (' . $rpos_pattern . ')';
}

$rpos_body = Form::select_row('config_timezone', 'timezone', $rpos_zones, $rpos_zone, 'tw-col-4', help: 'rpos_setup_help_timezone')
    . Form::select_row('rpos_setup_dateformat', 'dateformat', Form::keep($rpos_dates, $v('dateformat')), $v('dateformat'), 'tw-col-3', help: 'rpos_setup_help_dateformat')
    . Form::select_row('rpos_setup_timeformat', 'timeformat', Form::keep($rpos_times, $v('timeformat')), $v('timeformat'), 'tw-col-3', help: 'rpos_setup_help_timeformat')
    . Form::checkbox_row('config_date_or_time_format', 'date_or_time_format', !in_array($v('date_or_time_format'), ['', '0'], true), null, 'tw-col-6', help: 'rpos_setup_help_date_or_time_format')
    . Form::select_row('config_financial_year', 'financial_year', Form::keep(Options::financial_years(), $v('financial_year')), $v('financial_year'), 'tw-col-3', help: 'rpos_setup_help_financial_year');

echo Form::section('locale_time', 'rpos_setup_locale_time', null, $rpos_body);

<?php
/*
 * "Language" (#90; Settings > Wika at rehiyon, and the setup wizard's last step, #91): only the languages radiance-pos
 * speaks (core/Lang::SUPPORTED, one line each). The list preselects the shop's stored language (register C-057:
 * OSPOS showed English on a Taglish shop and saving switched it).
 */
use RposConfig\Form;
use RposConfig\Options;

echo Form::section('locale_language', 'rpos_setup_locale_language', null,
    Form::select_row('config_language', 'language', Options::LANGUAGES, Options::language_choice($v('language_code', 'en-US'), $v('language', 'english')), 'tw-col-3', help: 'rpos_setup_help_language'));

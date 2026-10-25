<?php
/*
 * "Your shop" (#91; Settings > Impormasyon's fields, the setup wizard's first step): the name, logo, address, phone and
 * e-mail every receipt prints, each with what it is for. Saved by Rules::info's rules (section info_business) and,
 * for the logo, Logo::store; the form is multipart. Reads $v (the settings).
 */
use RposConfig\Form;

$logo = $v('company_logo');
$oob = false;
$logo_help = 'company_logo_help';
ob_start();
require dirname(__DIR__) . '/logo.php';
$rpos_logo = (string) ob_get_clean();

$rpos_body = Form::text_row('config_company', 'company', $v('company'), 'tw-col-6', true, ['autocomplete' => 'organization'], 'home', help: 'rpos_setup_help_company')
    . Form::row(Form::label('config_company_logo', 'company_logo'), Form::col('tw-col-6', $rpos_logo . Form::help('rpos_setup_help_company_logo', 'company_logo')))
    . Form::textarea_row('config_address', 'address', $v('address'), 'tw-col-6', true, ['rows' => '3', 'autocomplete' => 'street-address'], help: 'rpos_setup_help_address')
    . Form::text_row('config_phone', 'phone', $v('phone'), 'tw-col-6', false, ['type' => 'tel', 'inputmode' => 'tel', 'autocomplete' => 'tel', 'maxlength' => '120'], 'phone-alt', help: 'rpos_setup_help_phone')
    . Form::text_row('common_email', 'email', $v('email'), 'tw-col-6', false, ['type' => 'email', 'autocomplete' => 'email'], 'envelope', help: 'rpos_setup_help_email');

echo Form::section('info_business', 'rpos_setup_info_business', 'rpos_setup_info_business_intro', $rpos_body);

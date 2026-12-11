<?php
namespace Radiance;

/**
 * A password set again through Google whose link was removed meanwhile (core/GoogleLinks::reset_password, read again
 * inside its transaction; Aikido: a reset that outlived its link's removal): nothing was written.
 */
final class GoogleLinkGone extends \RuntimeException
{
    public function __construct()
    {
        parent::__construct('radiance-pos: the Google link is no longer open');
    }
}

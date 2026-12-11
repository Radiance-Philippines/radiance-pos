<?php
namespace Radiance;

/**
 * A new password saved after another password change meanwhile (core/NewPassword::save, read again inside its
 * transaction; Aikido: a request that checked the old password must not put it back over a newer one): nothing was written.
 */
final class NewPasswordGone extends \RuntimeException
{
    public function __construct()
    {
        parent::__construct('radiance-pos: a new password is no longer asked of this person');
    }
}

<?php
namespace Radiance\Flow;

/** A Connect error from Flow (its "code": unauthenticated, not_found, unavailable ...), or code "transport" when nothing answered */
final class FlowException extends \RuntimeException
{
    public function __construct(public readonly string $connectCode, string $message, public readonly int $httpStatus = 0)
    {
        parent::__construct($connectCode . ': ' . $message);
    }
}

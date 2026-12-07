<?php
namespace Radiance;

/**
 * A limit of the free plan reached (core/Plan::check): the plain message says which limit and that the paid plan lifts
 * it. Thrown inside the write's own transaction, so nothing is written.
 */
final class PlanLimit extends \RuntimeException
{
    /** @param string $limit a key of Plan::LIMITS */
    public function __construct(public readonly string $limit)
    {
        parent::__construct('radiance-pos: the free plan\'s limit of ' . $limit . ' is reached');
    }

    /** The person's words for it (language/<code>/rpos_plan_lang.php), in the page's language */
    public function text(): string
    {
        return Plan::message($this->limit);
    }
}

<?php
/**
 * The reporter wrapper of a detached Flow job (#405, core/Flow/Detached): started by /_flow/run in its own session with
 *   php tools/flow-detached.php <run/flow-detached/<job>.spec>
 * It runs the tool in the spec to its end (never killing it), appends its output to <job>.log, writes <job>.exit, and,
 * when the request has not already reported the job (the <job>.reported claim), sends Work/Complete to Radiance Flow.
 * Prints nothing. Exit code: the tool's (2 bad spec, 3 the request gave up before it started).
 */
if (PHP_SAPI !== 'cli') {
    exit(1);
}
require_once dirname(__DIR__) . '/core/autoload.php';
exit(Radiance\Flow\Detached::wrap((string) ($argv[1] ?? '')));

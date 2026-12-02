<?php

namespace App\Mcp\Support;

use InvalidArgumentException;

/**
 * A tool said no on a rule: a limit that was reached, a role that may not, a state that does not allow it. The
 * caller is told the message plainly, and the call is on record as "refused" (not "error", which is for what went
 * wrong on our side or in the arguments), so the activity list can show what the AI was turned away from.
 *
 * It is an InvalidArgumentException, which is what these refusals were before they had a name of their own, so code
 * that catches those still catches this: only the outcome on record is different.
 */
final class Refusal extends InvalidArgumentException {}

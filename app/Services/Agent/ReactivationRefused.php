<?php

namespace App\Services\Agent;

use RuntimeException;

/**
 * A reactivation request cannot be decided that way now, because a rule says no (it was already handled, or the agent is no
 * longer deactivated). The message is fit to tell an admin, word for word: the Reactivation Requests page shows it as it is.
 */
final class ReactivationRefused extends RuntimeException {}

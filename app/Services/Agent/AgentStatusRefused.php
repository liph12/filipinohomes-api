<?php

namespace App\Services\Agent;

use RuntimeException;

/**
 * An agent's status cannot be changed to that now, because a rule says no (today: "deactivated" is only for an agent
 * who has been away for the dormancy window). The message is fit to tell an admin, word for word.
 */
final class AgentStatusRefused extends RuntimeException {}

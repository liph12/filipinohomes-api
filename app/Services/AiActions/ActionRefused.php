<?php

namespace App\Services\AiActions;

use RuntimeException;

/**
 * A change that cannot be made now, with a message that is fit to tell the person on the confirm page (the record is
 * gone, a rule says no). Anything else that goes wrong is ours, and is not shown.
 */
final class ActionRefused extends RuntimeException {}

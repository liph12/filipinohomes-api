<?php

namespace App\Services\AiActions;

use RuntimeException;

/** The claim on an action is not this request's any more (it was too slow, and another took over). */
final class ClaimLost extends RuntimeException {}

<?php

namespace App\Services\VideoGeneration;

use RuntimeException;

/** The maths checker could not answer (not deployed, crashed, timed out, replied with something unreadable). The message is short and safe to show. */
class MathVerifyException extends RuntimeException
{
}

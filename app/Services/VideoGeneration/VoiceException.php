<?php

namespace App\Services\VideoGeneration;

use RuntimeException;

/** The local voice step failed (engine missing, model missing, synthesis error). The message is short and safe to show a teacher. */
class VoiceException extends RuntimeException
{
}

<?php

namespace App\Services\Documents\Curriculum;

use RuntimeException;

/** A curriculum could not be stored. The message is safe to show to the reviewer. */
final class CurriculumStoreException extends RuntimeException
{
}

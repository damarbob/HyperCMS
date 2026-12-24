<?php

namespace App\Data;

/**
 * Thrown when a request sends a find filter that must not reach a query.
 *
 * The message is meant for the caller of the API, so a controller can return it as it is.
 */
class InvalidFindException extends \InvalidArgumentException
{
}

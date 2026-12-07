<?php

namespace LaravelExpoUpdates\Exceptions;

/**
 * The uploaded zip does not describe a complete update (client error).
 */
class InvalidUpdateException extends \RuntimeException
{
}

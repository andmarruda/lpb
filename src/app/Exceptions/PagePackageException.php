<?php
namespace Andmarruda\Lpb\Exceptions;

/**
 * Thrown when a page cannot be exported to a package, or a package cannot
 * be imported (ADR 21). Renders as a 422 response.
 */
class PagePackageException extends InvalidValueException
{
}

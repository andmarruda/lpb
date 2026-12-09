<?php
namespace Andmarruda\Lpb\Exceptions;

/**
 * Thrown when translations are saved against a translations_version that
 * is no longer the language version's current one (ADR 22). Renders as a
 * 409 response with current_version.
 */
class TranslationsVersionConflictException extends TreeVersionConflictException
{
    public function __construct(int $currentVersion, int $expectedVersion, string $locale)
    {
        parent::__construct($currentVersion, $expectedVersion);
        $this->message = "The '{$locale}' translations changed (version {$currentVersion}, expected {$expectedVersion}); reload them and apply your changes again.";
    }
}

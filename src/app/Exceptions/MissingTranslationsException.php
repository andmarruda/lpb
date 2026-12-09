<?php
namespace Andmarruda\Lpb\Exceptions;

use Illuminate\Http\JsonResponse;

/**
 * Thrown when a language version whose missing-translation policy is
 * "block" is published while translations are missing (ADR 22). Renders
 * as a 409 response listing the missing translation keys.
 */
class MissingTranslationsException extends InvalidStateTransitionException
{
    /**
     * @param string $locale
     * @param string[] $missing Translation keys ("<node id>:<json pointer>")
     */
    public function __construct(string $locale, private array $missing)
    {
        parent::__construct("The '{$locale}' version cannot be published: " . count($missing) . ' translations are missing.');
    }

    /**
     * @return string[]
     */
    public function missing(): array
    {
        return $this->missing;
    }

    public function render(): JsonResponse
    {
        return new JsonResponse(['message' => $this->getMessage(), 'missing' => $this->missing], 409);
    }
}

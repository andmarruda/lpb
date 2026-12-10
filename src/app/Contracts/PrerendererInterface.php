<?php
namespace Andmarruda\Lpb\Contracts;

/**
 * Renders a payload's body markup on the server (ADR 23), so crawlers and
 * link previews read the page without running JavaScript. The frontend
 * packages hydrate it.
 */
interface PrerendererInterface
{
    /**
     * The markup that goes inside #lpb-app, or null to leave it empty (the
     * page is then built in the browser, as before). Never throws.
     */
    public function render(array $payload): ?string;
}

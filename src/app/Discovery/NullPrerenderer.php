<?php
namespace Andmarruda\Lpb\Discovery;

use Andmarruda\Lpb\Contracts\PrerendererInterface;

/**
 * The default: no server rendering, the body is built in the browser.
 */
class NullPrerenderer implements PrerendererInterface
{
    public function render(array $payload): ?string
    {
        return null;
    }
}

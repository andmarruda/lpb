<?php
namespace Andmarruda\Lpb\Discovery;

/**
 * A widget definition that writes its content as markdown (ADR 23), for
 * llms-full.txt and the page's .md version. Widgets without it are written
 * from their translatable text fields, in schema order.
 */
interface ProvidesMarkdown
{
    /**
     * @param array $config The widget's delivered config (references resolved)
     * @return string|null Null to fall back to the translatable fields; "" to write nothing
     */
    public function toMarkdown(array $config): ?string;
}

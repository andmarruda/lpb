<?php
namespace Andmarruda\Lpb\Discovery;

/**
 * A widget definition that adds schema.org data about its content (ADR 23).
 *
 * Return schema.org nodes. Two types are gathered instead of added as they
 * are: "Question" nodes become one FAQPage when the page has two or more,
 * and "Offer" nodes go under the publisher's makesOffer (and are dropped
 * when the host gave no publisher). Never return ratings or reviews the
 * publisher writes about itself.
 */
interface ProvidesStructuredData
{
    /**
     * @param array $config The widget's delivered config (references resolved)
     * @param array{url: string, locale: string|null} $page
     * @return list<array<string, mixed>>
     */
    public function structuredData(array $config, array $page): array;
}

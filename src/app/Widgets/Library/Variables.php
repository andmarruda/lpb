<?php
namespace Andmarruda\Lpb\Widgets\Library;

/**
 * The CSS custom properties each library widget reads (ADR 26), as listed
 * by WidgetDefinition::variables(). A node's styles may set them, so one
 * button can be recolored without changing the theme:
 * {"--lpb-color-primary": "#0F766E"}. Values follow the style rules.
 */
final class Variables
{
    private const PRIMARY = '--lpb-color-primary';
    private const CONTRAST = '--lpb-color-primary-contrast';
    private const SECONDARY = '--lpb-color-secondary';
    private const BORDER = '--lpb-color-border';
    private const MUTED = '--lpb-color-muted';
    private const RADIUS = '--lpb-radius';

    /** @var array<string, array<string, string>> Widget name → variable → what it sets */
    private const WIDGETS = [
        'button' => [self::PRIMARY => 'Button background (solid); text and border (outline, link)', self::CONTRAST => 'Button text (solid)', self::SECONDARY => 'Button background (secondary)', self::RADIUS => 'Corner radius'],
        'heading' => ['--lpb-font-heading' => 'Font when the node sets none', '--lpb-link-color' => 'Link color (default: the heading color)'],
        'text' => ['--lpb-link-color' => 'Link color (default: the text color, underlined)'],
        'animated-headline' => [self::PRIMARY => 'Rotating words', '--lpb-font-heading' => 'Font when the node sets none'],
        'icon' => [self::PRIMARY => 'Icon color', self::CONTRAST => 'Icon over a stacked background', self::RADIUS => 'Corner radius of a square view'],
        'icon-list' => [self::PRIMARY => 'Icon color'],
        'icon-box' => [self::PRIMARY => 'Icon color', '--lpb-link-color' => 'Title link color'],
        'image-box' => [self::RADIUS => 'Image corner radius', '--lpb-link-color' => 'Title link color'],
        'price-table' => ['--lpb-color-background' => 'Card background', '--lpb-color-text' => 'Card text', '--lpb-color-surface' => 'Header background', self::PRIMARY => 'Ribbon background', self::CONTRAST => 'Ribbon text', '--lpb-color-success' => 'Included feature icon', self::BORDER => 'Card and row borders', self::MUTED => 'Period and excluded features'],
        'price-list' => [self::BORDER => 'Dotted leader', self::MUTED => 'Descriptions', self::RADIUS => 'Image corner radius'],
        'social-icons' => [self::SECONDARY => 'Icon background', '--lpb-social-size' => 'Icon size', self::RADIUS => 'Corner radius'],
        'share-buttons' => [self::SECONDARY => 'Button background', self::RADIUS => 'Corner radius'],
        'call-to-action' => ['--lpb-color-surface' => 'Background (classic)', self::SECONDARY => 'Background (cover)', self::RADIUS => 'Corner radius'],
        'counter' => [self::PRIMARY => 'Number', self::MUTED => 'Title'],
        'countdown' => [self::PRIMARY => 'Box background', self::CONTRAST => 'Box text', self::RADIUS => 'Corner radius'],
        'progress-bar' => ['--lpb-color-info' => 'Bar (info)', '--lpb-color-success' => 'Bar (success)', '--lpb-color-warning' => 'Bar (warning)', '--lpb-color-danger' => 'Bar (danger)', self::BORDER => 'Track'],
        'progress-tracker' => [self::PRIMARY => 'Progress', self::BORDER => 'Track'],
        'star-rating' => ['--lpb-color-star' => 'Filled stars', self::BORDER => 'Empty stars'],
        'alert' => ['--lpb-color-info' => 'Info', '--lpb-color-success' => 'Success', '--lpb-color-warning' => 'Warning', '--lpb-color-danger' => 'Danger', self::RADIUS => 'Corner radius'],
        'tabs' => [self::PRIMARY => 'Active tab', self::BORDER => 'Borders', self::MUTED => 'Inactive tabs'],
        'accordion' => [self::BORDER => 'Borders', self::RADIUS => 'Corner radius'],
        'toggle' => [self::BORDER => 'Borders', self::RADIUS => 'Corner radius'],
        'testimonial' => [self::MUTED => 'Name and role'],
        'testimonial-carousel' => [self::PRIMARY => 'Active dot', self::BORDER => 'Dots'],
        'image-carousel' => [self::PRIMARY => 'Active dot', self::BORDER => 'Dots'],
        'media-carousel' => [self::PRIMARY => 'Active dot', self::BORDER => 'Dots'],
        'blockquote' => [self::PRIMARY => 'Bar', self::MUTED => 'Citation'],
        'divider' => [self::BORDER => 'Line', self::MUTED => 'Text'],
        'nav-menu' => [self::PRIMARY => 'Current and hovered item', self::RADIUS => 'Submenu corner radius'],
        'form' => [self::PRIMARY => 'Submit button', self::BORDER => 'Fields', '--lpb-color-danger' => 'Errors', '--lpb-color-success' => 'Sent message', self::RADIUS => 'Corner radius'],
        'flip-box' => [self::PRIMARY => 'Front', self::SECONDARY => 'Back', self::RADIUS => 'Corner radius'],
        'hotspot' => [self::PRIMARY => 'Markers', '--lpb-color-text' => 'Tooltip text', self::RADIUS => 'Tooltip corner radius'],
        'table-of-contents' => [self::BORDER => 'Border', self::RADIUS => 'Corner radius'],
        'video-playlist' => [self::PRIMARY => 'Current item', self::BORDER => 'Borders', self::MUTED => 'Durations'],
        'author-box' => [self::PRIMARY => 'Links', self::BORDER => 'Border', self::MUTED => 'Bio'],
        'text-path' => [self::PRIMARY => 'Text and link color'],
        'scrollytelling' => ['--lpb-scrolly-card-bg' => 'Text card background', '--lpb-scrolly-card-color' => 'Text card text', self::PRIMARY => 'Progress bar'],
        'scene' => ['--lpb-scene-caption-bg' => 'Caption background', '--lpb-scene-caption-color' => 'Caption text', '--lpb-scene-height' => 'Stage height'],
    ];

    /**
     * @return array<int, array{name: string, label: string}>
     */
    public static function for(string $widget): array
    {
        $variables = [];
        foreach (self::WIDGETS[$widget] ?? [] as $name => $label) {
            $variables[] = ['name' => $name, 'label' => $label];
        }
        return $variables;
    }
}

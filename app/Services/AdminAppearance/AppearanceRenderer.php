<?php

namespace App\Services\AdminAppearance;

final class AppearanceRenderer
{
    private const PROTECTED = ':not([data-xb-protected="true"])';
    private const ENABLED = ':not(:disabled,[disabled],[data-disabled],[aria-disabled="true"],[aria-busy="true"],[data-xb-danger="true"])';
    private const LIMIT = 98304;
    private const LIGHT_ROOT = ':root:not(.dark) ';
    private const FLOATING = [
        'dialog' => 'background', 'popover' => 'popover', 'dropdown' => 'popover',
        'select-panel' => 'popover', 'tooltip' => 'popover',
    ];
    private const SURFACES = AppearanceValues::GLASS + self::FLOATING;
    private const MIN_FLOATING_BLUR = 6;

    private static function url(string $revision, string $key): string
    {
        if (!AppearanceLibrary::validRevision($revision) || !preg_match('/\A[0-9]{2}\z/', $key)) {
            AppearanceStorage::broken();
        }
        return '/_xb/appearance/' . $revision . '/' . $key;
    }

    public static function render(array $manifest, string $variables, array $choices = []): string
    {
        $modes = AppearanceCss::merge($manifest['rules'], $manifest['extension']['base_image_count']);
        $glass = [];
        if (isset($manifest['config']['configs'])) {
            [$modes, $glass] = AppearanceBindings::apply($modes, $manifest['config']['configs'], $choices);
        }
        $css = $variables;
        foreach ($modes as $mode => $targets) {
            $root = $mode === 'dark' ? ':root.dark ' : self::LIGHT_ROOT;
            // Table surfaces precede header and hover so their fixed cells can override the base.
            foreach (AppearanceValues::PARTS as $part) {
                $shared = isset(self::SURFACES[$part]) ? $glass : [];
                if (!isset($targets[$part]) && !$shared) {
                    continue;
                }
                $states = $targets[$part] ?? ['base' => []];
                $order = ['base', ...AppearanceValues::VARIANTS, 'hover',
                    ...array_map(fn ($v) => $v . ':hover', AppearanceValues::VARIANTS), 'current'];
                foreach ($order as $state) {
                    if (isset($states[$state])) {
                        $css .= self::block($root, $part, $state, $states[$state], $manifest['revision'], $shared);
                        if (strlen($css) > self::LIMIT) {
                            AppearanceImage::quota('style.css');
                        }
                    }
                }
            }
        }
        if (!empty($manifest['config']['effects']['interactions'])) {
            $css .= self::rule(':root', AppearanceEffects::variables($manifest['config']['effects']));
        }
        if (strlen($css) > self::LIMIT) {
            AppearanceImage::quota('style.css');
        }
        if (!$css || str_contains($css, '<')) {
            AppearanceStorage::broken();
        }
        return $css;
    }

    private static function block(string $root, string $part, string $state, array $props, string $revision, array $shared): string
    {
        $base = $root . '[data-xb="' . $part . '"]' . self::PROTECTED;
        $target = $base;
        $extra = '';
        $menu = in_array($part, ['menu-item', 'menu-group'], true);
        if ($menu || $part === 'button') {
            $target .= self::ENABLED . ':not([aria-invalid="true"],:focus-visible)';
        } elseif (in_array($part, ['input', 'textarea', 'select'], true)) {
            // Keep text and its surface together. Focus and validation own the border and ring.
            $target .= self::ENABLED;
            $surface = array_intersect_key($props, array_flip(['background-color', 'color', 'border-radius']));
            $extra .= self::rule($target, $surface);
            if ($part !== 'select' && isset($surface['color'], $surface['background-color'])) {
                $extra .= self::rule($target . '::placeholder', ['color' => 'inherit', 'opacity' => '0.7']);
            }
            $props = array_diff_key($props, $surface);
            $target .= ':not([aria-invalid="true"],:focus)';
        }
        if ($menu) {
            $active = $part === 'menu-item' ? '[aria-current="page"]' : '[data-active="true"]';
            if ($state === 'current') {
                $target .= $active;
            } elseif ($state === 'hover') {
                $target .= ':not(' . $active . '):hover';
            } else {
                // Unselected colors must not erase the panel's own active highlight.
                $normal = array_intersect_key($props, array_flip(['background-color', 'color']));
                $extra .= self::rule($target . ':not(' . $active . ')', $normal);
                $props = array_diff_key($props, $normal);
            }
            $metrics = array_intersect_key($props, array_flip(['padding-block', 'font-weight']));
            if ($metrics) {
                $expanded = $target . ':not([data-xb-collapsed="true"])';
                $extra .= self::rule($expanded, $metrics);
                $extra .= '@media(max-width:63.999rem){' . self::rule($expanded, ['min-height' => '36px']) . '}';
                $props = array_diff_key($props, $metrics);
            }
        } elseif ($part === 'button') {
            $variant = explode(':', $state)[0];
            if (in_array($variant, AppearanceValues::VARIANTS, true)) {
                $target .= '[data-variant="' . $variant . '"]';
            }
            if (str_ends_with($state, 'hover')) {
                $target .= ':hover';
            }
        } elseif (in_array($part, ['table', 'table-head', 'table-hover'], true)) {
            $table = '[data-xb="table"]' . self::PROTECTED;
            $target = $root . $table . match ($part) {
                'table-head' => '>thead',
                'table-hover' => '>tbody>tr:hover' . self::PROTECTED,
                default => '',
            };
            if ($part === 'table' && isset($props['border-color'])) {
                // Tailwind draws the separators on the head, rows and sticky cells, not the table.
                $border = ['border-color' => $props['border-color']];
                // Only drag targets and the dragged row use the border as a status indicator.
                $rows = $target . '>:is(thead,tbody)>tr:not([draggable="true"][data-xb-protected="true"])';
                $extra .= self::rule(implode(',', [
                    $target . '>thead',
                    $rows,
                    $rows . '>[data-xb-sticky]' . self::PROTECTED,
                ]), $border);
                // Plugin rows stack below md. Only desktop cells should inherit the row separators.
                $extra .= self::fixedBorders($target, 'true');
                $extra .= '@media(min-width:48rem){' . self::fixedBorders($target, 'md') . '}';
                // Keep :has() separate so unsupported browsers still paint the separators.
                $extra .= self::rule($root . 'div' . self::PROTECTED . ':has(>' . $table . ')', $border);
            }
            if (isset($props['background-color'])) {
                $sticky = $target . match ($part) {
                    // A selected row still inherits table text. Exclude it from hover, not the base surface.
                    'table-head' => '>tr' . self::PROTECTED . '>th',
                    'table-hover' => '>td',
                    default => '>:is(thead,tbody)>tr>:is(th,td)',
                } . '[data-xb-sticky]' . self::PROTECTED;
                $color = $props['background-color'];
                // Composite translucent colors on a solid surface so scrolled text cannot show through.
                $extra .= self::rule($sticky, ['background' => "linear-gradient($color,$color) var(--card)"]);
            }
        }
        if ($part === 'sidebar') {
            $sizes = [];
            foreach (['width', 'margin'] as $name) {
                if (isset($props[$name])) {
                    $sizes['--xb-sidebar-' . $name] = $props[$name];
                    unset($props[$name]);
                }
            }
            if ($sizes) {
                $extra .= '@media(min-width:64rem){' . self::rule($target . '[data-xb-expanded="true"]', $sizes) . '}';
            }
        }
        if (isset($props['background-image'])) {
            $props['background-image'] = preg_replace_callback('/asset\((\d{2})\)/',
                fn ($m) => 'url("' . self::url($revision, $m[1]) . '")', $props['background-image']);
            $props['background-repeat'] = 'no-repeat';
        }
        if (isset($props['border-width'])) {
            $props['border-style'] = 'solid';
        }
        if (isset($props['transition'])) {
            $extra .= '@media(prefers-reduced-motion:reduce){' . self::rule($target, ['transition' => 'none']) . '}';
            $extra .= self::rule($base . ':is(:disabled,[disabled],[data-disabled],[aria-disabled="true"])', ['transition' => 'none']);
        }
        if ($shared) {
            $extra .= self::sharedGlass($root, $part, $target, $props, $shared);
        } elseif (isset(AppearanceValues::GLASS[$part])) {
            $glass = $solid = [];
            if (isset($props['backdrop-filter'])) {
                $glass['backdrop-filter'] = $props['backdrop-filter'];
                $solid['backdrop-filter'] = 'none';
                unset($props['backdrop-filter']);
            }
            if (str_starts_with($props['background-color'] ?? '', 'rgba(')
                && !preg_match('/,1(?:\.0+)?\)$/', $props['background-color'])) {
                $glass['background-color'] = $props['background-color'];
                $solid['background-color'] = 'var(--' . AppearanceValues::GLASS[$part] . ')';
                unset($props['background-color']);
            }
            if ($glass) {
                $props += $solid;
                $extra .= '@supports(backdrop-filter:blur(1px)){' . self::rule($target, $glass) . '}'
                    . '@media(prefers-reduced-transparency:reduce){' . self::rule($target, $solid) . '}';
            }
        }
        return self::rule($target, $props) . $extra;
    }

    /** Only validated bindings reach this code. Raw package CSS cannot opt other parts into glass. */
    private static function sharedGlass(string $root, string $part, string $target, array &$props, array $shared): string
    {
        $color = $props['background-color'] ?? 'var(--' . self::SURFACES[$part] . ')';
        $alpha = 1.0;
        if (str_starts_with($color, 'rgba(')) {
            // Replace the alpha of the original color instead of multiplying two opacities.
            $comma = strrpos($color, ',');
            $alpha = (float) substr($color, $comma + 1, -1);
            $color = 'rgb(' . substr($color, 5, $comma - 5) . ')';
        }
        $alpha = (float) ($shared['background-color'] ?? $alpha);
        // A binding is 'none' or 'Npx'. Only the original stylesheet wraps the size in blur().
        $blur = $shared['backdrop-filter'] ?? $props['backdrop-filter'] ?? 'none';
        $pixels = str_starts_with($blur, 'blur(') ? (int) substr($blur, 5) : (int) $blur;
        $props['background-color'] = $color;
        $props['backdrop-filter'] = 'none';
        $fallback = '';
        if ($part === 'tooltip') {
            // The default tooltip uses inverse text, unlike a translucent popover.
            $props['color'] ??= 'var(--popover-foreground)';
            // Recharts renders its own floating panel with an inline white background.
            $chart = $root . '.recharts-default-tooltip' . self::PROTECTED;
            $fallback = self::rule($chart, [
                'background-color' => $color . '!important', 'color' => $props['color'],
                'border-color' => 'var(--border)!important', 'backdrop-filter' => 'none',
            ]);
            // Keep the series color as a marker, and the panel foreground for readable labels.
            $item = $chart . ' .recharts-tooltip-item';
            $fallback .= self::rule($item, ['border-inline-start' => '3px solid currentColor', 'padding-inline-start' => '6px']);
            $fallback .= self::rule($item . '>span', ['color' => $props['color']]);
        }
        if ($alpha >= 1) {
            return $fallback;
        }
        if (isset(self::FLOATING[$part])) {
            $pixels = max(self::MIN_FLOATING_BLUR, $pixels);
        }
        $percent = (int) round($alpha * 100);
        $layer = [
            'background-color' => "color-mix(in srgb,$color $percent%,transparent)",
            'backdrop-filter' => $pixels ? "blur({$pixels}px)" : 'none',
        ];
        $overlay = '';
        if ($part === 'dialog') {
            // One continuous surface, including the existing heading and footer in node editors.
            $layer['--xb-heading'] = 'transparent';
            if ($root === self::LIGHT_ROOT) {
                $overlay = self::rule($root . '[data-xb-dialog-overlay]', ['background-color' => 'rgba(0,0,0,0.2)']);
            }
        }
        if (isset($chart)) {
            $overlay = self::rule($chart, [
                'background-color' => $layer['background-color'] . '!important',
                'backdrop-filter' => $layer['backdrop-filter'],
            ]);
        }
        return $fallback . '@supports (backdrop-filter:blur(1px)) and (background-color:color-mix(in srgb,black,transparent)){'
            . '@media not all and (prefers-reduced-transparency:reduce){'
            . self::rule($target, $layer) . $overlay . '}}';
    }

    private static function fixedBorders(string $table, string $sticky): string
    {
        // Collapsed borders scroll under opaque sticky cells. Paint existing lines on the cells.
        $fixed = $table . ':has(>thead>tr>th[data-xb-sticky="' . $sticky . '"])';
        return self::rule($fixed, ['border-collapse' => 'separate', 'border-spacing' => '0'])
            . self::rule($fixed . '>thead>tr,' . $fixed . '>:is(thead,tbody)>tr>:is(th,td)', [
                'border-bottom' => 'inherit',
            ]);
    }

    private static function rule(string $target, array $props): string
    {
        if (!$props) {
            return '';
        }
        $out = $target . '{';
        foreach ($props as $name => $value) {
            $out .= $name . ':' . $value . ';';
        }
        return $out . '}';
    }
}

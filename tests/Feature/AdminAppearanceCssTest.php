<?php

namespace Tests\Feature;

use App\Exceptions\ApiException;
use App\Services\AdminAppearance\AppearanceCss;
use App\Services\AdminAppearance\AppearanceRenderer;
use Tests\TestCase;

class AdminAppearanceCssTest extends TestCase
{
    private function render(string $css): string
    {
        $compiled = (new AppearanceCss())->compile($css);
        return AppearanceRenderer::render([
            'rules' => $compiled['rules'], 'extension' => ['base_image_count' => count($compiled['assets'])], 'revision' => str_repeat('a', 32),
        ], '');
    }

    public function test_limited_grammar_rejects_invalid_styles_with_a_position(): void
    {
        $shell = '[data-xb="shell"]';
        $invalid = [
            'body{color:#abcdef}', '@import "styles.css";', '@keyframes spin{}', '@media screen{}',
            "{$shell}{}", "{$shell}{background-color:red}", "{$shell}{animation:none}", "{$shell}{animation-name:slide}",
            "{$shell}{background-image:url(\"https://example.org/img.webp\")}",
            "{$shell}{background-image:url(assets/test.png)}", "{$shell}{background-color:#abcdef!important}",
            "{$shell}{background-color:var(--xb-sidebar-width)}", "{$shell}{background-color:#000000} trailing",
            "{$shell}{width:230px}", "{$shell}{background-size:200% 200%}", "{$shell}{display:none}",
            "{$shell}{background-color:#abcdef; @media all{}}", "{$shell}{background-color:rgba(256,0,0,1)}",
            '[data-xb="login-card"]{background-color:rgba(0,0,0,0.8)}',
            '[data-xb="card"]{background-color:rgba(0,0,0,0.69)}',
            '[data-xb="button"][data-variant="destructive"]{color:#ffffff}',
            '[data-xb="menu-item"]:hover{box-shadow:inset 3px 0 0 #abcdef}',
            '[data-xb="card"]{box-shadow:0 0 40px #abcdef}',
            '[data-xb="table"] td{color:#112233}', '[data-xb="menu-item"]{color:rgba(0,0,0,0.4)}',
            '[data-xb="sidebar"]{width:300px}', '[data-xb="content"]{--primary:#abcdef}',
            '[data-xb="button"]{transition:all 100ms ease}', "{$shell}{background-color:#123456",
        ];
        foreach ($invalid as $css) {
            try {
                $this->render($css);
                $this->fail('Expected rejection of ' . $css);
            } catch (ApiException $e) {
                $this->assertSame(422, $e->getCode(), $css);
                $this->assertStringContainsString('style.css', $e->getMessage());
            }
        }
    }

    public function test_dark_wallpaper_must_not_inherit_gradient_only_size(): void
    {
        $css = '[data-xb="shell"]{background-image:linear-gradient(120deg,#000000,#abcdef);background-size:200% 200%}'
            . "\n" . ':root.dark [data-xb="shell"]{background-image:url("assets/night.webp");';
        try {
            $this->render($css . '}');
            $this->fail('Incompatible sizes');
        } catch (ApiException $e) {
            $this->assertSame(422, $e->getCode());
            $this->assertStringContainsString('dark / shell / background-size', $e->getMessage());
        }
        $result = $this->render($css . 'background-size:cover}');
        $this->assertStringContainsString('/_xb/appearance/' . str_repeat('a', 32) . '/00', $result);
        $this->assertSame(1, substr_count($result, '200% 200%'));
        $this->assertStringNotContainsString('night.webp', $result);
        $this->assertStringNotContainsString('200%', $this->render('[data-xb="shell"]{background-image:linear-gradient(90deg,#000000,#ffffff)}'));
    }

    public function test_real_component_states_and_responsive_fallbacks(): void
    {
        $css = <<<'CSS'
[data-xb="header"]{backdrop-filter:blur(12px);background-color:rgba(1, 2, 3, 0.8)}
[data-xb="sidebar"]{width:248px;margin:12px;border-radius:16px}
[data-xb="button"][data-variant="outline"]:hover{color:var(--primary);transition:color 200ms ease-in-out}
[data-xb="menu-item"][aria-current="page"]{box-shadow:inset 3px 0 0 #2454C6}
:root.dark [data-xb="menu-item"]:hover{background-color:#232425}
:root:not(.dark) [data-xb="card"]{border-color:#ff1122}
[data-xb="table"] > thead{background-color:var(--muted)}
[data-xb="table"] > tbody > tr:hover{background-color:rgba(1,2,3,0.3)}
CSS;
        $result = $this->render($css);
        foreach (['data-xb-sticky', 'data-xb-danger', 'aria-busy', 'aria-invalid', 'data-xb-protected',
            'data-xb-expanded', 'prefers-reduced-transparency', 'prefers-reduced-motion',
            ':not([aria-current="page"]):hover', '--xb-sidebar-margin:12px', 'var(--background)'] as $needle) {
            $this->assertStringContainsString($needle, $result);
        }
        $this->assertSame(1, substr_count($result, '#ff1122'));
        $this->assertStringNotContainsString('<', $result);
    }

    public function test_glass_uses_browser_support_and_transparency_preference_at_every_width(): void
    {
        foreach (['card' => 'card', 'header' => 'background', 'sidebar' => 'sidebar'] as $part => $fallback) {
            $selector = '[data-xb="' . $part . '"]';
            $css = $this->render($selector . '{background-color:rgba(1,2,3,0.8);backdrop-filter:blur(12px)}');
            $this->assertStringNotContainsString('min-width:', $css);
            foreach ([':root.dark ', ':root:not(.dark) '] as $root) {
                $target = $root . $selector . ':not([data-xb-protected="true"])';
                $solid = $target . '{backdrop-filter:none;background-color:var(--' . $fallback . ');}';
                $glass = $target . '{backdrop-filter:blur(12px);background-color:rgba(1,2,3,0.8);}';
                $this->assertStringContainsString($solid . '@supports(backdrop-filter:blur(1px)){' . $glass . '}'
                    . '@media(prefers-reduced-transparency:reduce){' . $solid . '}', $css);
            }
        }

        $layout = $this->render('[data-xb="sidebar"]{width:248px;margin:12px}');
        $this->assertStringContainsString('@media(min-width:64rem){:root.dark [data-xb="sidebar"]'
            . ':not([data-xb-protected="true"])[data-xb-expanded="true"]{--xb-sidebar-width:248px;--xb-sidebar-margin:12px;}', $layout);
    }

    public function test_form_surface_stays_readable_while_the_panel_controls_focus_and_error_borders(): void
    {
        foreach (['input', 'textarea', 'select'] as $field) {
            $css = $this->render('[data-xb="' . $field . '"] {color:#FFFFFF; background-color:#224670;'
                . 'border-radius:15px; border-color:#80A0CC; border-width:2px}');
            foreach ([':root.dark ', ':root:not(.dark) '] as $root) {
                $surface = $root . '[data-xb="' . $field . '"]:not([data-xb-protected="true"])'
                    . ':not(:disabled,[disabled],[data-disabled],[aria-disabled="true"],[aria-busy="true"],[data-xb-danger="true"])';
                $this->assertStringContainsString($surface . '{color:#FFFFFF;background-color:#224670;border-radius:15px;}', $css);
                if ($field !== 'select') {
                    $this->assertStringContainsString($surface . '::placeholder{color:inherit;opacity:0.7;}', $css);
                }
                $this->assertStringContainsString($surface . ':not([aria-invalid="true"],:focus)'
                    . '{border-color:#80A0CC;border-width:2px;border-style:solid;}', $css);
            }
        }
    }

    public function test_table_border_color_reaches_frame_and_separators_without_overriding_drag_indicators(): void
    {
        $css = $this->render('[data-xb="table"] {border-color:#13A941}');
        $guard = ':not([data-xb-protected="true"])';
        $table = '[data-xb="table"]' . $guard;
        foreach ([':root.dark ', ':root:not(.dark) '] as $root) {
            $rows = $root . $table . '>:is(thead,tbody)>tr:not([draggable="true"][data-xb-protected="true"])';
            $this->assertStringContainsString($root . $table . '>thead,' . $rows . ','
                . $rows . '>[data-xb-sticky]' . $guard . '{border-color:#13A941;}', $css);
            $this->assertStringContainsString($root . 'div' . $guard . ':has(>' . $table . '){border-color:#13A941;}', $css);
            $fixed = $root . $table . ':has(>thead>tr>th[data-xb-sticky="true"])';
            $this->assertStringContainsString($fixed . '{border-collapse:separate;border-spacing:0;}', $css);
            $this->assertStringContainsString($fixed . '>thead>tr,' . $fixed
                . '>:is(thead,tbody)>tr>:is(th,td){border-bottom:inherit;}', $css);
        }
        $this->assertStringNotContainsString('border-width', $css);
        $this->assertStringNotContainsString('border-style', $css);
        $this->assertStringNotContainsString('border-collapse', $this->render('[data-xb="table"] {background-color:#FFFFFF}'));
    }

    public function test_plugin_separators_are_drawn_by_cells_only_at_the_sticky_breakpoint(): void
    {
        $css = $this->render('[data-xb="table"] {border-color:#13A941}');
        foreach ([':root.dark ', ':root:not(.dark) '] as $root) {
            $table = $root . '[data-xb="table"]:not([data-xb-protected="true"])';
            $fixed = $table . ':has(>thead>tr>th[data-xb-sticky="md"])';
            $desktop = '@media(min-width:48rem){' . $fixed . '{border-collapse:separate;border-spacing:0;}'
                . $fixed . '>thead>tr,' . $fixed . '>:is(thead,tbody)>tr>:is(th,td){border-bottom:inherit;}}';
            $this->assertStringContainsString($desktop, $css);
            $this->assertStringNotContainsString($fixed, str_replace($desktop, '', $css));
        }
        $this->assertStringNotContainsString('.border-l', $css);
        $this->assertStringNotContainsString('border-left-width', $css);
    }

    public function test_fixed_columns_keep_header_and_hover_colors_over_the_table_background(): void
    {
        $css = $this->render(<<<'CSS'
[data-xb="table"] > thead {background-color:#F5CAE8}
[data-xb="table"] > tbody > tr:hover {background-color:rgba(59,193,174,0.84)}
[data-xb="table"] {background-color:#FAF1DC}
CSS);
        $guard = ':not([data-xb-protected="true"])';
        foreach ([':root.dark ', ':root:not(.dark) '] as $root) {
            $table = $root . '[data-xb="table"]' . $guard;
            $cell = '[data-xb-sticky]' . $guard . '{background:linear-gradient(';
            $base = $table . '>:is(thead,tbody)>tr>:is(th,td)' . $cell . '#FAF1DC';
            $head = $table . '>thead>tr' . $guard . '>th' . $cell . '#F5CAE8';
            $hover = $table . '>tbody>tr:hover' . $guard . '>td' . $cell . 'rgba(59,193,174,0.84)';
            foreach ([$base, $head, $hover] as $part) {
                $this->assertStringContainsString($part, $css);
            }
            $this->assertLessThan(strpos($css, $head), strpos($css, $base));
            $this->assertLessThan(strpos($css, $hover), strpos($css, $base));
        }
    }

    public function test_modified_rules_from_disk_are_revalidated(): void
    {
        $this->expectException(ApiException::class);
        AppearanceCss::merge([['any', 'button', 'base', ['color' => 'red;display:none']]], 0);
    }
}

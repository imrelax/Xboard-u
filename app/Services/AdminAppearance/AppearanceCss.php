<?php

namespace App\Services\AdminAppearance;

use App\Exceptions\ApiException;
use Wikimedia\CSS\Objects\CSSFunction;
use Wikimedia\CSS\Objects\Declaration;
use Wikimedia\CSS\Objects\QualifiedRule;
use Wikimedia\CSS\Objects\Token;
use Wikimedia\CSS\Parser\Parser;
use Wikimedia\CSS\Util;

/** Author CSS is only used at install time. The manifest stores typed targets and checked values. */
final class AppearanceCss
{
    public function compile(string $css): array
    {
        if (strlen($css) > 65536) {
            AppearanceImage::quota('style.css');
        }
        if (preg_match('/[\\\\\x00]/', $css, $m, PREG_OFFSET_CAPTURE)) {
            $lines = explode("\n", substr($css, 0, $m[0][1]));
            self::error([count($lines), mb_strlen(end($lines)) + 1]);
        }
        $parser = Parser::newFromString($css);
        $sheet = $parser->parseRuleList();
        self::check($parser);
        $rules = $assets = $positions = [];
        $count = 0;
        foreach ($sheet as $rule) {
            if (!$rule instanceof QualifiedRule || count($rules) >= 256) {
                self::error($rule->getPosition());
            }
            $position = $rule->getPosition();
            [$mode, $part, $state] = self::selector(trim(Util::stringify($rule->getPrelude())), $position);
            $body = Parser::newFromTokens($rule->getBlock()->getValue()->toTokenArray());
            $items = $body->parseDeclarationOrAtRuleList();
            self::check($body);
            $props = [];
            foreach ($items as $decl) {
                $at = $decl->getPosition();
                if (!$decl instanceof Declaration || $decl->getImportant() || ++$count > 1024
                    || strlen(Util::stringify($decl)) > 4096) {
                    self::error($at, $part);
                }
                $name = $decl->getName();
                $value = self::tokens($decl->getValue(), $assets, $at);
                if (!AppearanceValues::valid($part, $state, $name, $value)) {
                    self::error($at, $part . ' / ' . $name);
                }
                $props[$name] = $value;
                $positions[$mode][$part][$name] = $at;
            }
            if (!$props) {
                self::error($position, $part);
            }
            $rules[] = [$mode, $part, $state, $props];
        }
        self::merge($rules, count($assets), $positions);
        return ['rules' => $rules, 'assets' => $assets];
    }

    private static function check(Parser $parser): void
    {
        if ($errors = $parser->getParseErrors()) {
            self::error([$errors[0][1], $errors[0][2]]);
        }
    }

    private static function error(array $at, string $field = 'CSS'): never
    {
        throw new ApiException(__('appearance.css', [
            'line' => $at[0], 'column' => $at[1], 'field' => mb_substr($field, 0, 80),
        ]), 422);
    }

    private static function selector(string $name, array $at): array
    {
        $mode = 'any';
        if (preg_match('/\A:root(\.dark|:not\(\.dark\))\s+/', $name, $prefix)) {
            $mode = $prefix[1] === '.dark' ? 'dark' : 'light';
            $name = substr($name, strlen($prefix[0]));
        }
        // Parse only the named paths, never retain a selector from the file.
        $name = preg_replace('/\s*([=>])\s*/', '$1', $name);
        if (!preg_match('/\A\[data-xb="([a-z-]+)"\](.*)\z/', $name, $m)) {
            self::error($at);
        }
        [, $part, $suffix] = $m;
        if (!in_array($part, AppearanceValues::PARTS, true) || in_array($part, ['table-head', 'table-hover'], true)) {
            self::error($at, $part);
        }
        $state = 'base';
        if ($part === 'table' && $suffix !== '') {
            $part = match ($suffix) {
                '>thead' => 'table-head',
                '>tbody>tr:hover' => 'table-hover',
                default => self::error($at, $part),
            };
        } elseif ($suffix === ':hover') {
            $state = 'hover';
        } elseif (($part === 'menu-item' && $suffix === '[aria-current="page"]')
            || ($part === 'menu-group' && $suffix === '[data-active="true"]')) {
            $state = 'current';
        } elseif ($part === 'button' && preg_match('/\A\[data-variant="([a-z]+)"\](:hover)?\z/', $suffix, $m)) {
            $state = $m[1] . ($m[2] ?? '');
        } elseif ($suffix !== '') {
            self::error($at, $part);
        }
        if (!AppearanceValues::target($part, $state)) {
            self::error($at, $part);
        }
        return [$mode, $part, $state];
    }

    private static function tokens(iterable $tokens, array &$assets, array $at, int $depth = 0): string
    {
        if ($depth > 8) {
            self::error($at);
        }
        $value = '';
        foreach ($tokens as $token) {
            if ($token instanceof CSSFunction) {
                $name = $token->getName();
                if ($name === 'url') {
                    $args = array_values(array_filter($token->getValue()->toTokenArray(),
                        fn (Token $t) => $t->type() !== Token::T_WHITESPACE));
                    if ($depth || count($args) !== 1 || $args[0]->type() !== Token::T_STRING
                        || !preg_match(AppearanceExtension::ASSET, $args[0]->value())) {
                        self::error($at, 'url');
                    }
                    $file = $args[0]->value();
                    $index = array_search($file, $assets, true);
                    if ($index === false) {
                        $index = count($assets);
                        $assets[] = $file;
                    }
                    $value .= sprintf('asset(%02d)', $index);
                } elseif (in_array($name, ['linear-gradient', 'rgba', 'var', 'blur'], true)) {
                    $value .= $name . '(' . self::tokens($token->getValue(), $assets, $at, $depth + 1) . ')';
                } else {
                    self::error($at, $name);
                }
                continue;
            }
            if (!$token instanceof Token) {
                self::error($at);
            }
            $value .= match ($token->type()) {
                Token::T_IDENT => $token->value(),
                Token::T_HASH => '#' . $token->value(),
                Token::T_NUMBER => $token->representation(),
                Token::T_DIMENSION => $token->representation() . $token->unit(),
                Token::T_PERCENTAGE => $token->representation() . '%',
                Token::T_COMMA => ',',
                Token::T_WHITESPACE => ' ',
                default => self::error($at),
            };
        }
        return preg_replace('/ *[,] */', ',', trim($value));
    }

    /** Validate again before rendering. Do not trust even a previously generated manifest. */
    public static function merge(array $rules, int $imageCount, array $positions = []): array
    {
        $groups = $used = [];
        $count = 0;
        if (!$rules || count($rules) > 256 || !array_is_list($rules)) {
            self::error([1, 1]);
        }
        foreach ($rules as $rule) {
            if (!is_array($rule) || !array_is_list($rule) || count($rule) !== 4) {
                AppearanceStorage::broken();
            }
            [$mode, $part, $state, $props] = $rule;
            if (!in_array($mode, ['any', 'dark', 'light'], true) || !is_string($part) || !is_string($state)
                || !AppearanceValues::target($part, $state) || !is_array($props) || !$props) {
                AppearanceStorage::broken();
            }
            foreach ($props as $name => $value) {
                if (++$count > 1024 || !is_string($name) || !is_string($value) || strlen($value) > 4096
                    || !AppearanceValues::valid($part, $state, $name, $value)) {
                    AppearanceStorage::broken();
                }
                $groups[$mode][$part][$state][$name] = $value;
            }
        }
        $modes = [];
        foreach (['light', 'dark'] as $mode) {
            $targets = array_replace_recursive($groups['any'] ?? [], $groups[$mode] ?? []);
            foreach ($targets as $part => $states) {
                $base = $states['base'] ?? [];
                $image = $base['background-image'] ?? 'none';
                $asset = preg_match('/asset\((\d{2})\)/', $image, $id);
                if ($asset) {
                    $used[(int) $id[1]] = true;
                }
                if (($base['background-size'] ?? '') === '200% 200%'
                    && ($asset || !str_starts_with($image, 'linear-gradient('))) {
                    self::error($positions[$mode][$part]['background-image'] ?? $positions[$mode][$part]['background-size']
                        ?? $positions['any'][$part]['background-size'] ?? [1, 1], "$mode / $part / background-size");
                }
            }
            $modes[$mode] = $targets;
        }
        if (count($used) !== $imageCount || ($used && max(array_keys($used)) >= $imageCount)) {
            self::error([1, 1], 'background-image');
        }
        return $modes;
    }
}

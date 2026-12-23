<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Armory;

/**
 * Spell description text: substitutes effect values, arithmetic
 * expressions and cross-spell references into DBC descriptions.
 */
final class ArmorySpellText
{
    /**
     * Substitutes effect values, arithmetic expressions and cross-spell
     * references into a spell description. Client-only tokens (duration,
     * ticks, radius, proc chance) have no data in the trimmed export, so
     * they are dropped with their clause fragment.
     *
     * @param array<string, mixed> $spell
     * @param array<int, array<string, mixed>> $spells
     */
    public static function formatSpellDescription(array $spell, array $spells = []): string
    {
        $text = str_replace('$$', "\x01", (string) ($spell['descriptionLang0'] ?? ''));
        $values = self::effectValues($spell);
        $last = null;
        $text = preg_replace_callback('/\$g([^;]*);/', static fn (array $m): string => explode(':', $m[1])[0], $text) ?? $text;
        $text = preg_replace_callback('/\$([\/*])(-?\d+(?:\.\d+)?);(\d*[a-zA-Z]\d*)/', static function (array $m) use ($values): string {
            if (preg_match('/^([sSmM])(\d+)$/', $m[3], $own) !== 1) {
                return '';
            }
            $pair = $values[(int) $own[2] - 1] ?? null;
            $operand = $pair === null ? null : $pair[strtolower($own[1]) === 'm' ? 1 : 0];
            $factor = (float) $m[2];
            if ($operand === null || ($m[1] === '/' && $factor === 0.0)) {
                return '';
            }
            return self::formatNumber($m[1] === '/' ? $operand / $factor : $operand * $factor);
        }, $text) ?? $text;
        $text = preg_replace_callback('/\$(\d+)([sSmMdDoOtTxX])(\d*)/', static function (array $m) use ($spells): string {
            $referenced = $spells[(int) $m[1]] ?? null;
            $kind = strtolower($m[2]);
            if ($referenced === null) {
                return $kind === 's' || $kind === 'm' ? 'some' : '';
            }
            if ($kind === 'd') {
                return '';
            }
            $pair = self::effectValues($referenced)[(int) ($m[3] !== '' ? $m[3] : 1) - 1] ?? null;
            $value = $pair === null ? null : $pair[$kind === 'm' ? 1 : 0];
            return $value === null ? 'some' : self::formatNumber($value);
        }, $text) ?? $text;
        $text = preg_replace_callback('/\$([sSmM])(\d+)/', static function (array $m) use ($values, &$last): string {
            $pair = $values[(int) $m[2] - 1] ?? null;
            if ($pair === null) {
                return '';
            }
            $value = $pair[strtolower($m[1]) === 'm' ? 1 : 0];

            return self::formatNumber($last = $value);
        }, $text) ?? $text;
        $text = preg_replace_callback('/\$l([^;]*);/', static function (array $m) use (&$last): string {
            $parts = explode(':', $m[1]);
            $index = $last !== null && abs($last - 1.0) < 0.000001 ? 0 : min(1, count($parts) - 1);

            return $parts[$index];
        }, $text) ?? $text;
        $text = preg_replace_callback('/\$\{([^{}]*)\}/', static function (array $m) use (&$last): string {
            $expression = $m[1];
            if (str_contains($expression, '$')) {
                return '';
            }
            if (preg_match('/^[+\-*\/]/', $expression) === 1) {
                if ($last === null) {
                    return '';
                }
                $expression = self::formatNumber($last) . $expression;
            }
            $result = self::evaluateArithmetic($expression);
            if ($result === null) {
                return '';
            }
            return self::formatNumber($last = $result);
        }, $text) ?? $text;
        $text = preg_replace_callback('/\$([+\-*\/])(\d+(?:\.\d+)?)/', static function (array $m) use (&$last): string {
            if ($last === null) {
                return '';
            }
            $operand = (float) $m[2];
            $last = match ($m[1]) {
                '+' => $last + $operand,
                '-' => $last - $operand,
                '*' => $last * $operand,
                default => $operand === 0.0 ? $last : $last / $operand,
            };
            return self::formatNumber($last);
        }, $text) ?? $text;
        $text = preg_replace('/\$[a-zA-Z0-9<>]*/', '', $text) ?? $text;
        $text = self::tidy(str_replace("\x01", '$', $text));
        return $text !== '' && preg_match('/[.!?]$/', $text) !== 1 ? $text . '.' : $text;
    }

    /**
     * Minimum and maximum rolls per effect slot: $sN is base + 1, $mN is
     * base + die sides.
     *
     * @param array<string, mixed> $spell
     * @return array<int, array{0: float, 1: float}>
     */
    private static function effectValues(array $spell): array
    {
        $values = [];
        foreach (range(0, 2) as $slot) {
            if (isset($spell['effectBasePoints' . $slot])) {
                $base = (int) $spell['effectBasePoints' . $slot];
                $values[$slot] = [(float) ($base + 1), (float) ($base + (int) ($spell['effectDieSides' . $slot] ?? 0))];
            }
        }

        return $values;
    }

    private static function evaluateArithmetic(string $expression): ?float
    {
        $expression = str_replace(['+-', '--'], ['-', '+'], preg_replace('/\s+/', '', $expression) ?? $expression);
        if (str_starts_with($expression, '-')) {
            $expression = '0' . $expression;
        } elseif (str_starts_with($expression, '+')) {
            $expression = substr($expression, 1);
        }
        if (preg_match('/[^0-9.+\-*\/]/', $expression) === 1) {
            return null;
        }

        $tokens = preg_split('/([+\-*\/])/', $expression, -1, PREG_SPLIT_DELIM_CAPTURE);
        if ($tokens === false || $tokens === [] || count($tokens) % 2 === 0) {
            return null;
        }
        foreach ($tokens as $index => $token) {
            if ($index % 2 === 0 && !is_numeric($token)) {
                return null;
            }
            if ($index % 2 === 1 && !in_array($token, ['+', '-', '*', '/'], true)) {
                return null;
            }
        }

        foreach (['*', '/'] as $operator) {
            for ($i = 1; $i < count($tokens); $i += 2) {
                if ($tokens[$i] !== $operator) {
                    continue;
                }
                $left = (float) $tokens[$i - 1];
                $right = (float) $tokens[$i + 1];
                if ($operator === '/' && $right === 0.0) {
                    return null;
                }
                $tokens[$i - 1] = self::formatNumber($operator === '*' ? $left * $right : $left / $right);
                array_splice($tokens, $i, 2);
                $i -= 2;
            }
        }
        while (count($tokens) > 1) {
            $operator = $tokens[1];
            $left = (float) $tokens[0];
            $right = (float) $tokens[2];
            $tokens[0] = self::formatNumber($operator === '+' ? $left + $right : $left - $right);
            array_splice($tokens, 1, 2);
        }

        return is_numeric($tokens[0]) ? (float) $tokens[0] : null;
    }

    private static function formatNumber(float $value): string
    {
        return abs($value - round($value)) < 0.000001
            ? (string) (int) round($value)
            : rtrim(rtrim(number_format($value, 3, '.', ''), '0'), '.');
    }

    private static function tidy(string $text): string
    {
        $text = preg_replace('/(?<=\s|^)%/', '', $text) ?? $text;
        $text = preg_replace('/\bhas a\s+chance\b/i', 'has a chance', $text) ?? $text;
        $text = preg_replace('/\s+(?:for|over|during|within|after|every)\s+(?:sec(?:ond)?s?|min(?:ute)?s?)?\s*(?=[.!?,;]|$)/i', '', $text) ?? $text;
        $text = preg_replace('/\s+(?:by|for|over|of|with|to)\s*(?=[.!?,;]|$)/i', '', $text) ?? $text;
        $text = preg_replace('/\b(\d+(?:\.\d+)?) sec\s+sec\b/i', '$1 sec', $text) ?? $text;
        $text = preg_replace('/,?\s*ticking(\s+every)?\s*(?=[.!?,;]|$)/i', '', $text) ?? $text;
        $text = preg_replace('/\s+/', ' ', $text) ?? $text;
        $text = preg_replace('/\s+([.!?,;])/', '$1', $text) ?? $text;

        return ltrim(trim($text), ',;.');
    }
}

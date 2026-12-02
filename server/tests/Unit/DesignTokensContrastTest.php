<?php

declare(strict_types=1);

/*
 * WCAG 2.1 AA for the design tokens in packages/ui/src/tokens.css
 * (ADR 0019), in light and dark: 4.5:1 for text, 3:1 for focus rings and
 * form-field borders (1.4.11). Focus rings are drawn at 50% opacity
 * (`ring-ring/50`, `outline-ring/50`), so they are checked blended.
 *
 * OKLCH is converted to sRGB with the CSS Color 4 matrices.
 */

/**
 * @return array{light: array<string, array{float, float, float}>, dark: array<string, array{float, float, float}>}
 */
function designTokens(): array
{
    $css = (string) file_get_contents(dirname(__DIR__, 3).'/packages/ui/src/tokens.css');
    $blocks = ['light' => ':root', 'dark' => '.dark'];
    $tokens = [];

    foreach ($blocks as $theme => $selector) {
        preg_match('/'.preg_quote($selector, '/').'\s*\{([^}]*)\}/', $css, $block);
        preg_match_all('/--([a-z0-9-]+):\s*oklch\(([\d.]+)\s+([\d.]+)\s+([\d.]+)\)/', $block[1] ?? '', $matches, PREG_SET_ORDER);

        foreach ($matches as $match) {
            $tokens[$theme][$match[1]] = oklchToSrgb((float) $match[2], (float) $match[3], (float) $match[4]);
        }
    }

    return $tokens;
}

/**
 * @return array{float, float, float} gamma-encoded sRGB, 0..1
 */
function oklchToSrgb(float $l, float $c, float $h): array
{
    $a = $c * cos(deg2rad($h));
    $b = $c * sin(deg2rad($h));

    $l_ = ($l + 0.3963377774 * $a + 0.2158037573 * $b) ** 3;
    $m_ = ($l - 0.1055613458 * $a - 0.0638541728 * $b) ** 3;
    $s_ = ($l - 0.0894841775 * $a - 1.2914855480 * $b) ** 3;

    $linear = [
        4.0767416621 * $l_ - 3.3077115913 * $m_ + 0.2309699292 * $s_,
        -1.2684380046 * $l_ + 2.6097574011 * $m_ - 0.3413193965 * $s_,
        -0.0041960863 * $l_ - 0.7034186147 * $m_ + 1.7076147010 * $s_,
    ];

    return array_map(function (float $v): float {
        $v = max(0.0, min(1.0, $v));

        return $v <= 0.0031308 ? 12.92 * $v : 1.055 * ($v ** (1 / 2.4)) - 0.055;
    }, $linear);
}

/** @param array{float, float, float} $rgb */
function luminance(array $rgb): float
{
    [$r, $g, $b] = array_map(
        fn (float $v): float => $v <= 0.04045 ? $v / 12.92 : (($v + 0.055) / 1.055) ** 2.4,
        $rgb,
    );

    return 0.2126 * $r + 0.7152 * $g + 0.0722 * $b;
}

/**
 * @param  array{float, float, float}  $a
 * @param  array{float, float, float}  $b
 */
function contrast(array $a, array $b): float
{
    $la = luminance($a);
    $lb = luminance($b);

    return (max($la, $lb) + 0.05) / (min($la, $lb) + 0.05);
}

/**
 * $over at $alpha on top of $under, composited in sRGB as browsers do.
 *
 * @param  array{float, float, float}  $over
 * @param  array{float, float, float}  $under
 * @return array{float, float, float}
 */
function blend(array $over, array $under, float $alpha): array
{
    return [
        $over[0] * $alpha + $under[0] * (1 - $alpha),
        $over[1] * $alpha + $under[1] * (1 - $alpha),
        $over[2] * $alpha + $under[2] * (1 - $alpha),
    ];
}

const WHITE = [1.0, 1.0, 1.0];

it('reads every token in both themes', function () {
    $tokens = designTokens();

    expect(array_keys($tokens['light']))->toContain('background', 'foreground', 'primary', 'ring', 'input')
        ->and(array_keys($tokens['dark']))->toEqual(array_keys($tokens['light']));
});

it('meets 4.5:1 for every text colour on its background', function (string $theme) {
    $t = designTokens()[$theme];

    $pairs = [
        'foreground on background' => [$t['foreground'], $t['background']],
        'card text' => [$t['card-foreground'], $t['card']],
        'popover text' => [$t['popover-foreground'], $t['popover']],
        'primary button' => [$t['primary-foreground'], $t['primary']],
        'secondary button' => [$t['secondary-foreground'], $t['secondary']],
        'muted text on background' => [$t['muted-foreground'], $t['background']],
        'muted text on muted' => [$t['muted-foreground'], $t['muted']],
        'accent text' => [$t['accent-foreground'], $t['accent']],
        'destructive text on background' => [$t['destructive-foreground'], $t['background']],
        'white on destructive button' => [WHITE, $t['destructive']],
        'sidebar text' => [$t['sidebar-foreground'], $t['sidebar']],
        'sidebar primary' => [$t['sidebar-primary-foreground'], $t['sidebar-primary']],
        'sidebar accent' => [$t['sidebar-accent-foreground'], $t['sidebar-accent']],
        'muted text in the sidebar' => [$t['muted-foreground'], $t['sidebar']],
        'support banner' => [$t['warning-foreground'], $t['warning']],
    ];

    $failures = [];
    foreach ($pairs as $name => [$text, $background]) {
        $ratio = contrast($text, $background);
        if ($ratio < 4.5) {
            $failures[] = sprintf('%s: %.2f:1', $name, $ratio);
        }
    }

    expect($failures)->toBe([]);
})->with(['light', 'dark']);

it('meets 3:1 for focus rings at 50% opacity and for form-field borders', function (string $theme) {
    $t = designTokens()[$theme];

    $pairs = [
        'focus ring on background' => [blend($t['ring'], $t['background'], 0.5), $t['background']],
        'sidebar focus ring' => [blend($t['sidebar-ring'], $t['sidebar'], 0.5), $t['sidebar']],
        'input border on background' => [$t['input'], $t['background']],
    ];

    $failures = [];
    foreach ($pairs as $name => [$a, $b]) {
        $ratio = contrast($a, $b);
        if ($ratio < 3.0) {
            $failures[] = sprintf('%s: %.2f:1', $name, $ratio);
        }
    }

    expect($failures)->toBe([]);
})->with(['light', 'dark']);

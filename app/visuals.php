<?php
/** Shared visuals: the money-flow diagram and the score gauge (look: assets/css/theme.css). */

declare(strict_types=1);

/**
 * Money flow: one bar splitting into ribbons whose thickness is the amount.
 * $flows = [[name, amount > 0, hex colour], ...]. Outputs a wide and a narrow drawing;
 * CSS shows the one that fits its container.
 */
function flow_html(array $flows, ?string $sourceLabel = null, string $id = 'flow'): string
{
    $sourceLabel ??= t('Income');
    $flows = array_values(array_filter($flows, fn($f) => $f[1] > 0));
    if (!$flows) {
        return '';
    }
    $text = implode(', ', array_map(fn($f) => $f[0] . ' ' . money($f[1]), $flows));
    return '<div class="flow">'
        . flow_svg($flows, $sourceLabel, $id . 'w', 'flow__svg--wide', 1080, 300.0, 200, 780, 24, false)
        . flow_svg($flows, $sourceLabel, $id . 'n', 'flow__svg--narrow', 330, 240.0, 10, 172, 42, true)   // gap 42: every name + amount keeps clear of the next
        . '<span class="sr-only">' . te('{source} {total} splits into {parts}', ['source' => $sourceLabel, 'total' => money(array_sum(array_column($flows, 1))), 'parts' => $text]) . '</span></div>';
}

function flow_svg(array $flows, string $sourceLabel, string $id, string $class, int $w, float $height, int $x0, int $x1, int $gap, bool $compact): string
{
    $total = array_sum(array_column($flows, 1));
    $thick = array_map(fn($f) => max(4.0, $f[1] / $total * $height), $flows);
    $sum = array_sum($thick);
    $h = $sum + $gap * (count($flows) - 1) + 24;
    $sy = ($h - $sum) / 2;
    $srcTop = $sy;
    $ty = 12.0;
    $mid = ($x0 + $x1) / 2;
    $defs = $ribbons = $labels = '';
    $n = fn($v) => number_format((float) $v, 1, '.', '');
    foreach ($flows as $i => [$name, $amount, $color]) {
        $name = mb_strimwidth($name, 0, 17, '…');
        $t = $thick[$i];
        $a = $sy + $t / 2;
        $b = $ty + $t / 2;
        $d = "M$x0 {$n($a)}C$mid {$n($a)} $mid {$n($b)} $x1 {$n($b)}";
        $defs .= "<linearGradient id=\"$id$i\" gradientUnits=\"userSpaceOnUse\" x1=\"$x0\" y1=\"0\" x2=\"$x1\" y2=\"0\"><stop class=\"flow__from\" stop-color=\"#BFE8D2\" stop-opacity=\".9\"/><stop offset=\"1\" stop-color=\"$color\" stop-opacity=\".95\"/></linearGradient>";
        $ribbons .= "<path class=\"flow__ribbon\" style=\"--i:$i\" d=\"$d\" stroke=\"url(#$id$i)\" stroke-width=\"{$n($t)}\"/>"
            . "<path class=\"flow__spark\" style=\"--i:$i\" d=\"$d\"/>"
            . "<rect x=\"$x1\" y=\"{$n($ty)}\" width=\"8\" height=\"{$n($t)}\" rx=\"4\" fill=\"$color\"/>";
        $lx = $x1 + 20;
        $labels .= $compact
            ? "<text x=\"$lx\" y=\"{$n($b - 3)}\" class=\"flow__name\">" . e($name) . "</text><text x=\"$lx\" y=\"{$n($b + 13)}\" class=\"flow__amt\">" . e(money($amount)) . '</text>'
            : "<text x=\"$lx\" y=\"{$n($b + 5)}\" class=\"flow__name\">" . e($name) . "</text><text x=\"$w\" y=\"{$n($b + 5)}\" text-anchor=\"end\" class=\"flow__amt\">" . e(money($amount)) . '</text>';
        $sy += $t;
        $ty += $t + $gap;
    }
    $bar = '<rect x="' . ($x0 - 10) . "\" y=\"{$n($srcTop)}\" width=\"12\" height=\"{$n($sum)}\" rx=\"6\" fill=\"#17684B\"/>";
    if (!$compact) {
        $labels .= '<text x="' . ($x0 - 28) . '" y="' . $n($h / 2 - 6) . '" text-anchor="end" class="flow__name">' . e($sourceLabel) . '</text>'
            . '<text x="' . ($x0 - 28) . '" y="' . $n($h / 2 + 20) . '" text-anchor="end" class="flow__total">' . e($total >= 1e9 ? money_short($total) : money($total)) . '</text>';
    }
    return "<svg class=\"flow__svg $class\" viewBox=\"0 0 $w {$n($h)}\" aria-hidden=\"true\"><defs>$defs</defs><g fill=\"none\">$ribbons</g>$bar$labels</svg>";
}

/** Half-circle gauge for a 0-100 score. */
function gauge_html(int $score): string
{
    $arc = 'M14 104a86 86 0 0 1 172 0';
    return '<div class="gauge" role="img" aria-label="' . te('{score} out of 100', ['score' => $score]) . '"><svg viewBox="0 0 200 116" aria-hidden="true"><defs><linearGradient id="gauge-g"><stop stop-color="#E89AC0"/><stop offset=".5" stop-color="#C9DE6A"/><stop offset="1" stop-color="#1E9A6B"/></linearGradient></defs>'
        . '<path class="gauge__track" d="' . $arc . '" fill="none" stroke="#fff" stroke-opacity=".85" stroke-width="18" stroke-linecap="round"/>'
        . ($score > 0 ? '<path class="gauge__arc" pathLength="100" stroke-dasharray="' . min(100, $score) . ' 200" d="' . $arc . '" fill="none" stroke="url(#gauge-g)" stroke-width="18" stroke-linecap="round"/>' : '')
        . '</svg><b>' . $score . '</b></div>';
}

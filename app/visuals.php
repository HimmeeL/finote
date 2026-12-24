<?php
/** Shared visuals: the money-flow diagram, the score gauge and the small pictures inside cards (look: assets/css/theme.css). */

declare(strict_types=1);

/**
 * Money flow: one bar splitting into ribbons whose thickness is the amount.
 * $flows = [[name, amount > 0, hex colour], ...]. Outputs a wide and a narrow drawing;
 * CSS shows the one that fits its container. data-way, for the lights that app.js lets run along a ribbon:
 * its colour, its thickness and its middle line (the points of its curves).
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
        . flow_svg($flows, $sourceLabel, $id . 'w', 'flow__draw--wide', 1080, 300.0, 200, 720, 24, false)
        . flow_svg($flows, $sourceLabel, $id . 'n', 'flow__draw--narrow', 330, 240.0, 10, 172, 42, true)   // gap 42: every name + amount keeps clear of the next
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
    $defs = $parts = $source = '';
    $n = fn($v) => number_format((float) $v, 1, '.', '');
    foreach ($flows as $i => [$name, $amount, $color]) {
        $name = mb_strimwidth($name, 0, 17, '…');
        $t = $thick[$i];
        $a = $sy + $t / 2;
        $b = $ty + $t / 2;
        $way = "$color {$n($t)} $x0 {$n($a)} $mid {$n($a)} $mid {$n($b)} $x1 {$n($b)}";
        $edges = "M$x0 {$n($sy)}C$mid {$n($sy)} $mid {$n($ty)} $x1 {$n($ty)}V{$n($ty + $t)}C$mid {$n($ty + $t)} $mid {$n($sy + $t)} $x0 {$n($sy + $t)}Z";
        $defs .= "<linearGradient id=\"$id$i\" gradientUnits=\"userSpaceOnUse\" x1=\"$x0\" y1=\"0\" x2=\"$x1\" y2=\"0\"><stop stop-color=\"$color\" stop-opacity=\".26\"/><stop offset=\"1\" stop-color=\"$color\" stop-opacity=\".92\"/></linearGradient>";
        $ribbon = "<path class=\"flow__ribbon\" d=\"$edges\" fill=\"url(#$id$i)\" data-way=\"$way\"/>"
            . "<rect x=\"$x1\" y=\"{$n($ty)}\" width=\"8\" height=\"{$n($t)}\" rx=\"4\" fill=\"$color\"/>";
        $lx = $x1 + 20;
        $shown = $amount >= 1e9 ? money_short($amount) : money($amount);   // longer than this it would run into the name
        $label = $compact
            ? "<text x=\"$lx\" y=\"{$n($b - 3)}\" class=\"flow__name\">" . e($name) . "</text><text x=\"$lx\" y=\"{$n($b + 13)}\" class=\"flow__amt\">" . e($shown) . '</text>'
            : "<text x=\"$lx\" y=\"{$n($b + 5)}\" class=\"flow__name\">" . e($name) . "</text><text x=\"$w\" y=\"{$n($b + 5)}\" text-anchor=\"end\" class=\"flow__amt\">" . e($shown) . '</text>';
        $parts .= "<g class=\"flow__part\" style=\"--i:$i\">$ribbon$label</g>";
        $sy += $t;
        $ty += $t + $gap;
    }
    $bar = '<rect x="' . ($x0 - 10) . "\" y=\"{$n($srcTop)}\" width=\"12\" height=\"{$n($sum)}\" rx=\"6\" fill=\"#17684B\"/>";
    if (!$compact) {
        $source = '<text x="' . ($x0 - 28) . '" y="' . $n($h / 2 - 6) . '" text-anchor="end" class="flow__name">' . e($sourceLabel) . '</text>'
            . '<text x="' . ($x0 - 28) . '" y="' . $n($h / 2 + 20) . '" text-anchor="end" class="flow__total">' . e($total >= 1e9 ? money_short($total) : money($total)) . '</text>';
    }
    return "<div class=\"flow__draw $class\" aria-hidden=\"true\"><svg class=\"flow__svg\" viewBox=\"0 0 $w {$n($h)}\"><defs>$defs</defs>$parts$bar$source</svg></div>";
}

/** Behind the sign-in card: money comes in as one stream and leaves in many (a picture without figures, so nobody takes it for someone's data). */
function auth_streams(): string
{
    // [colour, thickness, top at the right edge]
    $streams = [['#9C4A7F', 32, 44], ['#E2569B', 32, 166], ['#D3C62C', 20, 286], ['#84B814', 16, 386], ['#16A08A', 18, 476], ['#2590E0', 34, 574], ['#1E7F5C', 52, 712]];
    $n = static fn (float $v): string => rtrim(rtrim(number_format($v, 1, '.', ''), '0'), '.');
    $in = 560.0;     // top of the stream at the left edge, where it is a quarter thicker
    $mid = 350.0;    // and behind the card
    $defs = $paths = '';
    foreach ($streams as $i => [$colour, $t, $out]) {
        $a = [$in, $in + $t * 1.25];
        $b = [$mid, $mid + $t];
        $c = [$out, $out + $t * 1.3];
        $edge = static fn (int $k): array => [$n($a[$k]), $n($b[$k]), $n($c[$k])];
        [$a0, $b0, $c0] = $edge(0);
        [$a1, $b1, $c1] = $edge(1);
        [$am, $bm, $cm] = array_map(static fn (array $s): string => $n(array_sum($s) / 2), [$a, $b, $c]);   // its middle line, see flow_html()
        $defs .= "<linearGradient id=\"as$i\"><stop stop-color=\"#1E9A6B\" stop-opacity=\".36\"/><stop offset=\".42\" stop-color=\"#5DBB8F\" stop-opacity=\".3\"/><stop offset=\".62\" stop-color=\"$colour\" stop-opacity=\".28\"/><stop offset=\"1\" stop-color=\"$colour\" stop-opacity=\".62\"/></linearGradient>";
        $paths .= "<path d=\"M0 {$a0}C300 $a0 400 $b0 720 {$b0}S1130 $c0 1440 {$c0}V{$c1}C1130 $c1 1040 $b1 720 {$b1}S300 $a1 0 {$a1}Z\" fill=\"url(#as$i)\" data-way=\"$colour $t 0 $am 300 $am 400 $bm 720 $bm 1040 $bm 1130 $cm 1440 $cm\"/>";
        $in = $a[1];
        $mid = $b[1];
    }
    return "<div class=\"auth__streams\" aria-hidden=\"true\"><svg viewBox=\"0 0 1440 900\" preserveAspectRatio=\"none\"><defs>$defs</defs>$paths</svg></div>";
}

/**
 * A chart (Chart.js). Its figures stand in data-chart; assets/js/charts.js draws them, and lets the chart move on
 * when others come (live.js). $chart: 'type' => line | bar | doughnut and what that type takes there.
 */
function chart_html(string $id, string $label, array $chart): string
{
    return '<canvas id="' . e($id) . '" role="img" aria-label="' . e($label) . '" data-chart="' . attr_json($chart) . '"></canvas>';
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

/** A soft line through points that never swings past them (monotone cubic), as an SVG path. $pts = [[x, y], ...], x rising. */
function smooth_path(array $pts): string
{
    $f = static fn (float $v): string => number_format($v, 1, '.', '');
    $last = count($pts) - 1;
    $slope = [];
    for ($i = 0; $i < $last; $i++) {
        $slope[] = ($pts[$i + 1][1] - $pts[$i][1]) / ($pts[$i + 1][0] - $pts[$i][0]);
    }
    $d = 'M' . $f($pts[0][0]) . ' ' . $f($pts[0][1]);
    $from = $slope[0] ?? 0.0;
    for ($i = 0; $i < $last; $i++) {
        $next = $slope[$i + 1] ?? $slope[$i];
        $to = $slope[$i] * $next <= 0 ? 0.0 : 2 * $slope[$i] * $next / ($slope[$i] + $next);
        $h = ($pts[$i + 1][0] - $pts[$i][0]) / 3;
        $d .= 'C' . $f($pts[$i][0] + $h) . ' ' . $f($pts[$i][1] + $from * $h) . ' ' . $f($pts[$i + 1][0] - $h) . ' ' . $f($pts[$i + 1][1] - $to * $h)
            . ' ' . $f($pts[$i + 1][0]) . ' ' . $f($pts[$i + 1][1]);
        $from = $to;
    }
    return $d;
}

/** Amounts over time as a line without axes; it fills its box, in its text colour. When nothing moved: '', or a straight line ($flat). */
function spark_line(array $values, string $class = '', bool $flat = false): string
{
    static $count = 0;
    $values = array_values($values);
    $lo = $values ? min($values) : 0;
    $span = $values ? max($values) - $lo : 0;
    if (count($values) < 2 || ($span <= 0 && !$flat)) {
        return '';
    }
    $step = 600 / (count($values) - 1);
    $d = smooth_path(array_map(static fn (int $i): array => [$i * $step, $span > 0 ? 96 - ($values[$i] - $lo) / $span * 88 : 60], array_keys($values)));
    $id = 'spark' . ++$count;
    return '<svg class="' . trim('spark-line ' . $class) . '" viewBox="0 0 600 100" preserveAspectRatio="none" aria-hidden="true">'
        . '<defs><linearGradient id="' . $id . '" x1="0" y1="0" x2="0" y2="1"><stop stop-color="currentColor" stop-opacity=".34"/><stop offset="1" stop-color="currentColor" stop-opacity="0"/></linearGradient></defs>'
        . '<path fill="url(#' . $id . ')" d="' . $d . 'V100H0Z"/><path class="spark-line__line" d="' . $d . '"/></svg>';
}

/** Amounts per month as small bars; the last one is now. $names: under the bars where there is room. '' when all are 0. */
function spark_bars(array $values, array $names, string $tone): string
{
    $max = $values ? max($values) : 0;
    if ($max <= 0) {
        return '';
    }
    $h = '';
    foreach (array_values($values) as $i => $v) {
        $h .= '<i style="--i:' . $i . ';--h:' . round(max(0, $v) / $max * 100, 1) . '%"><b></b><small>' . e(array_values($names)[$i]) . '</small></i>';
    }
    return '<span class="spark spark--' . e($tone) . '" aria-hidden="true">' . $h . '</span>';
}

/** The days of a month ([Y-m-d => amount]) as a strip of small cells, darker for more (quarters of the biggest day, like the calendar in the reports). '' when all are 0. */
function day_strip(array $perDay, string $tone): string
{
    $max = $perDay ? max($perDay) : 0;
    if ($max <= 0) {
        return '';
    }
    $h = '';
    $i = 0;
    foreach ($perDay as $day => $v) {
        $h .= '<i data-l="' . ($v > 0 ? (int) ceil($v / $max * 4) : 0) . '"' . ($day > today() ? ' class="is-next"' : '') . ' style="--i:' . $i++ . '"></i>';
    }
    return '<span class="day-strip day-strip--' . e($tone) . '" aria-hidden="true">' . $h . '</span>';
}

/** The days of a month as small bars: the ones that are over, today, the ones to come. */
function spark_days(int $today, int $days): string
{
    $h = '';
    for ($d = 1; $d <= $days; $d++) {
        $h .= '<i class="' . ($d < $today ? 'is-over' : ($d === $today ? 'is-now' : '')) . '" style="--i:' . $d . '"></i>';
    }
    return '<span class="spark spark--days" aria-hidden="true">' . $h . '</span>';
}

/** One bar made of parts, each in its own colour and as wide as its share. $parts = [[palette key, amount], ...] */
function split_bar(array $parts): string
{
    $h = '';
    foreach ($parts as [$color, $amount]) {
        $h .= $amount > 0 ? '<i class="c-' . e(palette_key($color)) . '" style="flex-grow:' . round($amount, 2) . '"></i>' : '';
    }
    return $h === '' ? '' : '<div class="split" aria-hidden="true">' . $h . '</div>';
}

/** How many months the money would last, as $of blocks that fill up one after the other. */
function month_blocks(float $months, int $of = 6): string
{
    $h = '<div class="blocks" aria-hidden="true">';
    for ($i = 0; $i < $of; $i++) {
        $full = max(0.0, min(1.0, $months - $i));
        $h .= '<i' . ($full > .45 ? ' class="is-full"' : '') . ' style="--i:' . $i . ';--h:' . round($full * 100) . '%"><b></b><span>' . ($i + 1) . '</span></i>';
    }
    return $h . '</div>';
}

/** This month as a line up to today, with a mark on every day something is planned. $marks = [[date, income?], ...] */
function month_line(array $marks): string
{
    $days = (int) date('t');
    $at = static fn (int $day): string => round(($day - .5) / $days * 100, 2) . '%';
    $h = '<div class="month-line" aria-hidden="true" style="--now:' . $at((int) date('j')) . '"><div class="month-line__track"><i class="month-line__gone"></i>';
    foreach ($marks as [$date, $income]) {
        $h .= '<i class="month-line__mark is-' . ($income ? 'income' : 'expense') . '" style="left:' . $at((int) substr($date, 8, 2)) . '"></i>';
    }
    return $h . '<i class="month-line__now">' . date('j') . '</i></div><div class="month-line__days"><span>' . e(fmt_day_month(date('Y-m-01'))) . '</span><span>' . e(fmt_day_month(date('Y-m-t'))) . '</span></div></div>';
}

/** A day as a leaf of a calendar: 28 over DES. $tone: income | expense | warning | primary */
function date_tile(string $date, string $tone): string
{
    return '<span class="date-tile is-' . e($tone) . '" aria-hidden="true"><small>' . e(month_name((int) substr($date, 5, 2), true)) . '</small><b>' . (int) substr($date, 8, 2) . '</b></span>';
}

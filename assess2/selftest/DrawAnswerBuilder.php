<?php

namespace IMathAS\assess2\selftest;

/**
 * Builds the drawing a student would submit to answer one draw part correctly.
 *
 * Contract:
 *   forPart() returns ['candidates' => list<array<string,string>>, 'skip' => ?string], like CorrectInputBuilder.
 *   The candidate is one POST field (qn{ref} => drawing string) in the format the drawing tools send:
 *   "lines;;dots;;opendots;;twopoint-shapes;;inequalities", every coordinate in canvas pixels.
 *   'skip' names the answer element that could not be drawn; the part then does not count as a failure.
 *
 * The pixel grid, and how each answer element is read, follow DrawingScorePart::getResult(): the same
 * grid/snaptogrid defaults, the same order of shape detection (log, abs, sqrt, sin/cos, tan, cubic, cube root,
 * exponential, rational, line, parabola) and the same tool codes. Points are placed on the true graph, so the
 * drawing scores 1 on a correct scorer.
 *
 * Example: answers "x=3", answerformat "twopoint,line", grid "-6,6,-6,6", snaptogrid 1 (298 px canvas)
 *   returns ['candidates' => [['qn27' => ';;;;;;(5,221,149,221,125);;']], 'skip' => null].
 */
final class DrawAnswerBuilder
{
    const IMGBORDER = 5;
    const STEP = 5;

    private $settings;
    private $ppx;
    private $ppy;

    public static function forPart(array $vars, bool $multi, int $partnum, string $key): array
    {
        $opt = function ($name, $arrayval = 0) use ($vars, $multi, $partnum) {
            return getOptionVal($vars, $name, $multi, $partnum, $arrayval);
        };
        $answers = $opt('answers', 1);
        if ($answers === '' || $answers === null || (is_array($answers) && count($answers) == 0)) {
            return self::found($key, ';;;;;;;;');
        }
        $answerformat = $opt('answerformat');
        if (empty($answerformat)) {
            $answerformat = ['line', 'dot', 'opendot'];
        } else if (!is_array($answerformat)) {
            $answerformat = explode(',', $answerformat);
        }
        $answerformat = array_map('trim', $answerformat);
        if (!is_array($answers)) {
            settype($answers, 'array');
        }
        $answers = array_map('clean', $answers);
        foreach ($answers as $k => $a) {
            if (substr($a, 0, 4) == 'alt:') {
                unset($answers[$k]);
            }
        }
        // $partweights either share the credit among elements that are all required (they add up to 1), or
        // price alternatives (they add up to more): DrawingScorePart adds up every element drawn, so for
        // alternatives only the ones worth the most are drawn, as a student answering correctly would.
        $partweights = $opt('partweights', 1);
        if (!empty($partweights)) {
            if (!is_array($partweights)) {
                $partweights = array_map('trim', explode(',', $partweights));
            }
            $weights = array_map('floatval', $partweights);
            $best = array_sum($weights) > 1.0001 ? max($weights) : -INF;
            foreach (array_keys($answers) as $k) {
                if ($best > -INF && (!isset($partweights[$k]) || (float) $partweights[$k] < $best)) {
                    unset($answers[$k]);
                }
            }
        }
        $self = new self($opt('grid'), $opt('snaptogrid'), $answerformat[0]);
        try {
            switch ($answerformat[0]) {
                case 'polygon':
                case 'closedpolygon':
                    $drawing = $self->polygon($answers);
                    break;
                case 'twopoint':
                    $drawing = $self->twopoint($answers);
                    break;
                case 'inequality':
                    $drawing = $self->inequality($answers);
                    break;
                case 'numberline':
                    $drawing = $self->numberline($answers);
                    break;
                default:
                    $drawing = $self->freehand($answers);
            }
        } catch (CannotDraw $e) {
            return ['candidates' => [], 'skip' => 'cannot draw answer element: ' . $e->getMessage()];
        }
        return self::found($key, $drawing);
    }

    private function __construct($grid, $snaptogrid, string $format)
    {
        // Same defaults and grid parsing as DrawingScorePart::getResult().
        $s = ($format == 'numberline') ? [-5, 5, -0.5, 0.5, 1, 0, 300, 50] : [-5, 5, -5, 5, 1, 1, 300, 300];
        if (!empty($grid)) {
            if (!is_array($grid)) {
                $grid = array_map('trim', explode(',', $grid));
            } else if (strpos($grid[0], ',') !== false) {
                $grid = [];
            }
            foreach ($grid as $i => $g) {
                if ($g == '') {
                    continue;
                }
                if (strpos($g, ':') !== false) {
                    $pts = explode(':', $g);
                    foreach ($pts as $k => $v) {
                        $pts[$k] = evalbasic($v, true);
                    }
                    $s[$i] = implode(':', $pts);
                } else {
                    $s[$i] = evalbasic($g, true);
                }
            }
            if (strpos($s[0], '0:') === 0) {
                $s[0] = substr($s[0], 2);
            }
            if (strpos($s[2], '0:') === 0) {
                $s[2] = substr($s[2], 2);
            }
        }
        if ($format == 'numberline') {
            $s[2] = -0.5;
            $s[3] = 0.5;
        }
        if (!empty($snaptogrid)) {
            $snap = implode(':', array_map('evalbasic', explode(':', $snaptogrid)));
            list($w, $h) = getsnapwidthheight($s[0], $s[1], $s[2], $s[3], $s[6], $s[7], $snap);
            if (abs($w - $s[6]) / $s[6] < .1) {
                $s[6] = $w;
            }
            if (abs($h - $s[7]) / $s[7] < .1) {
                $s[7] = $h;
            }
        }
        $this->settings = $s;
        $this->ppx = ($s[6] - 2 * self::IMGBORDER) / ($s[1] - $s[0]);
        $this->ppy = ($s[7] - 2 * self::IMGBORDER) / ($s[3] - $s[2]);
    }

    private function xp($x): float
    {
        return (self::num($x) - $this->settings[0]) * $this->ppx + self::IMGBORDER;
    }

    private function yp($y): float
    {
        return $this->settings[7] - (self::num($y) - $this->settings[2]) * $this->ppy - self::IMGBORDER;
    }

    /** A coordinate as a number; an answer such as "x=y" has none, and the scorer itself fails on it. */
    private static function num($v): float
    {
        if (!is_numeric($v)) {
            $v = evalbasic((string) $v, true);
        }
        if (!is_numeric($v)) {
            throw new CannotDraw('coordinate is not a number');
        }
        return (float) $v;
    }

    private function pxToX($px): float
    {
        return ($px - self::IMGBORDER) / $this->ppx + $this->settings[0];
    }

    private static function n($v): string
    {
        if (!is_finite($v)) {
            throw new CannotDraw('a point is not finite');
        }
        return rtrim(rtrim(sprintf('%.4F', $v), '0'), '.');
    }

    private static function pt($x, $y): string
    {
        return self::n($x) . ',' . self::n($y);
    }

    private static function join(array $lines, array $dots, array $odots, array $tp, array $ineq): string
    {
        $wrap = function ($items) {
            return count($items) ? '(' . implode('),(', $items) . ')' : '';
        };
        return implode(';', array_map($wrap, $lines)) . ';;' . $wrap($dots) . ';;' . $wrap($odots) . ';;'
            . $wrap($tp) . ';;' . $wrap($ineq);
    }

    private static function func(string $expr, string $var = 'x')
    {
        $f = makeMathFunction(makepretty($expr), $var);
        if ($f === false) {
            throw new CannotDraw($expr);
        }
        return function ($v) use ($f, $var) {
            return @$f([$var => $v]);
        };
    }

    /** "x,y" or "x,y,open|closed": a dot, as every format reads it. */
    private static function isDot(array $f): bool
    {
        return count($f) == 2 || (count($f) == 3 && ($f[2] == 'open' || $f[2] == 'closed'));
    }

    private function polygon(array $answers): string
    {
        $pts = [];
        foreach ($answers as $a) {
            $f = array_map('trim', explode(',', $a));
            $p = self::pt($this->xp(evalbasic($f[0], true)), $this->yp(evalbasic($f[1], true)));
            // the scorer drops a vertex that repeats the one before it
            if (end($pts) !== $p) {
                $pts[] = $p;
            }
        }
        return self::join([$pts], [], [], [], []);
    }

    private function twopoint(array $answers): string
    {
        $s = $this->settings;
        $eps = ($s[1] - $s[0]) / 499;
        $x1 = 1 / 4 * $s[1] + 3 / 4 * $s[0] - $eps;
        $x2 = 1 / 2 * $s[1] + 1 / 2 * $s[0] + $eps;
        $x3 = 3 / 4 * $s[1] + 1 / 4 * $s[0] + 3 * $eps;
        $dots = $odots = $tp = [];
        foreach ($answers as $a) {
            if ($a == '') {
                continue;
            }
            $f = array_map('trim', explode(',', $a));
            if ($f[0] == 'optional') {
                continue;
            }
            $dashed = false;
            if ($f[0] == 'dashedline') {
                $dashed = true;
                array_shift($f);
            }
            if ($f[0][0] === 'x') {
                $f[0] = preg_replace('/x\s+(<|>|=)/', 'x$1', $f[0]);
            }
            $lr = '';
            if (count($f) == 2 && ($f[1][0] === '<' || $f[1][0] === '>')) {
                $lr = $f[1][0];
                array_pop($f);
            }
            if (self::isDot($f)) {
                $p = self::pt($this->xp(evalbasic($f[0], true)), $this->yp(evalbasic($f[1], true)));
                if (count($f) == 3 && $f[2] == 'open') {
                    $odots[] = $p;
                } else {
                    $dots[] = $p;
                }
                continue;
            }
            $tp[] = $this->shape($f, $dashed, $lr, [$x1, $x2, $x3]);
        }
        return self::join([], $dots, $odots, $tp, []);
    }

    /** One twopoint shape: tool code followed by its control points, in pixels. */
    private function shape(array $f, bool $dashed, string $lr, array $xs): string
    {
        list($x1, $x2, $x3) = $xs;
        $ppx = $this->ppx;
        $ppy = $this->ppy;
        $c = function (...$v) {
            return implode(',', array_map([self::class, 'n'], $v));
        };
        $ev = function ($v) {
            return evalbasic($v, true);
        };
        switch ($f[0]) {
            case 'vector':
                if (count($f) > 4) {
                    return $c(5.4, $this->xp($ev($f[1])), $this->yp($ev($f[2])), $this->xp($ev($f[3])), $this->yp($ev($f[4])));
                }
                $cx = $this->settings[6] / 2;
                $cy = $this->settings[7] / 2;
                return $c(5.4, $cx, $cy, $cx + $ev($f[1]) * $ppx, $cy - $ev($f[2]) * $ppy);
            case 'circle':
                return $c(7, $this->xp($f[1]), $this->yp($f[2]), $this->xp($f[1]) + $f[3] * $ppx, $this->yp($f[2]));
            case 'ellipse':
                return $c(7.2, $this->xp($f[1]), $this->yp($f[2]), $this->xp($f[1]) + abs($f[3] * $ppx), $this->yp($f[2]) - abs($f[4] * $ppy));
            case 'verthyperbola':
                // DrawingScorePart compares the tool's x offset with the vertical radius, and y with the horizontal.
                return $c(7.4, $this->xp($f[1]), $this->yp($f[2]), $this->xp($f[1]) + abs($f[4] * $ppy), $this->yp($f[2]) + abs($f[3] * $ppx));
            case 'horizhyperbola':
                return $c(7.5, $this->xp($f[1]), $this->yp($f[2]), $this->xp($f[1]) + abs($f[3] * $ppx), $this->yp($f[2]) + abs($f[4] * $ppy));
        }
        if (substr($f[0], 0, 2) == 'x=') {
            if (strpos($f[0], 'y') !== false && strpos($f[0], '^2') !== false) {
                return $this->horizontalParabola(substr($f[0], 2));
            }
            $xp = $this->xp(substr($f[0], 2));
            if (count($f) == 3) {
                if ($f[1] == '-oo') {
                    $y = $ev($f[2]);
                    return $c(5.2, $xp, $this->yp($y), $xp, $this->yp($y - 1));
                } else if ($f[2] == 'oo') {
                    $y = $ev($f[1]);
                    return $c(5.2, $xp, $this->yp($y), $xp, $this->yp($y + 1));
                }
                return $c(5.3, $xp, $this->yp($ev($f[1])), $xp, $this->yp($ev($f[2])));
            }
            return $c($dashed ? 5.1 : 5, $xp, $this->yp(0), $xp, $this->yp(1));
        }
        $fn = self::func($f[0]);
        $at = function ($x) use ($fn) {
            return [$this->xp($x), $this->yp($fn($x))];
        };
        $expr = $f[0];
        if (strpos($expr, 'log') !== false || strpos($expr, 'ln') !== false) {
            $va = $this->logAsymptote($expr);
            list($xa, $xb) = $this->visiblePair($fn, $va, 'x');
            return $c(8.6, $this->xp($va), $this->yp(0), ...array_merge($at($xa), $at($xb)));
        }
        if (strpos($expr, 'abs') !== false) {
            list($vx, $vy) = $this->vertexOf($fn, 'abs');
            return $c(8, $this->xp($vx), $this->yp($vy), ...$at($vx + 1));
        }
        if (($p = strpos($expr, 'sqrt(')) !== false) {
            $in = self::func(self::inside($expr, $p + 5));
            $i0 = $in(0);
            $i1 = $in(1);
            $xi = -$i0 / ($i1 - $i0);
            $flip = ($i1 > $i0) ? 1 : -1;
            return $c(6.5, $this->xp($xi), $this->yp($fn($xi)), ...$at($xi + $flip));
        }
        if (($p = strpos($expr, 'cos')) !== false || ($p = strpos($expr, 'sin')) !== false) {
            $in = self::func(self::inside($expr, $p + 4));
            $i0 = $in(0);
            $i1 = $in(1);
            $period = 2 * M_PI / ($i1 - $i0);
            $xi = -$i0 / ($i1 - $i0);
            if (strpos($expr, 'sin') !== false) {
                $xi += $period / 4;
            }
            return $c(9, ...array_merge($at($xi), $at($xi + $period / 2)));
        }
        if (($p = strpos($expr, 'tan(')) !== false || ($p = strpos($expr, 'cot(')) !== false) {
            $in = self::func(self::inside($expr, $p + 4));
            $i0 = $in(0);
            $i1 = $in(1);
            $period = M_PI / abs($i1 - $i0);
            $xi = -$i0 / ($i1 - $i0);
            if (strpos($expr, 'cot') !== false) {
                $xi += $period / 2;
            }
            $center = $at($xi);
            return $c(9.2, $center[0], $center[1], $this->xp($xi + $period / 2), $center[1], ...$at($xi + $period / 4));
        }
        if (strpos($expr, '^3') !== false) {
            list($h) = self::cubicCenter($fn);
            return $c(6.3, $this->xp($h), $this->yp($fn($h)), ...$at($h + 1));
        }
        if (strpos($expr, 'root(3)') !== false || strpos($expr, '^(1/3)') !== false) {
            $h = $this->cubeRootCenter($fn);
            return $c(6.6, $this->xp($h), $this->yp($fn($h)), ...$at($h + 1));
        }
        if (preg_match('/\^(\(|x|\-|\+)/', $expr)) {
            // horizontal asymptote: y = a*b^x + c from three equally spaced points
            $ya = $fn($x1);
            $yb = $fn($x2);
            $yc = $fn($x2 + ($x2 - $x1));
            $r = ($yc - $yb) / ($yb - $ya);
            $asy = $ya - ($yb - $ya) / ($r - 1);
            list($xa, $xb) = $this->visiblePair($fn, $asy, 'y');
            return $c(8.5, $this->xp(0), $this->yp($asy), ...array_merge($at($xa), $at($xb)));
        }
        if (strpos($expr, '/x') !== false || preg_match('|/\s*\([^\)]*x|', $expr)) {
            $y1 = $fn($x1);
            $y2 = $fn($x2);
            $y3 = $fn($x3);
            $denom = round(-$x1 * $y2 + $x1 * $y3 + $x2 * $y1 - $x2 * $y3 - $x3 * $y1 + $x3 * $y2, 10);
            if ($denom == 0) {
                return $c(5, ...array_merge($at($x1), $at($x3)));
            }
            $h = ($x1 * $x2 * $y1 - $x1 * $x2 * $y2 - $x1 * $x3 * $y1 + $x1 * $x3 * $y3 + $x2 * $x3 * $y2 - $x2 * $x3 * $y3) / $denom;
            $k = (($x1 * $y1 - $x2 * $y2) - $h * ($y1 - $y2)) / ($x1 - $x2);
            return $c(8.2, $this->xp($h), $this->yp($k), ...$at($h + 1));
        }
        $y1 = $fn($x1);
        $y2 = $fn($x2);
        $y3 = $fn($x3);
        if (abs(($y3 - $y2) - ($y2 - $y1)) < 1e-9) {
            if (count($f) == 3) {
                if ($f[1] == '-oo') {
                    $e = $ev($f[2]);
                    return $c(5.2, ...array_merge($at($e), $at($e - 1)));
                } else if ($f[2] == 'oo') {
                    $e = $ev($f[1]);
                    return $c(5.2, ...array_merge($at($e), $at($e + 1)));
                }
                return $c(5.3, ...array_merge($at($ev($f[1])), $at($ev($f[2]))));
            }
            return $c($dashed ? 5.1 : 5, ...array_merge($at($x1), $at($x3)));
        }
        list($vx, $vy) = $this->vertexOf($fn, 'parab');
        $code = ($lr !== '') ? 6.2 : 6;
        $side = ($lr === '<') ? -1 : 1;
        return $c($code, $this->xp($vx), $this->yp($vy), ...$at($vx + $side));
    }

    /**
     * Two x values where the graph is on the canvas and at least 10 px from its asymptote ($asy, a y value for
     * 'y', an x value for 'x'), as far apart as possible: the tools read a growth ratio from these points, and a
     * point hugging the asymptote loses it to rounding.
     */
    private function visiblePair(callable $fn, float $asy, string $axis): array
    {
        $s = $this->settings;
        $ok = [];
        for ($i = 0; $i <= 400; $i++) {
            $x = $s[0] + ($s[1] - $s[0]) * $i / 400;
            $y = $fn($x);
            if (!is_finite($y) || $y <= $s[2] || $y >= $s[3]) {
                continue;
            }
            $gap = ($axis == 'y') ? abs($this->yp($y) - $this->yp($asy)) : abs($this->xp($x) - $this->xp($asy));
            if ($gap >= 10) {
                $ok[] = $x;
            }
        }
        if (count($ok) < 2 || end($ok) - $ok[0] < ($s[1] - $s[0]) / 50) {
            throw new CannotDraw('exponential or log graph is not visible on the grid');
        }
        return [$ok[0], end($ok)];
    }

    /** Text inside the parenthesis that opens just before $start. */
    private static function inside(string $expr, int $start): string
    {
        $nested = 1;
        for ($i = $start; $i < strlen($expr); $i++) {
            if ($expr[$i] == '(') {
                $nested++;
            } else if ($expr[$i] == ')') {
                $nested--;
            }
            if ($nested == 0) {
                return substr($expr, $start, $i - $start);
            }
        }
        throw new CannotDraw($expr);
    }

    /** Vertex of a parabola (fit through three points) or of an abs graph (where the two straight sides meet). */
    private function vertexOf(callable $fn, string $kind): array
    {
        $s = $this->settings;
        if ($kind == 'parab') {
            $xa = $s[0] + ($s[1] - $s[0]) * .3;
            $xb = $s[0] + ($s[1] - $s[0]) * .5;
            $xc = $s[0] + ($s[1] - $s[0]) * .7;
            $ya = $fn($xa);
            $yb = $fn($xb);
            $yc = $fn($xc);
            $d = ($xa - $xb) * ($xa - $xc) * ($xb - $xc);
            $A = ($xc * ($yb - $ya) + $xb * ($ya - $yc) + $xa * ($yc - $yb)) / $d;
            $B = ($xc * $xc * ($ya - $yb) + $xb * $xb * ($yc - $ya) + $xa * $xa * ($yb - $yc)) / $d;
            $vx = -$B / (2 * $A);
            return [$vx, $fn($vx)];
        }
        $l0 = $s[0] - 100;
        $r0 = $s[1] + 100;
        $ml = ($fn($l0 + 1) - $fn($l0)); // slope far left
        $mr = ($fn($r0) - $fn($r0 - 1)); // slope far right
        if (abs($ml - $mr) < 1e-12) {
            throw new CannotDraw('abs graph without a corner');
        }
        $vx = ($fn($r0) - $mr * $r0 - $fn($l0) + $ml * $l0) / ($ml - $mr);
        return [$vx, $fn($vx)];
    }

    /** x of the inflection point of a*(x-h)^3+k, from a cubic fitted through four points. */
    private static function cubicCenter(callable $fn): array
    {
        $xs = [-1.5, -0.5, 0.5, 1.5];
        $ys = array_map($fn, $xs);
        // third and second finite differences of an equally spaced cubic
        $d3 = $ys[3] - 3 * $ys[2] + 3 * $ys[1] - $ys[0];
        $d2a = $ys[2] - 2 * $ys[1] + $ys[0];
        if (abs($d3) < 1e-12) {
            throw new CannotDraw('cubic without a cubic term');
        }
        // with step 1, d3 = 6a and the second difference centred on xs[1] is 6a*(xs[1]-h)
        $h = $xs[1] - $d2a / $d3;
        return [$h];
    }

    /** h of a*cbrt(x-h)+k: the inverse x = (y-k)^3/a^3 + h is a cubic in y. */
    private function cubeRootCenter(callable $fn): float
    {
        // the graph is steepest at the centre: search the slope maximum on the visible range
        $s = $this->settings;
        $best = null;
        $bestSlope = -1;
        $n = 2000;
        for ($i = 0; $i <= $n; $i++) {
            $x = $s[0] + ($s[1] - $s[0]) * $i / $n;
            $slope = abs($fn($x + 1e-6) - $fn($x - 1e-6));
            if (is_finite($slope) && $slope > $bestSlope) {
                $bestSlope = $slope;
                $best = $x;
            }
        }
        if ($best === null) {
            throw new CannotDraw('cube root without a centre');
        }
        // refine around the coarse maximum with a ternary search on the slope
        $lo = $best - ($s[1] - $s[0]) / $n;
        $hi = $best + ($s[1] - $s[0]) / $n;
        for ($i = 0; $i < 60; $i++) {
            $m1 = $lo + ($hi - $lo) / 3;
            $m2 = $hi - ($hi - $lo) / 3;
            if (abs($fn($m1 + 1e-9) - $fn($m1 - 1e-9)) > abs($fn($m2 + 1e-9) - $fn($m2 - 1e-9))) {
                $hi = $m2;
            } else {
                $lo = $m1;
            }
        }
        return ($lo + $hi) / 2;
    }

    /** Vertical asymptote of a log graph: where its (assumed linear) argument is 0, as DrawingScorePart finds it. */
    private function logAsymptote(string $expr): float
    {
        $logloc = strpos($expr, 'log');
        $lnloc = strpos($expr, 'ln');
        $start = strpos($expr, '(', $logloc !== false ? $logloc : $lnloc);
        if ($start === false) {
            throw new CannotDraw($expr);
        }
        if ($start > 0 && $expr[$start - 1] == '_') {
            $start = strpos($expr, '(', $start + 1);
        }
        $nested = 0;
        for ($i = $start; $i < strlen($expr); $i++) {
            if ($expr[$i] == '(') {
                $nested++;
            } else if ($expr[$i] == ')') {
                $nested--;
                if ($nested == 0) {
                    $in = self::func(substr($expr, $start, $i - $start + 1));
                    $a = $in(0);
                    $b = $in(1);
                    return -$a / ($b - $a);
                }
            }
        }
        throw new CannotDraw($expr);
    }

    private function horizontalParabola(string $expr): string
    {
        $fn = self::func($expr, 'y');
        $s = $this->settings;
        $ya = $s[2] + ($s[3] - $s[2]) * .3;
        $yb = $s[2] + ($s[3] - $s[2]) * .5;
        $yc = $s[2] + ($s[3] - $s[2]) * .7;
        $xa = $fn($ya);
        $xb = $fn($yb);
        $xc = $fn($yc);
        $d = ($ya - $yb) * ($ya - $yc) * ($yb - $yc);
        $A = ($yc * ($xb - $xa) + $yb * ($xa - $xc) + $ya * ($xc - $xb)) / $d;
        $B = ($yc * $yc * ($xa - $xb) + $yb * $yb * ($xc - $xa) + $ya * $ya * ($xb - $xc)) / $d;
        $vy = -$B / (2 * $A);
        $vx = $fn($vy);
        return implode(',', array_map([self::class, 'n'],
            [6.1, $this->xp($vx), $this->yp($vy), $this->xp($fn($vy + 1)), $this->yp($vy + 1)]));
    }

    private function inequality(array $answers): string
    {
        $s = $this->settings;
        $ineq = [];
        foreach ($answers as $a) {
            if ($a == '') {
                continue;
            }
            $f = array_map('trim', explode(',', $a));
            $e = $f[0];
            if ($e[0] == 'x') {
                $e = preg_replace('/x\s+(<|>|=)/', 'x$1', $e);
            }
            $isx = ($e[0] == 'x' && ($e[1] == '<' || $e[1] == '>'));
            if ($isx) {
                $e = substr($e, 1);
            }
            $strict = ($e[1] != '=');
            $dir = $e[0];
            $rhs = substr($e, $strict ? 1 : 2);
            $type = $strict ? 10.2 : 10;
            if ($isx) {
                $xp = $this->xp($rhs);
                $side = ($dir == '>') ? 20 : -20;
                $ineq[] = implode(',', array_map([self::class, 'n'], [$type, $xp, $this->yp(0), $xp, $this->yp(1), $xp + $side, $this->yp(0)]));
                continue;
            }
            $fn = self::func($rhs);
            $at = function ($x) use ($fn) {
                return [$this->xp($x), $this->yp($fn($x))];
            };
            $mid = ($s[0] + $s[1]) / 2;
            if (strpos($rhs, 'abs') !== false) {
                $type = $strict ? 10.6 : 10.5;
                list($vx, $vy) = $this->vertexOf($fn, 'abs');
                $p1 = [$this->xp($vx), $this->yp($vy)];
                $p2 = $at($vx + 1);
                $test = $at($vx + 2);
            } else {
                $ya = $fn($mid - 1);
                $yb = $fn($mid);
                $yc = $fn($mid + 1);
                if (abs($ya - 2 * $yb + $yc) > 1e-9) {
                    $type = $strict ? 10.4 : 10.3;
                    list($vx, $vy) = $this->vertexOf($fn, 'parab');
                    $p1 = [$this->xp($vx), $this->yp($vy)];
                    $p2 = $at($vx + 1);
                    $test = $at($vx + 2);
                } else {
                    $p1 = $at($mid - 1);
                    $p2 = $at($mid + 1);
                    $test = $at($mid);
                }
            }
            // the test point sits 20 px above the boundary for '>' and below it for '<'
            $test[1] += ($dir == '>') ? -20 : 20;
            $ineq[] = implode(',', array_map([self::class, 'n'], array_merge([$type], $p1, $p2, $test)));
        }
        return self::join([], [], [], [], $ineq);
    }

    private function numberline(array $answers): string
    {
        $s = $this->settings;
        $y = $s[7] / 2;
        $lines = $dots = $odots = $segments = [];
        foreach ($answers as $a) {
            if ($a == '') {
                continue;
            }
            $f = array_map('trim', explode(',', $a));
            if (self::isDot($f)) {
                // the scorer drops a repeated dot, so it is drawn once
                $p = self::pt($this->xp($f[0]), $y);
                if (count($f) == 3 && $f[2] == 'open') {
                    $odots[$p] = $p;
                } else {
                    $dots[$p] = $p;
                }
                continue;
            }
            if (!isset($f[1]) || !isset($f[2])) {
                throw new CannotDraw($a);
            }
            $lo = ($f[1] === '-oo') ? 1 : max(1, $this->xp($f[1]));
            $hi = ($f[2] === 'oo') ? $s[6] - 1 : min($s[6] - 1, $this->xp($f[2]));
            if ($lo == $hi) {
                continue;
            }
            // The scorer merges overlapping or touching answer segments but compares them with the drawn
            // segments unmerged, so touching segments are drawn as one.
            foreach ($segments as $i => $seg) {
                if ($seg[0] <= $hi && $seg[1] >= $lo) {
                    $lo = min($lo, $seg[0]);
                    $hi = max($hi, $seg[1]);
                    unset($segments[$i]);
                }
            }
            $segments[] = [$lo, $hi];
        }
        foreach ($segments as $seg) {
            $lines[] = [self::pt($seg[0], $y), self::pt($seg[1], $y)];
        }
        return self::join($lines, array_values($dots), array_values($odots), [], []);
    }

    /** Freehand lines: each curve traced every STEP pixels, split where it leaves the visible y range. */
    private function freehand(array $answers): string
    {
        $s = $this->settings;
        $lines = $dots = $odots = [];
        foreach ($answers as $a) {
            if ($a == '') {
                continue;
            }
            $f = explode(',', $a);
            if (self::isDot($f)) {
                $p = self::pt($this->xp(evalbasic($f[0], true)), $this->yp(evalbasic($f[1], true)));
                if (count($f) == 3 && $f[2] == 'open') {
                    $odots[] = $p;
                } else {
                    $dots[] = $p;
                }
                continue;
            }
            $fn = self::func($f[0]);
            $xmin = isset($f[1]) ? $f[1] : $s[0];
            $xmax = isset($f[2]) ? $f[2] : $s[1];
            if ($xmin > $xmax) {
                list($xmin, $xmax) = [$xmax, $xmin];
            }
            $from = max(2 * self::IMGBORDER, $this->xp($xmin));
            $to = min($s[6] - 2 * self::IMGBORDER, $this->xp($xmax));
            // The scorer reads the drawing at every multiple of STEP px, counting a sample once for each
            // segment whose rounded ends contain it. Each sample gets its own 1.2 px segment carrying the
            // curve's exact value there; the joins between those segments contain no sample, so nothing is
            // counted twice and a steep curve loses nothing to interpolation.
            $run = [];
            for ($k = ceil($from / self::STEP); $k * self::STEP <= $to; $k++) {
                $px = $k * self::STEP;
                $y = $fn($this->pxToX($px) + 1E-10);
                if (is_finite($y) && $y > $s[2] && $y < $s[3]) {
                    $run[] = self::pt($px - .6, $this->yp($y));
                    $run[] = self::pt($px + .6, $this->yp($y));
                } else if (count($run)) {
                    $lines[] = $run;
                    $run = [];
                }
            }
            if (count($run) > 1) {
                $lines[] = $run;
            }
        }
        return self::join($lines, $dots, $odots, [], []);
    }

    private static function found(string $key, string $drawing): array
    {
        return ['candidates' => [[$key => $drawing]], 'skip' => null];
    }
}

/** An answer element DrawAnswerBuilder has no drawing for. */
final class CannotDraw extends \Exception
{
}

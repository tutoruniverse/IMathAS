<?php

$GLOBALS['allowedmacros'] = $GLOBALS['allowedmacros'] ?? [];
require_once __DIR__ . '/../../i18n/i18n.php';
require_once __DIR__ . '/../../assessment/mathparser.php';
require_once __DIR__ . '/../../assessment/macros.php';
require_once __DIR__ . '/../../assessment/mathphp2.php';
require_once __DIR__ . '/../../assess2/questions/answerboxhelpers.php';
require_once __DIR__ . '/../../assess2/questions/models/ScoreQuestionParams.php';
require_once __DIR__ . '/../../assess2/questions/scorepart/DrawingScorePart.php';
require_once __DIR__ . '/../../includes/Rand.php';
require_once __DIR__ . '/../../assess2/selftest/DrawAnswerBuilder.php';

use IMathAS\assess2\questions\models\ScoreQuestionParams;
use IMathAS\assess2\questions\scorepart\DrawingScorePart;
use IMathAS\assess2\selftest\DrawAnswerBuilder;
use PHPUnit\Framework\TestCase;

/**
 * DrawAnswerBuilder must draw what DrawingScorePart accepts as correct, and nothing that is merely close:
 * each case builds the drawing, scores it (expect 1), then scores it moved one grid unit right and half a unit
 * down (expect < 1). No line in these cases has slope -1/2, the one direction that move maps onto itself.
 */
final class DrawAnswerBuilderTest extends TestCase
{
    const GRID = '-6,6,-6,6';

    private function drawing(array $vars): string
    {
        $built = DrawAnswerBuilder::forPart($vars, false, 0, 'qn27');
        $this->assertNull($built['skip']);
        return $built['candidates'][0]['qn27'];
    }

    private function score(array $vars, string $drawing): float
    {
        $params = new ScoreQuestionParams();
        $params->setRandWrapper(new Rand())->setQuestionNumber(27)->setIsMultiPartQuestion(false)
            ->setQuestionPartNumber(0)->setAnswerType('draw')->setVarsForScorePart($vars)->setGivenAnswer($drawing);
        return (new DrawingScorePart($params))->getResult()->getRawScore();
    }

    /**
     * Moves every point of a drawing $d pixels right and $d/2 pixels down (only right when $down is false). Twopoint
     * shapes and inequalities start with a tool code, which stays as it is.
     */
    private static function shift(string $drawing, float $d, bool $down = true): string
    {
        $slots = explode(';;', $drawing);
        foreach ($slots as $i => $slot) {
            $hasCode = ($i == 3 || $i == 4);
            $slots[$i] = preg_replace_callback('/\(([^()]*)\)/', function ($m) use ($d, $down, $hasCode) {
                $v = explode(',', $m[1]);
                $start = $hasCode ? 1 : 0;
                for ($k = $start; $k + 1 < count($v); $k += 2) {
                    $v[$k] = $v[$k] + $d;
                    $v[$k + 1] = $v[$k + 1] + ($down ? $d / 2 : 0);
                }
                return '(' . implode(',', $v) . ')';
            }, $slot);
        }
        return implode(';;', $slots);
    }

    private function assertDrawsCorrectly(array $vars, float $unitPx = 24)
    {
        $vars += ['grid' => self::GRID, 'snaptogrid' => 1];
        $drawing = $this->drawing($vars);
        $this->assertGreaterThan(.98, $this->score($vars, $drawing), "built drawing: $drawing");
        $this->assertLessThan(.98, $this->score($vars, self::shift($drawing, $unitPx)), "shifted drawing still scored 1: $drawing");
    }

    public function testVerticalLineMatchesTheDocumentedExample()
    {
        $vars = ['answers' => 'x=3', 'answerformat' => 'twopoint,line', 'grid' => self::GRID, 'snaptogrid' => 1];
        $this->assertSame(';;;;;;(5,221,149,221,125);;', $this->drawing($vars));
    }

    public function testEmptyAnswerIsAnEmptyDrawing()
    {
        $this->assertSame(';;;;;;;;', $this->drawing(['answers' => '', 'answerformat' => 'twopoint']));
    }

    public function testAnswerWithoutNumericCoordinateIsSkipped()
    {
        $built = DrawAnswerBuilder::forPart(['answers' => 'x=y', 'answerformat' => 'twopoint', 'grid' => self::GRID], false, 0, 'qn27');
        $this->assertSame([], $built['candidates']);
        $this->assertContains('cannot draw', $built['skip']);
    }

    /** @dataProvider twopointShapes */
    public function testTwopointShape(string $answers)
    {
        $this->assertDrawsCorrectly(['answers' => $answers, 'answerformat' => 'twopoint']);
    }

    public function twopointShapes(): array
    {
        return [
            'line' => ['2x+1'], 'dashed line' => ['dashedline,x-2'], 'vertical line' => ['x=3'],
            'horizontal line' => ['2'], 'dot' => ['1,2'], 'open dot' => ['1,2,open'],
            'ray' => ['x+1,1,oo'], 'segment' => ['x+1,-2,3'], 'vertical segment' => ['x=2,-1,3'],
            'vector' => ['vector,0,0,3,2'], 'parabola' => ['(x-1)^2-3'], 'horizontal parabola' => ['x=(y-1)^2+2'],
            'abs' => ['abs(x+1)+2'], 'sqrt' => ['sqrt(x-1)+1'], 'cubic' => ['(x-1)^3+2'],
            'cube root' => ['(x-1)^(1/3)+2'], 'exponential' => ['2^x+1'], 'log' => ['log(x+2)+1'],
            'rational' => ['1/(x-2)+1'], 'circle' => ['circle,1,2,3'], 'ellipse' => ['ellipse,1,1,4,2'],
            'vertical hyperbola' => ['verthyperbola,0,0,2,1'], 'horizontal hyperbola' => ['horizhyperbola,0,0,2,1'],
        ];
    }

    public function testTrigShapes()
    {
        $vars = ['grid' => '-2pi,2pi,-4,4,pi/2,1', 'snaptogrid' => 'pi/4:1', 'answerformat' => 'twopoint'];
        foreach (['2cos(x)+1', 'sin(2x)', 'tan(x/2)'] as $answer) {
            $this->assertDrawsCorrectly(['answers' => $answer] + $vars, 298 / (4 * M_PI) * M_PI / 4 * 2);
        }
    }

    public function testSeveralTwopointElementsAtOnce()
    {
        $this->assertDrawsCorrectly(['answers' => ['x=1', '2x-1', '0,3', '2,2,open'], 'answerformat' => 'twopoint']);
    }

    public function testPartweightsDrawOnlyTheAlternativeWorthTheMost()
    {
        $vars = ['answers' => ['2x+1', '-2x+1', 'x+2'], 'partweights' => [1, .6, .4], 'answerformat' => 'twopoint',
            'grid' => self::GRID, 'snaptogrid' => 1];
        $drawing = $this->drawing($vars);
        $this->assertSame(1, substr_count($drawing, '(5,'), "one line expected: $drawing");
        $this->assertEquals(1, $this->score($vars, $drawing));
    }

    public function testPartweightsThatShareTheCreditDrawEveryElement()
    {
        $this->assertDrawsCorrectly(['answers' => ['2x+1', '1,3', '-2,-1'], 'partweights' => [.5, .25, .25], 'answerformat' => 'twopoint']);
    }

    public function testClosedPolygonWithARepeatedVertex()
    {
        $this->assertDrawsCorrectly(['answers' => ['1,1', '3,1', '3,1', '3,3', '1,1'], 'answerformat' => 'closedpolygon']);
    }

    /** @dataProvider inequalities */
    public function testInequality(string $answer)
    {
        $this->assertDrawsCorrectly(['answers' => $answer, 'answerformat' => 'inequality']);
    }

    public function inequalities(): array
    {
        return ['linear, solid' => ['>=2x+1'], 'linear, dashed' => ['<x-1'], 'vertical' => ['x<3'],
            'quadratic' => ['>=x^2-1'], 'abs' => ['<abs(x)+1']];
    }

    public function testNumberlineDrawsTouchingSegmentsAsOne()
    {
        $vars = ['answers' => ['0,-2,2', '-2,0,open', '2,0,open', '0,2,oo', '2,0,open'], 'answerformat' => 'numberline',
            'grid' => '-10,10,0,0,1,1,600', 'snaptogrid' => 1];
        $drawing = $this->drawing($vars);
        $this->assertSame(1, substr_count(explode(';;', $drawing)[0], ';') + 1, "one segment expected: $drawing");
        $this->assertGreaterThan(.98, $this->score($vars, $drawing));
        $this->assertLessThan(.98, $this->score($vars, self::shift($drawing, 30, false)));
    }

    public function testFreehandCurvesAndDots()
    {
        $this->assertDrawsCorrectly(['answers' => ['x^2-3,-2,2', '1,1', '-3,4,open'], 'answerformat' => 'line,dot,opendot']);
    }

    public function testFreehandSteepCurveThatLeavesTheGrid()
    {
        $this->assertDrawsCorrectly(['answers' => '0.3(x+2)^4(x-3)^3(x+1)^2', 'answerformat' => 'freehand', 'grid' => '-5,5,-5,5,1,1'], 290 / 10);
    }
}

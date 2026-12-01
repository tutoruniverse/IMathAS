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

use IMathAS\assess2\questions\models\ScoreQuestionParams;
use IMathAS\assess2\questions\scorepart\DrawingScorePart;
use PHPUnit\Framework\TestCase;

/**
 * DrawingScorePart also builds a text description of each drawn element for the LLM (fans_* helpers).
 * That description must never change the score: on PHP 8 a helper that divides by zero used to throw
 * out of getResult(), and the draw part scored 0 for a correct drawing.
 *
 * Grid -6..6 with snaptogrid 1 gives a 298 px canvas: 24 px per unit, x = 0 at 149 px, y = 0 at 149 px.
 */
final class DrawingScorePartDescriptionTest extends TestCase
{
    private function score(array $vars, string $givenans): DrawingScorePart
    {
        $params = new ScoreQuestionParams();
        $params->setRandWrapper(new Rand())
            ->setQuestionNumber(27)
            ->setIsMultiPartQuestion(false)
            ->setQuestionPartNumber(0)
            ->setAnswerType('draw')
            ->setVarsForScorePart($vars + ['grid' => '-6,6,-6,6', 'snaptogrid' => 1])
            ->setGivenAnswer($givenans);
        return new DrawingScorePart($params);
    }

    public function testVerticalTwoPointLineScoresFullCredit()
    {
        // x = 3 drawn through (3, 0) and (3, 2)
        $part = $this->score(['answers' => 'x=3', 'answerformat' => 'twopoint,line'], ';;;;;;(5,221,149,221,101);;;;');
        $this->assertEquals(1, $part->getResult()->getRawScore());
        $this->assertEquals([['line: x = 3']], $part->getFunctionAnswer());
    }

    public function testClosedPolygonWithVerticalSidesScoresFullCredit()
    {
        // square (1,1) (3,1) (3,3) (1,3)
        $vars = ['answers' => ['1,1', '3,1', '3,3', '1,3', '1,1'], 'answerformat' => 'closedpolygon'];
        $part = $this->score($vars, '(173,125),(221,125),(221,77),(173,77),(173,125);;;;;;;;');
        $this->assertEquals(1, $part->getResult()->getRawScore());
    }

    public function testDescriptionThatCannotBeBuiltIsSkippedWithoutChangingTheScore()
    {
        // a cosine whose two points share x has no period: its description divides by zero,
        // the line next to it is still described and scored
        $part = $this->score(['answers' => 'x=3', 'answerformat' => 'twopoint,line,cos'],
            ';;;;;;(5,221,149,221,101),(9,100,149,100,101);;;;');
        $result = $part->getResult();
        $this->assertEquals([['line: x = 3']], $part->getFunctionAnswer());
        $this->assertGreaterThan(0, $result->getRawScore());
    }
}

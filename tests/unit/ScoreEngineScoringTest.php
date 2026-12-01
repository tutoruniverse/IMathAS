<?php

$GLOBALS['allowedmacros'] = $GLOBALS['allowedmacros'] ?? [];
$GLOBALS['CFG'] = $GLOBALS['CFG'] ?? [];
$GLOBALS['myrights'] = $GLOBALS['myrights'] ?? 0;
$GLOBALS['userid'] = $GLOBALS['userid'] ?? 0;
require_once __DIR__ . '/../../i18n/i18n.php';
require_once __DIR__ . '/../../includes/sanitize.php';
require_once __DIR__ . '/../../assess2/AssessStandalone.php';

use PHPUnit\Framework\TestCase;

/**
 * Scoring through AssessStandalone, the way scores.php scores a question for MathGPT.
 * Question 27 is scored; multipart inputs are qn28000, qn28001, ...
 */
final class ScoreEngineScoringTest extends TestCase
{
    private function score(string $qtype, string $control, array $post, array $parts): array
    {
        $_SESSION = $_SESSION ?? [];
        $_SESSION['graphdisp'] = 0;
        $a2 = new AssessStandalone(new PDO('sqlite::memory:'));
        $a2->setQuestionData(27, ['id' => 27, 'qtype' => $qtype, 'control' => $control, 'qtext' => '', 'answer' => '',
            'solution' => '', 'hasimg' => 0, 'extref' => '', 'solutionopts' => 0, 'userights' => 0, 'ownerid' => 1]);
        $a2->setState(['seeds' => [27 => 1], 'qsid' => [27 => 27], 'stuanswers' => [], 'stuanswersval' => [],
            'scorenonzero' => [28 => -1], 'scoreiscorrect' => [28 => -1], 'partattemptn' => [27 => []],
            'rawscores' => [27 => []]]);
        $_POST = $post;
        $toscore = [];
        foreach ($parts as $pn) {
            $toscore[$pn] = true;
        }
        $level = ob_get_level();
        $result = $a2->scoreQuestion(27, $toscore);
        // ScoreEngine does not leave output buffering as it found it: restore the level PHPUnit expects
        while (ob_get_level() > $level) {
            ob_end_clean();
        }
        while (ob_get_level() < $level) {
            ob_start();
        }
        return $result;
    }

    public function testMultipartPartThatFailsToScoreGetsZeroNotThePreviousPartsScore()
    {
        // part 1 names an answer type that does not exist, so scoring it throws
        $result = $this->score('multipart', "\$anstypes = array(\"number\",\"nosuchtype\")\n\$answer[0] = 3\n\$answer[1] = 4",
            ['qn28000' => '3', 'qn28001' => '4'], [0, 1]);
        $this->assertEquals(1, $result['raw'][0]);
        $this->assertEquals(0, $result['raw'][1]);
    }

    /** @dataProvider listAnswers */
    public function testCalculatedListKeepsInfinityAndDneEntries(string $answer, string $given, float $expected)
    {
        $result = $this->score('calculated', "\$answer = \"$answer\"\n\$answerformat = \"list\"", ['qn27' => $given], [0]);
        $this->assertEquals($expected, $result['raw'][0], "answer $answer, given $given", .001);
    }

    public function listAnswers(): array
    {
        return [
            'correct list with oo' => ['4,oo', '4,oo', 1],
            'correct list with oo, other order' => ['4,oo', 'oo,4', 1],
            'correct list with a negative number and oo' => ['-2,oo', '-2,oo', 1],
            'correct list with DNE' => ['4,DNE', '4,DNE', 1],
            'extra oo costs credit' => ['4', '4,oo', 2 / 3],
            'extra DNE costs credit' => ['4', '4,DNE', 2 / 3],
            'extra number costs credit' => ['4', '4,5', 2 / 3],
            'numbers only' => ['3,4', '4,3', 1],
        ];
    }
}

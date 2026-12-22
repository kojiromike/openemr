<?php

/**
 * Isolated tests for option codes rendered by generate_qoe_html().
 *
 * @package   OpenEMR
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Orders;

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

final class QoeResultSet
{
    private int $index = 0;

    /** @param list<array<string, mixed>> $rows */
    public function __construct(private readonly array $rows)
    {
    }

    /** @return array<string, mixed>|false */
    public function fetch(): array|false
    {
        return $this->rows[$this->index++] ?? false;
    }
}

final class QoeStubs
{
    /** @var list<array<string, mixed>> */
    public static array $questions = [];

    /** @var list<array<string, mixed>> */
    public static array $answers = [];

    public static function sqlStatement(mixed $statement): QoeResultSet
    {
        $rows = is_string($statement) && str_contains($statement, 'FROM procedure_answers')
            ? self::$answers
            : self::$questions;
        return new QoeResultSet($rows);
    }

    /** @return array<string, mixed>|false */
    public static function sqlFetchArray(mixed $result): array|false
    {
        if ($result instanceof QoeResultSet) {
            return $result->fetch();
        }
        return false;
    }
}

#[RunTestsInSeparateProcesses]
final class GenerateQoeHtmlTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        require_once __DIR__ . '/qoe_test_stubs.php.txt';
        if (!function_exists('generate_qoe_html')) {
            require_once __DIR__ . '/../../../../interface/orders/qoe.inc.php';
        }
    }

    protected function setUp(): void
    {
        QoeStubs::$questions = [];
        QoeStubs::$answers = [];
    }

    public function testCheckboxOptionWithZeroCodeKeepsItsCode(): void
    {
        $html = $this->renderQuestion('M', '0;One:1');

        self::assertStringContainsString(
            "<input class='input-sm' type='checkbox' name='a' value='0' />0</label>",
            $html
        );
        self::assertStringContainsString(
            "<input class='input-sm' type='checkbox' name='n' value='1' />One</label>",
            $html
        );
    }

    public function testDropListOptionWithZeroCodeKeepsItsCode(): void
    {
        $html = $this->renderQuestion('S', 'One:1;Two:2;Three:3;Four:4;Five:5;Zero:0');

        self::assertStringContainsString("<option value='0'>Zero</option>", $html);
        self::assertStringNotContainsString("value='Zero'", $html);
    }

    public function testDropListMarksZeroCodeSelected(): void
    {
        $html = $this->renderQuestion(
            'S',
            'One:1;Two:2;Three:3;Four:4;Five:5;Zero:0',
            ['0']
        );

        self::assertStringContainsString("<option value='0' selected>Zero</option>", $html);
    }

    public function testRadioOptionsWithZeroCodeKeepTheirCodes(): void
    {
        $html = $this->renderQuestion('R', 'a:b:c;0;Zero:0;');

        self::assertStringContainsString(
            "<input type='radio' name='ans0_Q1' value='b' />a</label>",
            $html
        );
        self::assertStringContainsString(
            "<input type='radio' name='ans0_Q1' value='0' />0</label>",
            $html
        );
        self::assertStringContainsString(
            "<input type='radio' name='ans0_Q1' value='0' />Zero</label>",
            $html
        );
        self::assertStringContainsString(
            "<input type='radio' name='ans0_Q1' value='' />No Answer</label>",
            $html
        );
        self::assertSame(2, substr_count($html, "value='0'"));
        self::assertStringNotContainsString("value='Zero'", $html);
    }

    public function testRadioZeroCodeRoundTripsZeroAnswer(): void
    {
        $html = $this->renderQuestion('R', 'No:0;Yes:1', ['0']);

        self::assertStringContainsString(
            "<input type='radio' name='ans0_Q1' value='0' checked />No</label>",
            $html
        );
        self::assertStringContainsString(
            "<input type='radio' name='ans0_Q1' value='1' />Yes</label>",
            $html
        );
        self::assertStringNotContainsString('No Answer', $html);
    }

    /** @param list<string> $answers */
    private function renderQuestion(string $fldtype, string $options, array $answers = []): string
    {
        QoeStubs::$questions = [[
            'question_code' => 'Q1',
            'question_text' => 'Question',
            'options' => $options,
            'required' => 0,
            'maxsize' => 0,
            'fldtype' => $fldtype,
            'tips' => '',
        ]];
        QoeStubs::$answers = [];
        foreach ($answers as $answer) {
            QoeStubs::$answers[] = ['answer' => $answer];
        }

        $orderId = $answers === [] ? 0 : 1;
        $dbSeq = $answers === [] ? 0 : 1;

        return \generate_qoe_html(1, $orderId, $dbSeq, '0');
    }
}

<?php

namespace App\Imports;

use App\Models\ExamQuestions;
use App\Models\QuestionOptions;
use App\Models\Questions;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Maatwebsite\Excel\Concerns\WithCalculatedFormulas;
use Maatwebsite\Excel\Concerns\WithHeadingRow;

/**
 * Reads a bulk-question file (first sheet only) and turns it into questions.
 *
 * Supported layouts (header row is required):
 *
 * 1. Template layout (one row per question) - recommended
 *    Question | Option A | Option B | Option C | Option D | Option E | Correct Answer | Score
 *    "Correct Answer" is the letter of the right option (A-E) or its exact text.
 *
 * 2. Legacy layout (one row per question, followed by one row per option)
 *    Type | Question Text | Option Text | Is Correct | Score
 *    Type is "question" or "option"; Is Correct is 1/0, yes/no or true/false.
 *
 * Nothing is saved unless every row is valid.
 */
class QuestionsImport implements WithHeadingRow, WithCalculatedFormulas
{
    public const OPTION_LETTERS = ['A', 'B', 'C', 'D', 'E', 'F'];

    public const MAX_QUESTIONS = 1000;

    /**
     * @param  Collection  $sheets  Result of Excel::toCollection()
     * @return array{questions: array, errors: string[]}
     */
    public static function parse(Collection $sheets): array
    {
        $rows = collect($sheets->first() ?? [])
            ->map(fn ($row) => collect($row)->mapWithKeys(
                fn ($value, $key) => [strtolower(trim((string) $key)) => $value]
            )->all());

        if ($rows->isEmpty()) {
            return ['questions' => [], 'errors' => ['The file has no questions. Fill in the "Questions" sheet (first tab) below the header row.']];
        }

        $headers = array_keys($rows->first());

        if (in_array('type', $headers, true)) {
            $result = self::parseLegacy($rows);
        } elseif (in_array('question', $headers, true) || in_array('question_text', $headers, true)) {
            $result = self::parseTemplate($rows);
        } else {
            return ['questions' => [], 'errors' => [
                'Could not find the header row. The first row of the first sheet must be: '
                . 'Question, Option A, Option B, Option C, Option D, Option E, Correct Answer, Score. '
                . 'Download a fresh template from the questions page and try again.',
            ]];
        }

        if (empty($result['errors']) && count($result['questions']) > self::MAX_QUESTIONS) {
            $result['errors'][] = 'A single upload can contain at most ' . self::MAX_QUESTIONS . ' questions. Split the file and upload in parts.';
        }

        return $result;
    }

    /**
     * Save parsed questions to the exam in one transaction.
     */
    public static function save($examId, array $questions): void
    {
        DB::transaction(function () use ($examId, $questions) {
            foreach ($questions as $item) {
                $question = Questions::create([
                    'question' => $item['question'],
                    'score' => $item['score'],
                ]);

                ExamQuestions::create([
                    'questionId' => $question->questionId,
                    'examId' => $examId,
                    'score' => $item['score'],
                ]);

                foreach ($item['options'] as $option) {
                    QuestionOptions::create([
                        'questionId' => $question->questionId,
                        'optionDetail' => $option['optionDetail'],
                        'isCorrect' => $option['isCorrect'] ? 1 : 0,
                    ]);
                }
            }
        });
    }

    private static function parseTemplate(Collection $rows): array
    {
        $questions = [];
        $errors = [];

        foreach ($rows->values() as $index => $row) {
            $line = $index + 2; // +1 for header row, +1 for 1-based numbering
            $text = self::clean($row['question'] ?? $row['question_text'] ?? null);

            $options = [];
            foreach (self::OPTION_LETTERS as $letter) {
                $value = self::clean($row['option_' . strtolower($letter)] ?? null);
                if ($value !== '') {
                    $options[$letter] = $value;
                }
            }

            $answer = self::clean($row['correct_answer'] ?? $row['answer'] ?? null);
            $rawScore = $row['score'] ?? $row['marks'] ?? $row['mark'] ?? null;

            // Fully blank row: ignore.
            if ($text === '' && empty($options) && $answer === '' && self::clean($rawScore) === '') {
                continue;
            }

            $rowErrors = [];

            if ($text === '') {
                $rowErrors[] = 'Question is empty';
            }

            if (count($options) < 2) {
                $rowErrors[] = 'at least two options are required (Option A and Option B)';
            }

            $correctLetter = null;
            if ($answer === '') {
                $rowErrors[] = 'Correct Answer is empty (enter the letter of the right option, e.g. B)';
            } else {
                $normalised = strtoupper(preg_replace('/^option\s*/i', '', $answer));
                if (isset($options[$normalised])) {
                    $correctLetter = $normalised;
                } else {
                    foreach ($options as $letter => $value) {
                        if (mb_strtolower($value) === mb_strtolower($answer)) {
                            $correctLetter = $letter;
                            break;
                        }
                    }
                }
                if ($correctLetter === null && count($options) >= 2) {
                    $rowErrors[] = 'Correct Answer "' . $answer . '" does not match any filled option (use A-' . array_key_last($options) . ')';
                }
            }

            [$score, $scoreError] = self::parseScore($rawScore);
            if ($scoreError) {
                $rowErrors[] = $scoreError;
            }

            if ($rowErrors) {
                $errors[] = 'Row ' . $line . ': ' . implode('; ', $rowErrors) . '.';
                continue;
            }

            $questions[] = [
                'question' => $text,
                'score' => $score,
                'options' => array_values(array_map(
                    fn ($letter, $value) => [
                        'optionDetail' => $value,
                        'isCorrect' => $letter === $correctLetter,
                    ],
                    array_keys($options),
                    $options
                )),
            ];
        }

        return ['questions' => $questions, 'errors' => $errors];
    }

    private static function parseLegacy(Collection $rows): array
    {
        $questions = [];
        $errors = [];
        $current = null;

        $finish = function () use (&$current, &$questions, &$errors) {
            if ($current === null) {
                return;
            }
            $problems = [];
            if (count($current['options']) < 2) {
                $problems[] = 'needs at least two option rows under it';
            }
            $correct = count(array_filter($current['options'], fn ($o) => $o['isCorrect']));
            if ($correct === 0) {
                $problems[] = 'has no option marked as correct (Is Correct = 1)';
            } elseif ($correct > 1) {
                $problems[] = 'has more than one option marked as correct';
            }
            if ($problems) {
                $errors[] = 'Question on row ' . $current['line'] . ' ' . implode(' and ', $problems) . '.';
            } else {
                unset($current['line']);
                $questions[] = $current;
            }
            $current = null;
        };

        foreach ($rows->values() as $index => $row) {
            $line = $index + 2;
            $type = strtolower(self::clean($row['type'] ?? null));

            if ($type === '' && self::clean($row['question_text'] ?? null) === '' && self::clean($row['option_text'] ?? null) === '') {
                continue;
            }

            if ($type === 'question') {
                $finish();
                $text = self::clean($row['question_text'] ?? $row['question'] ?? null);
                [$score, $scoreError] = self::parseScore($row['score'] ?? null);
                $rowErrors = [];
                if ($text === '') {
                    $rowErrors[] = 'Question Text is empty';
                }
                if ($scoreError) {
                    $rowErrors[] = $scoreError;
                }
                if ($rowErrors) {
                    $errors[] = 'Row ' . $line . ': ' . implode('; ', $rowErrors) . '.';
                    $current = null;
                    continue;
                }
                $current = ['question' => $text, 'score' => $score, 'options' => [], 'line' => $line];
            } elseif ($type === 'option') {
                $text = self::clean($row['option_text'] ?? null);
                if ($current === null) {
                    // Only report if the option isn't sitting under a question that already failed.
                    if (empty($errors)) {
                        $errors[] = 'Row ' . $line . ': option row has no question row above it.';
                    }
                    continue;
                }
                if ($text === '') {
                    $errors[] = 'Row ' . $line . ': Option Text is empty.';
                    continue;
                }
                $current['options'][] = [
                    'optionDetail' => $text,
                    'isCorrect' => self::truthy($row['is_correct'] ?? null),
                ];
            } else {
                $errors[] = 'Row ' . $line . ': Type must be "question" or "option".';
            }
        }

        $finish();

        return ['questions' => $questions, 'errors' => $errors];
    }

    /**
     * @return array{0: int|null, 1: string|null}
     */
    private static function parseScore($value): array
    {
        $value = self::clean($value);

        if ($value === '') {
            return [null, 'Score is empty'];
        }
        if (! is_numeric($value)) {
            return [null, 'Score "' . $value . '" is not a number'];
        }

        $number = (float) $value;
        if ($number <= 0) {
            return [null, 'Score must be greater than 0'];
        }
        if (floor($number) != $number) {
            return [null, 'Score must be a whole number'];
        }

        return [(int) $number, null];
    }

    private static function truthy($value): bool
    {
        if (is_bool($value)) {
            return $value;
        }

        return in_array(strtolower(self::clean($value)), ['1', 'true', 'yes', 'y', 'correct', 'x'], true);
    }

    private static function clean($value): string
    {
        if ($value === null) {
            return '';
        }
        if (is_bool($value)) {
            return $value ? 'TRUE' : 'FALSE';
        }
        if (is_float($value) && floor($value) == $value && abs($value) < PHP_INT_MAX) {
            $value = (int) $value; // 4.0 -> "4"
        }

        // Normalise non-breaking spaces and trim.
        return trim(str_replace("\u{00A0}", ' ', (string) $value));
    }
}

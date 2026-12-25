<?php

namespace App\Support;

/**
 * A starter question bank a recruiter can add with one click: general aptitude, technical
 * basics and two interview questions. Teams are expected to edit them and add their own.
 * Every answer here was worked out by hand; keep it that way when adding more.
 */
final class SampleQuestions
{
    /**
     * In the shape QuestionRequest accepts: choice questions list options and the indexes of the
     * correct ones; written and code questions list key points, whose marks add up to the question's.
     *
     * @return list<array<string, mixed>>
     */
    public static function all(): array
    {
        return [
            // --- Aptitude ---
            self::single('Quantitative', 'A shirt costs ₹800 after a 20% discount. What was its price before the discount?',
                ['₹960', '₹1,000', '₹1,040', '₹1,200'], 1), // 800 / 0.8
            self::single('Quantitative', 'What comes next in the series 2, 6, 12, 20, 30, …?',
                ['40', '42', '44', '48'], 1), // differences 4, 6, 8, 10, then 12
            self::single('Quantitative', 'A train 150 metres long passes a pole in 10 seconds. What is its speed?',
                ['45 km/h', '50 km/h', '54 km/h', '60 km/h'], 2), // 15 m/s × 3.6
            self::single('Quantitative', 'Pipe A fills a tank in 6 hours and pipe B fills it in 3 hours. How long do they take together?',
                ['1.5 hours', '2 hours', '2.5 hours', '4.5 hours'], 1), // 1/6 + 1/3 = 1/2
            self::single('Quantitative', 'The average of five numbers is 18. After one number is removed, the average of the other four is 16. Which number was removed?',
                ['20', '24', '26', '28'], 2), // 90 − 64
            self::single('Logical reasoning', 'All bloops are razzies, and all razzies are lazzies. Which statement must be true?',
                ['All bloops are lazzies', 'All lazzies are bloops', 'Some razzies are not bloops', 'No lazzies are bloops'], 0),
            self::single('Logical reasoning', 'A clock shows 3:15. What is the smaller angle between the hour hand and the minute hand?',
                ['0°', '7.5°', '15°', '22.5°'], 1), // hour hand 97.5°, minute hand 90°
            self::multiple('Quantitative', 'Which of these numbers are prime? Select all that apply.',
                ['21', '23', '27', '29', '33'], [1, 3]), // 21 = 3×7, 27 = 3³, 33 = 3×11
            self::single('Verbal', 'Which word is closest in meaning to “meticulous”?',
                ['Careless', 'Careful and precise', 'Quick', 'Generous'], 1),

            // --- Technical ---
            self::single('Web', 'What does the HTTP status code 404 mean?',
                ['The server had an error', 'The resource was not found', 'You are not signed in', 'The resource moved permanently'], 1),
            self::multiple('Web', 'Which of these are HTTP request methods? Select all that apply.',
                ['GET', 'FETCH', 'PATCH', 'DELETE', 'SEND'], [0, 2, 3]),
            self::single('SQL', 'Which SQL clause filters groups after they have been aggregated?',
                ['WHERE', 'HAVING', 'ORDER BY', 'GROUP BY'], 1),
            self::single('Algorithms', 'What is the time complexity of binary search on a sorted array of n items?',
                ['O(1)', 'O(log n)', 'O(n)', 'O(n log n)'], 1),
            self::single('Git', 'Which Git command creates a new branch called "new" and switches to it?',
                ['git branch -d new', 'git checkout -b new', 'git merge new', 'git push new'], 1),
            self::single('Python', 'What does len({1, 2, 2, 3}) return in Python?',
                ['2', '3', '4', 'It raises an error'], 1), // a set keeps one 2
            [
                'type' => 'short_text',
                'topic' => 'Computer science',
                'body' => 'In one or two sentences, explain the difference between a process and a thread.',
                'marks' => 2,
                'key_points' => [
                    ['text' => 'A process has its own memory space', 'marks' => 1],
                    ['text' => 'Threads of the same process share its memory', 'marks' => 1],
                ],
            ],
            [
                'type' => 'code',
                'topic' => 'Python',
                'body' => "Write a Python function is_palindrome(s) that returns True if the string reads the same forwards and backwards, ignoring upper and lower case, and False otherwise.\n\nExample: is_palindrome(\"Level\") returns True.",
                'code_language' => 'python',
                'marks' => 4,
                'key_points' => [
                    ['text' => 'Ignores case, for example by lower-casing the string', 'marks' => 1],
                    ['text' => 'Compares the string with its reverse, or checks characters from both ends', 'marks' => 2],
                    ['text' => 'Returns True or False for every input, including an empty string', 'marks' => 1],
                ],
            ],

            // --- Interview ---
            [
                'type' => 'long_text',
                'topic' => 'Behavioural',
                'body' => 'Tell us about a time you had to learn a new tool or technology quickly. What did you do, and what was the result?',
                'marks' => 5,
                'key_points' => [
                    ['text' => 'Describes a specific situation and the tool or technology', 'marks' => 1],
                    ['text' => 'Explains the steps they took to learn it', 'marks' => 2],
                    ['text' => 'States a concrete result, or what they would do differently', 'marks' => 2],
                ],
            ],
            [
                'type' => 'long_text',
                'topic' => 'Behavioural',
                'body' => 'A teammate’s code has a bug that will delay a release. How would you handle it?',
                'marks' => 5,
                'key_points' => [
                    ['text' => 'Raises it with the teammate directly and respectfully', 'marks' => 2],
                    ['text' => 'Focuses on fixing the problem or finding a workaround', 'marks' => 2],
                    ['text' => 'Keeps the team informed about the effect on the release', 'marks' => 1],
                ],
            ],
        ];
    }

    /** @param list<string> $options */
    private static function single(string $topic, string $body, array $options, int $correct): array
    {
        return ['type' => 'single_choice', 'topic' => $topic, 'body' => $body, 'options' => $options, 'correct' => [$correct], 'marks' => 1];
    }

    /**
     * @param  list<string>  $options
     * @param  list<int>  $correct
     */
    private static function multiple(string $topic, string $body, array $options, array $correct): array
    {
        return ['type' => 'multiple_choice', 'topic' => $topic, 'body' => $body, 'options' => $options, 'correct' => $correct, 'marks' => 2];
    }
}

<?php

declare(strict_types=1);

namespace Cmd\Reports\Pmod\Support;

use Illuminate\Support\Str;

/**
 * Whether the name on a bank account belongs to the client or the co-applicant. A nickname, an initial or
 * a joint name ("John and Mary Doe") doesn't count: a person decides those.
 */
final class PmodAccountHolderMatcher
{
    private const IGNORED_WORDS = ['MR', 'MRS', 'MS', 'DR', 'JR', 'SR', 'II', 'III', 'IV'];

    /** @param list<array{first_name: string, last_name: string}> $people */
    public static function matches(string $holder, array $people): bool
    {
        if (preg_match('/[&+\/]|\b(and|or)\b/i', $holder) === 1) {
            return false;
        }

        $words = self::words($holder);

        foreach ($people as $person) {
            $first = self::words($person['first_name'])[0] ?? '';
            $last = implode('', self::words($person['last_name']));
            if ($first === '' || $last === '') {
                continue;
            }

            for ($i = 1; $i < count($words); $i++) {
                // "John Michael Doe"
                if ($words[0] === $first && implode('', array_slice($words, $i)) === $last) {
                    return true;
                }
                // "Doe, John Michael"
                if ($words[$i] === $first && implode('', array_slice($words, 0, $i)) === $last) {
                    return true;
                }
            }
        }

        return false;
    }

    /** @return list<string> */
    private static function words(string $name): array
    {
        $name = str_replace(["'", '.', '`'], '', Str::ascii($name));
        $words = preg_split('/[^A-Z0-9]+/', strtoupper($name), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return array_values(array_diff($words, self::IGNORED_WORDS));
    }
}

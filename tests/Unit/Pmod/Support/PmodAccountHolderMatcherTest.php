<?php

declare(strict_types=1);

namespace Cmd\Reports\Tests\Unit\Pmod\Support;

use Cmd\Reports\Pmod\Support\PmodAccountHolderMatcher;
use Cmd\Reports\Tests\TestCase;

final class PmodAccountHolderMatcherTest extends TestCase
{
    public function test_accepts_the_client_and_the_co_applicant(): void
    {
        foreach ([
            ['John Doe', 'John', 'Doe'],
            ['JOHN MICHAEL DOE', 'John', 'Doe'],
            ['John M. Doe Jr.', 'John', 'Doe'],
            ['Doe, John', 'John', 'Doe'],
            ['Doe John Michael', 'John', 'Doe'],
            ['Mr John Doe', 'John Michael', 'Doe III'],
            ['Maria De La Cruz', 'Maria', 'Delacruz'],
            ['Jose Nunez', 'José', 'Núñez'],
            ["Sean O'Brien", 'Sean', 'OBrien'],
            ['Ann Smith Jones', 'Ann', 'Smith-Jones'],
        ] as [$holder, $first, $last]) {
            self::assertTrue(PmodAccountHolderMatcher::matches($holder, [
                ['first_name' => 'Someone', 'last_name' => 'Else'],
                ['first_name' => $first, 'last_name' => $last],
            ]), $holder);
        }
    }

    public function test_leaves_every_other_name_to_a_person(): void
    {
        foreach ([
            'Mark Smith',
            'Mary Doe',
            'John Smith',
            'John Ashdoe',
            'John',
            'Doe',
            'J Doe',
            'Johnny Doe',
            'John Doe & Mary Doe',
            'Mary and John Doe',
            'Mary or John Doe',
            'John/Mary Doe',
            'Doe Plumbing LLC',
            'John Doe Plumbing LLC',
            '',
        ] as $holder) {
            self::assertFalse(PmodAccountHolderMatcher::matches($holder, [['first_name' => 'John', 'last_name' => 'Doe']]), $holder);
        }
    }

    public function test_an_empty_name_in_forth_matches_nobody(): void
    {
        self::assertFalse(PmodAccountHolderMatcher::matches('John Doe', []));
        self::assertFalse(PmodAccountHolderMatcher::matches('John Doe', [['first_name' => 'John', 'last_name' => '']]));
        self::assertFalse(PmodAccountHolderMatcher::matches('John Doe', [['first_name' => '', 'last_name' => 'Doe']]));
    }
}

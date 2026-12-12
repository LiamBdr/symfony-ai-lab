<?php

namespace App\Tests\Conversation;

use App\Conversation\Author;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AuthorTest extends TestCase
{
    #[DataProvider('messages')]
    public function testTheAgentNamedByAVisitorIsFound(string $message, ?Author $expected): void
    {
        self::assertSame($expected, Author::addressedIn($message));
    }

    /**
     * @return iterable<string, array{string, ?Author}>
     */
    public static function messages(): iterable
    {
        yield 'name first' => ['Ada, embrasse-moi', Author::Ada];
        yield 'name inside, any case' => ['et toi ALAN ?', Author::Alan];
        yield 'both agents, the first named answers' => ['Salut Ada, pourquoi tu compares Alan à un caillou ?', Author::Ada];
        yield 'nobody' => ['qui êtes-vous ?', null];
        yield 'name inside another word' => ['une bonne adaptation', null];
    }
}

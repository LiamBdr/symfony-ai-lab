<?php

namespace App\Tests\Conversation;

use App\Conversation\VisitorIdentity;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Cookie;

final class VisitorIdentityTest extends TestCase
{
    public function testAGeneratedIdentifierIsValidAndUnique(): void
    {
        $id = VisitorIdentity::generate();

        self::assertTrue(VisitorIdentity::isValid($id));
        self::assertNotSame($id, VisitorIdentity::generate());
    }

    #[DataProvider('invalidIdentifiers')]
    public function testMalformedIdentifiersAreRejected(?string $id): void
    {
        self::assertFalse(VisitorIdentity::isValid($id));
    }

    /**
     * @return iterable<string, array{?string}>
     */
    public static function invalidIdentifiers(): iterable
    {
        yield 'missing' => [null];
        yield 'empty' => [''];
        yield 'too short' => ['abc123'];
        yield 'uppercase' => ['0123456789ABCDEF0123456789ABCDEF'];
        yield 'not hexadecimal' => ['zz23456789abcdef0123456789abcdef'];
    }

    public function testTheLabelIsAFriendlyNameThatStaysTheSame(): void
    {
        $label = VisitorIdentity::label('0123456789abcdef0123456789abcdef');

        self::assertMatchesRegularExpression('/^\p{Lu}\p{Ll}+ \p{Ll}+$/u', $label);
        self::assertSame($label, VisitorIdentity::label('0123456789abcdef0123456789abcdef'));
    }

    public function testTheAdjectiveAgreesWithTheAnimal(): void
    {
        for ($i = 0; $i < 200; ++$i) {
            [$animal, $adjective] = explode(' ', VisitorIdentity::label(VisitorIdentity::generate()));
            $feminine = \in_array($animal, VisitorIdentity::FEMININE_ANIMALS, true);

            self::assertTrue($feminine || \in_array($animal, VisitorIdentity::MASCULINE_ANIMALS, true));
            self::assertContains($adjective, array_column(VisitorIdentity::ADJECTIVES, $feminine ? 1 : 0));
        }
    }

    public function testTheCookieIsHttpOnlyLaxAndLongLived(): void
    {
        $cookie = VisitorIdentity::cookie('0123456789abcdef0123456789abcdef', true);

        self::assertSame(VisitorIdentity::COOKIE, $cookie->getName());
        self::assertTrue($cookie->isHttpOnly());
        self::assertTrue($cookie->isSecure());
        self::assertSame(Cookie::SAMESITE_LAX, $cookie->getSameSite());
        self::assertGreaterThan(time() + 360 * 86400, $cookie->getExpiresTime());
    }
}

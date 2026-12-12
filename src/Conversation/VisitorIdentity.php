<?php

namespace App\Conversation;

use Symfony\Component\HttpFoundation\Cookie;

final class VisitorIdentity
{
    public const string COOKIE = 'visitor_id';

    public const array FEMININE_ANIMALS = ['Loutre', 'Chouette', 'Tortue', 'Coccinelle', 'Abeille', 'Mésange', 'Gazelle', 'Marmotte', 'Girafe', 'Libellule'];

    public const array MASCULINE_ANIMALS = ['Hibou', 'Panda', 'Renard', 'Koala', 'Hérisson', 'Dauphin', 'Écureuil', 'Pingouin', 'Lama', 'Colibri'];

    public const array ADJECTIVES = [
        ['curieux', 'curieuse'],
        ['rêveur', 'rêveuse'],
        ['malicieux', 'malicieuse'],
        ['joyeux', 'joyeuse'],
        ['songeur', 'songeuse'],
        ['espiègle', 'espiègle'],
        ['pensif', 'pensive'],
        ['enjoué', 'enjouée'],
        ['audacieux', 'audacieuse'],
        ['serein', 'sereine'],
        ['taquin', 'taquine'],
        ['inventif', 'inventive'],
        ['gourmand', 'gourmande'],
        ['intrépide', 'intrépide'],
        ['rieur', 'rieuse'],
        ['astucieux', 'astucieuse'],
        ['flâneur', 'flâneuse'],
        ['lumineux', 'lumineuse'],
        ['bavard', 'bavarde'],
        ['poétique', 'poétique'],
    ];

    public static function isValid(?string $id): bool
    {
        return $id !== null && preg_match('/^[0-9a-f]{32}$/', $id) === 1;
    }

    public static function generate(): string
    {
        return bin2hex(random_bytes(16));
    }

    public static function label(string $id): string
    {
        $hash = hash('xxh3', $id);
        $animals = [...self::FEMININE_ANIMALS, ...self::MASCULINE_ANIMALS];
        $animal = $animals[hexdec(substr($hash, 0, 8)) % \count($animals)];
        $adjective = self::ADJECTIVES[hexdec(substr($hash, 8, 8)) % \count(self::ADJECTIVES)];

        return \sprintf('%s %s', $animal, $adjective[\in_array($animal, self::FEMININE_ANIMALS, true) ? 1 : 0]);
    }

    public static function cookie(string $id, bool $secure): Cookie
    {
        return Cookie::create(self::COOKIE, $id, new \DateTimeImmutable('+1 year'), '/', null, $secure, true, false, Cookie::SAMESITE_LAX);
    }
}

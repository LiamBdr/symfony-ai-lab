<?php

namespace App\Tests\Support;

final class Payload
{
    /**
     * @param array<array-key, mixed> $data
     */
    public static function get(array $data, string $path): mixed
    {
        $value = $data;
        foreach (explode('.', $path) as $key) {
            if (!\is_array($value) || !\array_key_exists($key, $value)) {
                return null;
            }

            $value = $value[$key];
        }

        return $value;
    }
}

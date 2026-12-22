<?php

namespace Ferga\ZainCash\Support;

/**
 * Reads and writes values at the dotted paths listed in config('zaincash.fields').
 */
final class Fields
{
    /**
     * The value at the first of $paths that is present.
     *
     * @param  array<array-key, mixed>  $data
     * @param  string|list<string>  $paths
     */
    public static function first(array $data, string|array $paths): mixed
    {
        foreach ((array) $paths as $path) {
            $value = data_get($data, $path);

            if ($value !== null && $value !== '') {
                return $value;
            }
        }

        return null;
    }

    public static function string(array $data, string|array $paths): ?string
    {
        $value = self::first($data, $paths);

        return is_scalar($value) ? (string) $value : null;
    }

    /**
     * Builds a request body: each value goes to the path its key maps to.
     * Null values and keys with no mapping are left out.
     *
     * @param  array<string, string>  $map
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    public static function build(array $map, array $values): array
    {
        $body = [];

        foreach ($map as $key => $path) {
            if (($values[$key] ?? null) !== null && is_string($path) && $path !== '') {
                data_set($body, $path, $values[$key]);
            }
        }

        return $body;
    }
}

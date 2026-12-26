<?php

declare(strict_types=1);

namespace Wwwision\DCBEventStoreHttpServer\Internal;

use JsonException;
use stdClass;

/**
 * Strict access to the members of a JSON object: Unknown members and those of a wrong type are rejected, and NULL is not the same as a missing member
 *
 * @internal
 */
final class JsonObject
{
    /**
     * @param array<mixed> $members
     */
    private function __construct(
        private readonly array $members,
        private readonly string $path,
    ) {}

    /**
     * @param list<string> $allowedMembers
     * @throws Problem
     */
    public static function fromJson(string $json, array $allowedMembers): self
    {
        try {
            $value = json_decode($json, false, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw Problem::invalidRequest("The request body is not valid JSON: {$e->getMessage()}");
        }
        return self::create($value, $allowedMembers, '');
    }

    /**
     * @param list<string> $allowedMembers
     */
    private static function create(mixed $value, array $allowedMembers, string $path): self
    {
        if (!$value instanceof stdClass) {
            throw Problem::invalidRequest(($path === '' ? 'The request body' : $path) . ' must be an object');
        }
        $object = new self((array) $value, $path);
        foreach (array_keys($object->members) as $name) {
            if (!in_array((string) $name, $allowedMembers, true)) {
                throw Problem::invalidRequest("Unknown member {$object->pathOf((string) $name)}");
            }
        }
        return $object;
    }

    public function has(string $name): bool
    {
        return array_key_exists($name, $this->members);
    }

    public function string(string $name): string
    {
        $value = $this->get($name);
        return is_string($value) ? $value : throw $this->invalid($name, 'a string');
    }

    public function bool(string $name): bool
    {
        $value = $this->get($name);
        return is_bool($value) ? $value : throw $this->invalid($name, 'a boolean');
    }

    public function positiveInteger(string $name): int
    {
        $value = $this->get($name);
        // in JSON 1.0 is an integer, too, and PHP decodes integers beyond PHP_INT_MAX as float
        if (is_float($value) && floor($value) === $value) {
            $value = $value >= PHP_INT_MAX ? PHP_INT_MAX : (int) $value;
        }
        return is_int($value) && $value > 0 ? $value : throw $this->invalid($name, 'a positive integer');
    }

    /**
     * @return list<string>
     */
    public function strings(string $name): array
    {
        $value = $this->get($name);
        if (!is_array($value)) {
            throw $this->invalid($name, 'a list of strings');
        }
        $strings = [];
        foreach ($value as $string) {
            $strings[] = is_string($string) ? $string : throw $this->invalid($name, 'a list of strings');
        }
        return $strings;
    }

    /**
     * @return non-empty-list<string>
     */
    public function nonEmptyStrings(string $name): array
    {
        $strings = $this->strings($name);
        return $strings !== [] ? $strings : throw $this->invalid($name, 'a list with at least one string');
    }

    /**
     * @return array<string>
     */
    public function stringMap(string $name): array
    {
        $value = $this->get($name);
        if (!$value instanceof stdClass) {
            throw $this->invalid($name, 'an object');
        }
        $map = [];
        foreach ((array) $value as $key => $string) {
            $map[$key] = is_string($string) ? $string : throw $this->invalid($name, 'an object whose values are strings');
        }
        return $map;
    }

    /**
     * @param list<string> $allowedMembers
     */
    public function object(string $name, array $allowedMembers): self
    {
        return self::create($this->get($name), $allowedMembers, $this->pathOf($name));
    }

    /**
     * @param list<string> $allowedMembers
     * @return non-empty-list<self>
     */
    public function objects(string $name, array $allowedMembers): array
    {
        $value = $this->get($name);
        if (!is_array($value) || $value === []) {
            throw $this->invalid($name, 'a list with at least one object');
        }
        $objects = [];
        foreach (array_values($value) as $index => $item) {
            $objects[] = self::create($item, $allowedMembers, "{$this->pathOf($name)}[$index]");
        }
        return $objects;
    }

    public function problem(string $reason): Problem
    {
        return Problem::invalidRequest(($this->path === '' ? '' : "$this->path: ") . $reason);
    }

    private function get(string $name): mixed
    {
        return $this->has($name) ? $this->members[$name] : throw Problem::invalidRequest("Missing member {$this->pathOf($name)}");
    }

    private function invalid(string $name, string $expected): Problem
    {
        return Problem::invalidRequest("{$this->pathOf($name)} must be $expected");
    }

    private function pathOf(string $name): string
    {
        return $this->path === '' ? $name : "$this->path.$name";
    }
}

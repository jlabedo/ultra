<?php

declare(strict_types=1);

namespace Ultra\PersonalData_Postgres;

/** Equality on one top-level field in a category. */
final readonly class TextIndex
{
    /** @internal */
    public string $expression;
    /** @internal */
    public string $parameter;

    public function __construct(string $category, string $field, bool $ignoreCase = false)
    {
        foreach ([$category, $field] as $name) {
            if (1 !== preg_match('/^[a-zA-Z][a-zA-Z0-9_.-]*$/D', $name)) {
                throw new \InvalidArgumentException('Invalid personal data index category or field.');
            }
        }

        $text = "payload::json ->> '{$field}'";
        $value = $ignoreCase ? "lower({$text})" : $text;
        // A full expression index gives ANALYZE statistics for the join and skips JSON extraction in other categories.
        $this->expression = "(CASE WHEN category = '{$category}' THEN {$value} END)";
        $this->parameter = $ignoreCase ? 'lower(?)' : '?';
    }
}

<?php

declare(strict_types=1);

namespace App\Import;

use App\Service\ValidationException;

/**
 * Converts a deliberately small Markdown-style recipe format into canonical data.
 * Section markers are structural; arbitrary prose extraction remains out of scope.
 */
final class PlainTextRecipe
{
    public const MAX_BYTES = 1048576;

    private IngredientLineParser $ingredientLines;

    public function __construct(?IngredientLineParser $ingredientLines = null)
    {
        $this->ingredientLines = $ingredientLines ?? new IngredientLineParser();
    }

    public function convert(string $document): array
    {
        if (strlen($document) > self::MAX_BYTES) {
            throw new ValidationException(['recipe_text' => 'The recipe text must be no larger than 1 MiB.']);
        }
        $document = (string) preg_replace('/^\xEF\xBB\xBF/', '', str_replace(["\r\n", "\r"], "\n", $document));
        $lines = explode("\n", $document);
        $cursor = 0;
        while (isset($lines[$cursor]) && trim($lines[$cursor]) === '') {
            ++$cursor;
        }
        if (!isset($lines[$cursor]) || !preg_match('/^#\s+(.+)$/u', trim($lines[$cursor]), $title)) {
            throw new ValidationException(['recipe_text' => 'Start with a recipe title such as “# Lemon pasta”.']);
        }

        $recipe = [
            'format' => 'mealplanner.recipe',
            'version' => 1,
            'name' => trim($title[1]),
        ];
        $metadata = [];
        $ingredients = [];
        $instructions = [];
        $warnings = ['Plain text was converted automatically. Check every ingredient quantity, name, and preparation before importing.'];
        $section = 'metadata';

        for (++$cursor; $cursor < count($lines); ++$cursor) {
            $line = trim($lines[$cursor]);
            if ($line === '') {
                continue;
            }
            if (preg_match('/^##\s+(Ingredients|Instructions)\s*$/i', $line, $heading)) {
                $next = strtolower($heading[1]);
                if ($next === 'ingredients' && $section !== 'metadata') {
                    throw new ValidationException(['recipe_text' => 'Use one “## Ingredients” section before “## Instructions”.']);
                }
                if ($next === 'instructions' && $section !== 'ingredients') {
                    throw new ValidationException(['recipe_text' => 'Place “## Instructions” after the ingredients section.']);
                }
                $section = $next;
                continue;
            }
            if (str_starts_with($line, '#')) {
                throw new ValidationException(['recipe_text' => "Unsupported heading on line " . ($cursor + 1) . '. Use only # Title, ## Ingredients, and ## Instructions.']);
            }

            if ($section === 'metadata') {
                if (!preg_match('/^([^:]+):\s*(.+)$/u', $line, $field)) {
                    throw new ValidationException(['recipe_text' => 'Metadata on line ' . ($cursor + 1) . ' must use “Label: value”.']);
                }
                $key = strtolower(trim($field[1]));
                if (!in_array($key, ['servings', 'prep time', 'cook time', 'freezable', 'tags', 'source'], true)) {
                    throw new ValidationException(['recipe_text' => 'Unknown metadata “' . trim($field[1]) . '” on line ' . ($cursor + 1) . '.']);
                }
                if (isset($metadata[$key])) {
                    throw new ValidationException(['recipe_text' => 'Metadata “' . trim($field[1]) . '” is repeated.']);
                }
                $metadata[$key] = trim($field[2]);
                continue;
            }

            if ($section === 'ingredients') {
                if (!preg_match('/^[-*]\s+(.+)$/u', $line, $item)) {
                    throw new ValidationException(['recipe_text' => 'Ingredient line ' . ($cursor + 1) . ' must start with “- ” or “* ”.']);
                }
                $original = trim($item[1]);
                $optional = (bool) preg_match('/\s+\(optional\)\s*$/i', $original);
                $parsedText = $optional ? trim((string) preg_replace('/\s+\(optional\)\s*$/i', '', $original)) : $original;
                if ($parsedText === '') {
                    throw new ValidationException(['recipe_text' => 'Ingredient line ' . ($cursor + 1) . ' is empty.']);
                }
                $row = $this->ingredientLines->parse($parsedText);
                $row['original_text'] = $original;
                if ($optional) {
                    $row['optional'] = true;
                }
                if (!isset($row['quantity']) && preg_match('/^(?:\d|[½¼¾⅓⅔])/u', $parsedText)) {
                    $warnings[] = 'An ingredient beginning “' . substr($original, 0, 60) . '” has an ambiguous quantity and was left as text.';
                }
                $ingredients[] = $row;
                continue;
            }

            if (!preg_match('/^(?:\d+[.)]|[-*])\s+(.+)$/u', $line, $step)) {
                throw new ValidationException(['recipe_text' => 'Instruction line ' . ($cursor + 1) . ' must start with a number, “- ”, or “* ”.']);
            }
            $instructions[] = trim($step[1]);
        }

        if ($section === 'metadata') {
            throw new ValidationException(['recipe_text' => 'Add an “## Ingredients” section.']);
        }
        if ($section === 'ingredients') {
            throw new ValidationException(['recipe_text' => 'Add an “## Instructions” section after the ingredients.']);
        }
        if ($ingredients === []) {
            throw new ValidationException(['recipe_text' => 'Add at least one bulleted ingredient.']);
        }
        if ($instructions === []) {
            throw new ValidationException(['recipe_text' => 'Add at least one numbered or bulleted instruction.']);
        }
        if (!isset($metadata['servings']) || !preg_match('/^\d+$/', $metadata['servings']) || (int) $metadata['servings'] < 1) {
            throw new ValidationException(['recipe_text' => 'Add a positive whole number such as “Servings: 4”.']);
        }

        $recipe['servings'] = (int) $metadata['servings'];
        foreach (['prep time' => 'prep_time_minutes', 'cook time' => 'cook_time_minutes'] as $from => $to) {
            if (!isset($metadata[$from])) {
                continue;
            }
            if (!preg_match('/^(\d+)\s*(?:minutes?|mins?)?$/i', $metadata[$from], $minutes)) {
                throw new ValidationException(['recipe_text' => ucfirst($from) . ' must be a whole number of minutes.']);
            }
            $recipe[$to] = (int) $minutes[1];
        }
        if (isset($metadata['freezable'])) {
            $recipe['freezable'] = match (strtolower($metadata['freezable'])) {
                'yes', 'true' => true,
                'no', 'false' => false,
                default => throw new ValidationException(['recipe_text' => 'Freezable must be yes or no.']),
            };
        }
        if (isset($metadata['tags'])) {
            $recipe['tags'] = array_values(array_filter(array_map(trim(...), explode(',', $metadata['tags'])), static fn (string $tag): bool => $tag !== ''));
        }
        if (isset($metadata['source'])) {
            $recipe['source'] = ['url' => $metadata['source']];
        }
        $recipe['ingredients'] = $ingredients;
        $recipe['instructions'] = $instructions;

        return ['recipe' => $recipe, 'warnings' => $warnings];
    }
}

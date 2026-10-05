<?php

declare(strict_types=1);

namespace App\Import;

use App\Service\ValidationException;
use App\Support\HttpUrl;
use stdClass;

/** A deliberately conservative JSON-LD adapter. It never fetches URLs or remote contexts. */
final class SchemaOrgRecipe
{
    private IngredientLineParser $ingredientLines;

    public function __construct(?IngredientLineParser $ingredientLines = null)
    {
        $this->ingredientLines = $ingredientLines ?? new IngredientLineParser();
    }

    public function convert(mixed $document, ?int $servingsOverride = null): array
    {
        $candidates = [];
        $this->findRecipes($document, $candidates);
        if (count($candidates) !== 1) {
            throw new ValidationException(['document' => count($candidates) === 0
                ? 'No Schema.org Recipe found. Paste a Recipe object, array, or @graph as JSON.'
                : 'Multiple recipes found. Paste the single Recipe object you want to import.']);
        }
        $source = $candidates[0];
        $warnings = ['Ingredient quantities and names are suggestions. Check every row against its original text.'];
        $servings = $servingsOverride ?? $this->servings($source->recipeYield ?? null);
        if ($servings === null) {
            throw new ValidationException(['servings' => 'Recipe yield is missing or ambiguous. Enter a servings override before previewing.']);
        }
        if ($servingsOverride !== null) {
            $warnings[] = 'Servings use your override rather than the source recipe yield.';
        }
        $ingredients = $source->recipeIngredient ?? null;
        if (is_string($ingredients)) {
            $ingredients = [$ingredients];
        }
        if (!is_array($ingredients) || $ingredients === []) {
            throw new ValidationException(['ingredients' => 'Schema.org recipeIngredient must contain ingredient text.']);
        }
        $rows = [];
        foreach ($ingredients as $ingredient) {
            if (!is_string($ingredient) || trim($ingredient) === '') {
                throw new ValidationException(['ingredients' => 'Each recipeIngredient must be non-empty text. Convert structured ingredient objects to canonical JSON first.']);
            }
            $rows[] = $this->ingredientLines->parse($ingredient);
        }
        $instructions = $this->instructions($source->recipeInstructions ?? null);
        $tags = [];
        foreach (['recipeCategory', 'recipeCuisine', 'keywords'] as $field) {
            foreach (isset($source->$field) ? (is_array($source->$field) ? $source->$field : [$source->$field]) : [] as $value) {
                if (!is_string($value)) {
                    $warnings[] = "$field contains non-text values which were not converted to tags.";
                    continue;
                }
                foreach (explode(',', $this->plain($value)) as $tag) {
                    if (trim($tag) !== '') {
                        $tags[] = trim($tag);
                    }
                }
            }
        }
        $recipe = [
            'format' => 'mealplanner.recipe', 'version' => 1,
            'name' => is_string($source->name ?? null) ? $this->plain($source->name) : '',
            'servings' => $servings,
            'ingredients' => $rows, 'instructions' => $instructions,
            'tags' => array_values(array_unique($tags)),
        ];
        foreach (['prepTime' => 'prep_time_minutes', 'cookTime' => 'cook_time_minutes'] as $from => $to) {
            if (isset($source->$from)) {
                $recipe[$to] = $this->minutes($source->$from);
                if ($recipe[$to] === null) {
                    $warnings[] = "$from could not be interpreted as an ISO 8601 duration; its value is left unknown.";
                }
            }
        }
        $url = $this->sourceUrl($source);
        if ($url !== null) {
            $recipe['source'] = ['url' => $url];
        } else {
            $warnings[] = 'No absolute HTTP source URL was found. You can add one in the canonical document below.';
        }
        return ['recipe' => $recipe, 'warnings' => $warnings];
    }

    /** @return list<stdClass> */
    public function candidates(mixed $document): array
    {
        $recipes = [];
        $this->findRecipes($document, $recipes);
        return $recipes;
    }

    public function sourceUrl(stdClass $source): ?string
    {
        foreach ([$source->url ?? null, $source->mainEntityOfPage ?? null, $source->{'@id'} ?? null] as $url) {
            if ($url instanceof stdClass) {
                $url = $url->{'@id'} ?? $url->url ?? null;
            }
            if (($normalized = HttpUrl::normalize($url)) !== null) {
                return $normalized;
            }
        }
        return null;
    }

    private function findRecipes(mixed $node, array &$recipes): void
    {
        if (is_array($node)) {
            foreach ($node as $child) {
                $this->findRecipes($child, $recipes);
            }
        } elseif ($node instanceof stdClass) {
            $types = $node->{'@type'} ?? [];
            foreach (is_array($types) ? $types : [$types] as $type) {
                if (in_array($type, ['Recipe', 'https://schema.org/Recipe', 'http://schema.org/Recipe'], true)) {
                    $recipes[] = $node;
                    return;
                }
            }
            foreach (['@graph', 'mainEntity', 'itemListElement', 'item'] as $field) {
                if (isset($node->$field)) {
                    $this->findRecipes($node->$field, $recipes);
                }
            }
        }
    }

    private function servings(mixed $value): ?int
    {
        if (is_array($value)) {
            $numbers = array_map($this->servings(...), $value);
            return $numbers !== [] && !in_array(null, $numbers, true) && count(array_unique($numbers)) === 1 ? $numbers[0] : null;
        }
        if (is_int($value)) {
            return $value > 0 ? $value : null;
        }
        if (is_string($value) && preg_match('/^\s*(\d+)\s*(?:servings?|people|persons?)?\s*$/i', $value, $matches)) {
            return (int) $matches[1] > 0 ? (int) $matches[1] : null;
        }
        return null;
    }

    private function minutes(mixed $value): ?int
    {
        if (!is_string($value) || !preg_match('/^P(?:(\d+)D)?(?:T(?:(\d+)H)?(?:(\d+)M)?(?:(\d+(?:\.\d+)?)S)?)?$/', $value, $parts) || !preg_match('/\d/', $value)) {
            return null;
        }
        $minutes = (float) ($parts[1] ?? 0) * 1440 + (float) ($parts[2] ?? 0) * 60 + (float) ($parts[3] ?? 0) + (float) ($parts[4] ?? 0) / 60;
        return $minutes <= 1000000 ? (int) ceil($minutes) : null;
    }

    private function instructions(mixed $value): array
    {
        if (is_string($value) && trim($value) !== '') {
            return [$this->plain($value)];
        }
        if (is_array($value) && $value !== []) {
            $steps = [];
            foreach ($value as $step) {
                array_push($steps, ...$this->instructions($step));
            }
            return $steps;
        }
        if ($value instanceof stdClass) {
            if (isset($value->itemListElement)) {
                $steps = $this->instructions($value->itemListElement);
                if (is_string($value->name ?? null) && trim($value->name) !== '') {
                    array_unshift($steps, $this->plain($value->name));
                }
                return $steps;
            }
            if (is_string($value->text ?? null)) {
                return $this->instructions($value->text);
            }
        }
        throw new ValidationException(['instructions' => 'Recipe instructions must be text, HowToStep objects with text, or HowToSection objects with steps. No steps were silently discarded.']);
    }

    private function plain(string $text): string
    {
        $text = preg_replace('~<(?:br\s*/?|/p|/li)>~i', "\n", $text);
        return trim(html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }
}

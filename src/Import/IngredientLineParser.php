<?php

declare(strict_types=1);

namespace App\Import;

final class IngredientLineParser
{
    public function parse(string $original): array
    {
        $text = $this->plain($original);
        $parsed = strtr($text, ['½' => ' 1/2', '¼' => ' 1/4', '¾' => ' 3/4', '⅓' => ' 1/3', '⅔' => ' 2/3']);
        $parsed = preg_replace('/^(\d+(?:\.\d+)?)(kg|g|ml|l)\b/i', '$1 $2', $parsed);
        $row = ['name' => $text, 'original_text' => $original];
        if (preg_match('/^\s*(\d+\s+\d+\/\d+|\d+\/\d+|\d+(?:\.\d+)?)\s+(.+)$/u', $parsed, $parts)) {
            $amount = $parts[1];
            $quantity = (float) $amount;
            if (str_contains($amount, '/')) {
                preg_match('/^(?:(\d+)\s+)?(\d+)\/(\d+)$/', $amount, $fraction);
                $quantity = (int) $fraction[3] === 0 ? 0 : (int) ($fraction[1] ?? 0) + (int) $fraction[2] / (int) $fraction[3];
            }
            $rest = trim($parts[2]);
            // Ranges, alternatives and multiplication are intentionally left for human interpretation.
            if (is_finite($quantity) && $quantity > 0 && $quantity <= 1000000000 && !preg_match('/^(?:[-–—]|to\b|or\b|x\b|×|\d)/iu', $rest)) {
                $row['quantity'] = $quantity;
                if (preg_match('/^(g|grams?|kg|kilograms?|ml|millilit(?:er|re)s?|l|lit(?:er|re)s?|cups?|tsp|tbsp|teaspoons?|tablespoons?|bunch(?:es)?|cloves?|packets?|tins?|cans?|handfuls?|items?)\s+(.+)$/iu', $rest, $unit)) {
                    $row['unit'] = strtolower($unit[1]);
                    $rest = $unit[2];
                }
                $pieces = explode(',', $rest, 2);
                $row['name'] = trim($pieces[0]);
                if (isset($pieces[1])) {
                    $row['preparation'] = trim($pieces[1]);
                }
            }
        }
        return $row;
    }

    private function plain(string $text): string
    {
        $text = preg_replace('~<(?:br\s*/?|/p|/li)>~i', "\n", $text);
        return trim(html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }
}

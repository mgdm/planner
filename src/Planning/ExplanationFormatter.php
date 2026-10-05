<?php

declare(strict_types=1);

namespace App\Planning;

final class ExplanationFormatter
{
    /** @param list<ScoredRecipe> $ranking */
    public function format(ScoredRecipe $winner, array $ranking): string
    {
        $lines = ['Total: ' . $winner->total];
        foreach ($winner->reasons as $reason) {
            $lines[] = sprintf('%+d %s', $reason->points, $reason->description);
        }
        $lines[] = 'Other candidates (top 3):';
        foreach (array_slice($ranking, 1, 3) as $alternative) {
            $lines[] = $alternative->recipe['name'] . ': ' . $alternative->total;
        }
        return implode("\n", $lines);
    }
}

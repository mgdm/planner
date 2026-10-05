<?php

declare(strict_types=1);

namespace App\Service;

use App\Repository\PlannerSettingsRepository;

final class PlannerSettingsService
{
    public function __construct(private PlannerSettingsRepository $settings) {}

    public function get(): array
    {
        return $this->settings->get();
    }

    public function defaultPeople(): int
    {
        return (int) $this->get()['default_people'];
    }

    public function save(array $input): void
    {
        $current = $this->get();
        $minimum = Input::integer($input['preferred_freezer_meals_min'] ?? $current['preferred_freezer_meals_min'], 'minimum freezer meals', 0);
        $maximum = Input::integer($input['preferred_freezer_meals_max'] ?? $current['preferred_freezer_meals_max'], 'maximum freezer meals', 0);
        if ($minimum > 21 || $maximum > 21 || $minimum > $maximum) {
            throw new ValidationException(['freezer_meals' => 'Choose a freezer-meal range from 0 to 21 with the minimum no greater than the maximum.']);
        }
        $batchMinimum = Input::integer($input['preferred_batch_cooks_min'] ?? $current['preferred_batch_cooks_min'], 'minimum batch cooks', 0);
        $batchMaximum = Input::integer($input['preferred_batch_cooks_max'] ?? $current['preferred_batch_cooks_max'], 'maximum batch cooks', 0);
        if ($batchMinimum > 21 || $batchMaximum > 21 || $batchMinimum > $batchMaximum) {
            throw new ValidationException(['batch_cooks' => 'Choose a batch-cooking range from 0 to 21 with the minimum no greater than the maximum.']);
        }
        $maximumCooking = Input::integer($input['max_cooking_nights'] ?? $current['max_cooking_nights'], 'maximum cooking nights', 0, true);
        if ($maximumCooking !== null && $maximumCooking > 7) {
            throw new ValidationException(['max_cooking_nights' => 'Maximum cooking nights must be between 0 and 7, or left blank.']);
        }
        $batchDay = Input::integer($input['preferred_batch_day'] ?? $current['preferred_batch_day'], 'preferred batch day', 1, true);
        if ($batchDay !== null && $batchDay > 7) {
            throw new ValidationException(['preferred_batch_day' => 'Choose a valid preferred batch-cooking day.']);
        }
        $weights = [];
        foreach (['distinct_ingredient_weight' => 'distinct ingredient weight', 'ingredient_reuse_weight' => 'ingredient reuse weight', 'package_surplus_weight' => 'package surplus weight'] as $field => $label) {
            $weights[$field] = Input::integer($input[$field] ?? $current[$field], $label, 0);
            if ($weights[$field] > 20) {
                throw new ValidationException([$field => ucfirst($label) . ' must be between 0 and 20.']);
            }
        }
        $this->settings->save([
            'default_people' => Input::integer($input['default_people'] ?? $current['default_people'], 'default people', 1),
            'max_cooking_nights' => $maximumCooking,
            'preferred_freezer_meals_min' => $minimum,
            'preferred_freezer_meals_max' => $maximum,
            'preferred_batch_cooks_min' => $batchMinimum,
            'preferred_batch_cooks_max' => $batchMaximum,
            'preferred_batch_day' => $batchDay,
        ] + $weights);
    }
}

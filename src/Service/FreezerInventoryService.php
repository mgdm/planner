<?php

declare(strict_types=1);

namespace App\Service;

use App\Database\Transaction;
use App\Repository\FreezerBatchRepository;
use App\Repository\RecipeRepository;
use App\Support\Calendar;
use PDO;
use PDOException;

final class FreezerInventoryService
{
    public function __construct(private PDO $pdo, private FreezerBatchRepository $batches, private RecipeRepository $recipes, private Calendar $calendar) {}

    public function all(): array { return $this->batches->all(); }
    public function usable(): array { return $this->batches->usable(); }

    public function get(int $id): array
    {
        return $this->batches->find($id) ?? throw new NotFoundException('Freezer batch not found.');
    }

    public function new(array $input): array
    {
        return ['recipe_id' => $input['recipe_id'] ?? '', 'portions_available' => '', 'frozen_on' => $this->calendar->today(), 'notes' => ''];
    }

    public function save(array $input, ?int $id = null): int
    {
        $current = $id === null ? null : $this->get($id);
        $recipeId = Input::integer($input['recipe_id'] ?? null, 'recipe', 1);
        $recipe = $this->recipes->find($recipeId);
        if ($recipe === null) {
            throw new ValidationException(['recipe' => 'Choose an existing recipe.']);
        }
        if (!$recipe['freezable']) {
            throw new ValidationException(['recipe' => 'Mark the recipe as suitable for freezing before adding a batch.']);
        }
        if ($current !== null && (int) $current['recipe_id'] !== $recipeId) {
            throw new ValidationException(['recipe' => 'A freezer batch cannot be reassigned to another recipe. Create a separate batch instead.']);
        }
        $portions = Input::integer($input['portions_available'] ?? null, 'portions', $id === null ? 1 : 0);
        if ($current !== null && $portions < (int) $current['portions_reserved']) {
            throw new ValidationException(['portions' => 'Available portions cannot be lower than the portions reserved by planned meals.']);
        }
        $frozenOn = Input::text($input['frozen_on'] ?? '', 'frozen date');
        $this->calendar->date($frozenOn);
        if ($frozenOn > $this->calendar->today()) {
            throw new ValidationException(['frozen_on' => 'The frozen date cannot be in the future.']);
        }
        return Transaction::run($this->pdo, fn (): int => $this->batches->save([
            'recipe_id' => $recipeId, 'portions_available' => $portions,
            'frozen_on' => $frozenOn, 'notes' => Input::text($input['notes'] ?? '', 'notes'),
        ], $id));
    }

    public function createForRecipe(int $recipeId, int $portions, string $frozenOn, string $notes = ''): int
    {
        return $this->save(['recipe_id' => $recipeId, 'portions_available' => $portions, 'frozen_on' => $frozenOn, 'notes' => $notes]);
    }

    public function reserve(int $batchId, int $portions): array
    {
        $batch = $this->get($batchId);
        if (!$this->batches->reserve($batchId, $portions)) {
            throw new ValidationException(['freezer_portions' => 'That freezer batch does not have enough unreserved portions.']);
        }
        return $batch;
    }

    public function releaseEntry(array $entry): void
    {
        if ($entry['freezer_batch_id'] !== null && $entry['status'] === 'planned'
            && !$this->batches->release((int) $entry['freezer_batch_id'], (int) $entry['freezer_portions'])) {
            throw new ValidationException(['freezer' => 'The freezer reservation could not be released.']);
        }
    }

    public function consumeEntry(array $entry): void
    {
        if ($entry['freezer_batch_id'] !== null
            && !$this->batches->consume((int) $entry['freezer_batch_id'], (int) $entry['freezer_portions'])) {
            throw new ValidationException(['freezer' => 'The reserved freezer portions could not be consumed.']);
        }
    }

    public function delete(int $id): void
    {
        $this->get($id);
        try {
            if (!$this->batches->delete($id)) {
                throw new ValidationException(['freezer' => 'Release this batch’s planned portions before deleting it.']);
            }
        } catch (PDOException $error) {
            if (($error->errorInfo[1] ?? null) !== 19) {
                throw $error;
            }
            throw new ValidationException(['freezer' => 'This batch is referenced by meal history and cannot be deleted.']);
        }
    }
}

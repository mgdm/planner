<?php

declare(strict_types=1);

namespace App\Service;

use App\Database\Transaction;
use App\Repository\IngredientRepository;
use App\Repository\ShoppingListRepository;
use App\Support\UnitNormalizer;
use PDO;

final class SavedShoppingListService
{
    private const STATES = ['needed', 'already_have', 'bought'];

    public function __construct(private PDO $pdo, private ShoppingListRepository $lists, private ShoppingListService $generator, private IngredientRepository $ingredients, private UnitNormalizer $units, private PurchaseOptionService $purchaseOptions) {}

    public function all(): array
    {
        return $this->lists->all();
    }

    public function get(int $id): array
    {
        $list = $this->lists->find($id) ?? throw new NotFoundException('Shopping list not found.');
        foreach ($list['items'] as &$item) {
            $item['display_quantity'] = $item['quantity'] === null ? null : $this->units->format((float) $item['quantity']);
            foreach ($item['sources'] as &$source) {
                $source['display_quantity'] = $source['required_quantity'] === null ? null : $this->units->format((float) $source['required_quantity']);
            }
            unset($source);
            $item['purchase_suggestions'] = $this->purchaseOptions->suggestions($item);
        }
        unset($item);
        return $list;
    }

    public function create(array $input): int
    {
        $generated = $this->generator->generate($input);
        $title = Input::text($input['title'] ?? '', 'title');
        if ($title === '') {
            $title = 'Shopping list ' . $generated['start'] . ' to ' . $generated['end'];
        }
        return Transaction::run($this->pdo, function () use ($title, $generated): int {
            $id = $this->lists->create([
                'title' => $title,
                'starts_on' => $generated['start'],
                'ends_on' => $generated['end'],
                'include_optional' => (int) $generated['include_optional'],
            ]);
            $this->reconcile($id, $generated);
            return $id;
        });
    }

    public function addManual(int $listId, array $input): int
    {
        $this->get($listId);
        $item = $this->validatedItem($input, true);
        return Transaction::run($this->pdo, function () use ($listId, $item): int {
            $id = $this->lists->saveItem($listId, $item + ['aggregation_key' => null, 'manual' => 1, 'position' => 100000]);
            $this->lists->touch($listId);
            return $id;
        });
    }

    public function updateItem(int $listId, int $itemId, array $input): void
    {
        $existing = $this->lists->findItem($listId, $itemId) ?? throw new NotFoundException('Shopping-list item not found.');
        $data = $this->validatedItem($input, (bool) $existing['manual']);
        Transaction::run($this->pdo, function () use ($listId, $itemId, $existing, $data): void {
            $this->lists->saveItem($listId, array_replace($existing, $data), $itemId);
            $this->lists->touch($listId);
        });
    }

    public function setState(int $listId, int $itemId, mixed $state): void
    {
        $item = $this->lists->findItem($listId, $itemId) ?? throw new NotFoundException('Shopping-list item not found.');
        $state = Input::text($state, 'state');
        if (!in_array($state, self::STATES, true)) {
            throw new ValidationException(['state' => 'Choose needed, already have, or bought.']);
        }
        Transaction::run($this->pdo, function () use ($listId, $itemId, $item, $state): void {
            $this->lists->saveItem($listId, array_replace($item, ['state' => $state]), $itemId);
            $this->lists->touch($listId);
        });
    }

    public function deleteItem(int $listId, int $itemId): void
    {
        $this->get($listId);
        if (!$this->lists->deleteItem($listId, $itemId)) {
            throw new NotFoundException('Shopping-list item not found.');
        }
        $this->lists->touch($listId);
    }

    public function delete(int $id): void
    {
        if (!$this->lists->delete($id)) {
            throw new NotFoundException('Shopping list not found.');
        }
    }

    public function refreshPreview(int $id): array
    {
        $list = $this->get($id);
        $generated = $this->generator->generate(['start' => $list['starts_on'], 'end' => $list['ends_on'], 'include_optional' => $list['include_optional']]);
        $fresh = $this->indexedGenerated($generated);
        $current = [];
        foreach ($list['items'] as $item) {
            if (!$item['manual']) {
                $current[$item['aggregation_key']] = $item;
            }
        }
        $added = array_values(array_diff_key($fresh, $current));
        $removed = array_values(array_diff_key($current, $fresh));
        $changed = [];
        foreach (array_intersect_key($fresh, $current) as $key => $item) {
            if ($this->changed($current[$key], $item)) {
                $changed[] = ['before' => $current[$key], 'after' => $item];
            }
        }
        return $list + ['refresh' => ['added' => $added, 'removed' => $removed, 'changed' => $changed]];
    }

    public function refresh(int $id): void
    {
        $list = $this->get($id);
        $generated = $this->generator->generate(['start' => $list['starts_on'], 'end' => $list['ends_on'], 'include_optional' => $list['include_optional']]);
        Transaction::run($this->pdo, function () use ($id, $generated): void {
            $this->reconcile($id, $generated);
            $this->lists->touch($id);
        });
    }

    private function reconcile(int $listId, array $generated): void
    {
        $existing = $this->lists->find($listId);
        $byKey = [];
        foreach ($existing['items'] ?? [] as $item) {
            if (!$item['manual']) {
                $byKey[$item['aggregation_key']] = $item;
            }
        }
        $keys = [];
        $position = 0;
        foreach ($this->indexedGenerated($generated) as $key => $item) {
            $keys[] = $key;
            $current = $byKey[$key] ?? null;
            $id = $this->lists->saveItem($listId, [
                'ingredient_id' => $item['ingredient_id'], 'aggregation_key' => $key,
                'name' => $item['name'], 'category' => $item['category'],
                'quantity' => $item['quantity'], 'unit' => $item['unit'],
                'state' => $current['state'] ?? 'needed', 'manual' => 0,
                'position' => $position++, 'notes' => $current['notes'] ?? '',
            ], $current === null ? null : (int) $current['id']);
            $this->lists->replaceSources($id, $item['sources']);
        }
        $this->lists->deleteGeneratedExcept($listId, $keys);
    }

    private function indexedGenerated(array $generated): array
    {
        $items = [];
        foreach ($generated['groups'] as $group) {
            foreach ($group as $item) {
                $items[$item['aggregation_key']] = $item;
            }
        }
        return $items;
    }

    private function changed(array $current, array $fresh): bool
    {
        return $current['name'] !== $fresh['name']
            || $current['category'] !== $fresh['category']
            || ($current['unit'] ?? null) !== ($fresh['unit'] ?? null)
            || ($current['quantity'] === null) !== ($fresh['quantity'] === null)
            || ($current['quantity'] !== null && abs((float) $current['quantity'] - (float) $fresh['quantity']) > 0.000001);
    }

    private function validatedItem(array $input, bool $manual): array
    {
        $ingredientId = Input::integer($input['ingredient_id'] ?? null, 'ingredient', 1, true);
        if ($ingredientId !== null && $this->ingredients->find($ingredientId) === null) {
            throw new ValidationException(['ingredient' => 'Choose an existing ingredient.']);
        }
        $name = Input::text($input['name'] ?? '', 'name');
        if ($name === '') {
            throw new ValidationException(['name' => 'Item name is required.']);
        }
        $state = Input::text($input['state'] ?? 'needed', 'state');
        if (!in_array($state, self::STATES, true)) {
            throw new ValidationException(['state' => 'Choose needed, already have, or bought.']);
        }
        $unit = strtolower(Input::text($input['unit'] ?? '', 'unit')) ?: null;
        return [
            'ingredient_id' => $ingredientId, 'name' => $name,
            'category' => Input::text($input['category'] ?? '', 'category') ?: 'Other',
            'quantity' => Input::number($input['quantity'] ?? null, 'quantity', 0.000001, true),
            'unit' => $unit, 'state' => $state, 'manual' => (int) $manual,
            'notes' => Input::text($input['notes'] ?? '', 'notes', false),
        ];
    }
}

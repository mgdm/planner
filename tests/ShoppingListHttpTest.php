<?php

declare(strict_types=1);

namespace Tests;

use App\Bootstrap;
use Psr\Http\Message\ResponseInterface;
use Slim\App;
use Slim\Psr7\Factory\ServerRequestFactory;

final class ShoppingListHttpTest extends PlanningTestCase
{
    private App $app;
    private int $ingredientId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ingredientId = $this->ingredientService->save(['name' => 'Rice', 'category' => 'Pantry']);
        $this->recipeService->save(['name' => 'Lime rice', 'servings' => 4, 'ingredients' => [['ingredient_id' => $this->ingredientId, 'quantity' => 300, 'unit' => 'g']]], $this->recipeId);
        $this->planner->saveEntry($this->meal(['servings' => 2, 'portions_prepared' => 4]));
        $this->app = Bootstrap::create($this->pdo, 'shopping-csrf');
    }

    private function request(string $method, string $path, array $data = []): ResponseInterface
    {
        return $this->app->handle((new ServerRequestFactory())->createServerRequest($method, $path)->withParsedBody($data));
    }

    public function testWeeklyShoppingListIsRenderedAndLinked(): void
    {
        $week = (string) $this->request('GET', '/planner?week=2026-09-30')->getBody();
        self::assertStringContainsString('/shopping-list?start=2026-09-28&amp;end=2026-10-04', $week);
        $response = $this->request('GET', '/shopping-list?start=2026-09-30&end=2026-10-04');
        self::assertSame(200, $response->getStatusCode());
        $html = (string) $response->getBody();
        self::assertStringContainsString('Rice', $html);
        self::assertStringContainsString('300', $html);
        self::assertStringContainsString('Lime rice', $html);
        self::assertSame(422, $this->request('GET', '/shopping-list?start[]=bad&end=2026-10-04')->getStatusCode());
    }

    public function testPlannerSettingsRequireCsrfAndChangeNewMealDefault(): void
    {
        self::assertSame(200, $this->request('GET', '/settings/planner')->getStatusCode());
        self::assertSame(403, $this->request('POST', '/settings/planner', ['default_people' => 3])->getStatusCode());
        $response = $this->request('POST', '/settings/planner', ['_csrf' => 'shopping-csrf', 'default_people' => 3]);
        self::assertSame(303, $response->getStatusCode());
        self::assertSame('/settings/planner?saved=1', $response->getHeaderLine('Location'));
        $form = (string) $this->request('GET', '/planner/entries/create?date=2026-10-02&meal_slot=dinner')->getBody();
        self::assertStringContainsString('name="servings" min="1" value="3"', $form);
        self::assertSame(422, $this->request('POST', '/settings/planner', ['_csrf' => 'shopping-csrf', 'default_people' => 0])->getStatusCode());
    }

    public function testSavedListItemAndRefreshWorkflow(): void
    {
        self::assertSame(403, $this->request('POST', '/shopping-lists', ['start' => '2026-09-30', 'end' => '2026-10-04'])->getStatusCode());
        $response = $this->request('POST', '/shopping-lists', ['_csrf' => 'shopping-csrf', 'start' => '2026-09-30', 'end' => '2026-10-04', 'title' => 'Weekly shop']);
        self::assertSame(303, $response->getStatusCode());
        $location = $response->getHeaderLine('Location');
        self::assertStringContainsString('/shopping-lists/', $location);
        $html = (string) $this->request('GET', $location)->getBody();
        self::assertStringContainsString('Weekly shop', $html);
        self::assertStringContainsString('Rice', $html);
        $listId = (int) basename($location);
        $itemId = (int) $this->pdo->query('SELECT id FROM shopping_list_items WHERE shopping_list_id=' . $listId)->fetchColumn();
        self::assertSame(303, $this->request('POST', "$location/items", ['_csrf' => 'shopping-csrf', 'name' => 'Soap', 'quantity' => 1, 'unit' => 'item', 'category' => 'Pantry'])->getStatusCode());
        $soapId = (int) $this->pdo->query("SELECT id FROM shopping_list_items WHERE name='Soap'")->fetchColumn();
        $html = (string) $this->request('GET', $location)->getBody();
        self::assertStringContainsString('name="resume" value="item-' . $soapId . '"', $html);
        $response = $this->request('POST', "$location/items/$itemId/state", ['_csrf' => 'shopping-csrf', 'state' => 'bought', 'resume' => 'item-' . $soapId]);
        self::assertSame(303, $response->getStatusCode());
        self::assertSame($location . '#item-' . $soapId, $response->getHeaderLine('Location'));
        self::assertSame('bought', $this->pdo->query('SELECT state FROM shopping_list_items WHERE id=' . $itemId)->fetchColumn());
        $html = (string) $this->request('GET', $location)->getBody();
        self::assertStringContainsString('Bought and already have', $html);
        self::assertStringContainsString('Soap', $html);
        self::assertSame(200, $this->request('GET', "$location/refresh")->getStatusCode());
        self::assertSame(303, $this->request('POST', "$location/refresh", ['_csrf' => 'shopping-csrf'])->getStatusCode());
    }

    public function testPackageSizesAppearAsShoppingSuggestions(): void
    {
        $path = '/ingredients/' . $this->ingredientId . '/purchase-options';
        self::assertSame(403, $this->request('POST', $path, ['quantity' => 500, 'unit' => 'g'])->getStatusCode());
        self::assertSame(303, $this->request('POST', $path, ['_csrf' => 'shopping-csrf', 'quantity' => 500, 'unit' => 'g', 'label' => '500 g bag', 'preferred' => 1])->getStatusCode());
        self::assertStringContainsString('500 g bag', (string) $this->request('GET', $path)->getBody());
        $html = (string) $this->request('GET', '/shopping-list?start=2026-09-30&end=2026-10-04')->getBody();
        self::assertStringContainsString('Suggested: 1 × 500 g bag', $html);
        self::assertStringContainsString('surplus 200 g', $html);
    }
}

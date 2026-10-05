<?php

declare(strict_types=1);

namespace Tests;

use App\Bootstrap;
use Psr\Http\Message\ResponseInterface;
use Slim\App;
use Slim\Psr7\Factory\ServerRequestFactory;

final class HttpTest extends DatabaseTestCase
{
    private App $app;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app = Bootstrap::create($this->pdo, 'test-csrf-token');
    }

    private function request(string $method, string $path, ?array $data = null): ResponseInterface
    {
        $request = (new ServerRequestFactory())->createServerRequest($method, $path);
        if ($data !== null) {
            $request = $request->withParsedBody($data);
        }
        return $this->app->handle($request);
    }

    public function testRecipeBrowserWorkflow(): void
    {
        self::assertSame(303, $this->request('GET', '/')->getStatusCode());
        $ingredientId = $this->ingredient();
        $create = $this->request('GET', '/recipes/create');
        self::assertSame(200, $create->getStatusCode());
        self::assertStringContainsString('test-csrf-token', (string) $create->getBody());
        $body = ['_csrf' => 'test-csrf-token', 'name' => '<script>Soup</script>', 'servings' => '2', 'ingredients' => [['ingredient_id' => (string) $ingredientId, 'quantity' => '2', 'unit' => 'bunch']]];
        $response = $this->request('POST', '/recipes', $body);
        self::assertSame(303, $response->getStatusCode());
        $location = $response->getHeaderLine('Location');
        $detail = $this->request('GET', $location);
        self::assertSame(200, $detail->getStatusCode());
        self::assertStringContainsString('&lt;script&gt;Soup&lt;/script&gt;', (string) $detail->getBody());
        self::assertStringContainsString('Coriander', (string) $detail->getBody());
        self::assertStringNotContainsString('<script>', (string) $detail->getBody());
        self::assertSame(200, $this->request('GET', '/recipes')->getStatusCode());
        self::assertSame(200, $this->request('GET', $location . '/edit')->getStatusCode());
        $body['name'] = 'Updated soup';
        self::assertSame(303, $this->request('POST', $location, $body)->getStatusCode());
        self::assertStringContainsString('Updated soup', (string) $this->request('GET', $location)->getBody());
        self::assertSame(303, $this->request('POST', $location . '/delete', ['_csrf' => 'test-csrf-token'])->getStatusCode());
        self::assertSame(404, $this->request('GET', $location)->getStatusCode());
    }

    public function testIngredientBrowserWorkflow(): void
    {
        self::assertSame(200, $this->request('GET', '/ingredients')->getStatusCode());
        $this->ingredientService->save(['name' => 'Flour', 'category' => 'Pantry']);
        $create = $this->request('GET', '/ingredients/create');
        self::assertSame(200, $create->getStatusCode());
        self::assertStringContainsString('list="ingredient-categories"', (string) $create->getBody());
        self::assertStringContainsString('<option value="Pantry"></option>', (string) $create->getBody());
        $body = ['_csrf' => 'test-csrf-token', 'name' => 'Coriander', 'aliases' => "Cilantro\nChinese parsley", 'category' => 'Herbs'];
        $response = $this->request('POST', '/ingredients', $body);
        self::assertSame(303, $response->getStatusCode());
        $location = $response->getHeaderLine('Location');
        self::assertStringContainsString('Cilantro', (string) $this->request('GET', $location)->getBody());
        self::assertSame(200, $this->request('GET', $location . '/edit')->getStatusCode());
        $body['name'] = 'Fresh coriander';
        self::assertSame(303, $this->request('POST', $location, $body)->getStatusCode());
        self::assertStringContainsString('Fresh coriander', (string) $this->request('GET', $location)->getBody());
        self::assertStringContainsString('<option value="Herbs"></option>', (string) $this->request('GET', $location . '/edit')->getBody());
        self::assertSame(303, $this->request('POST', $location . '/delete', ['_csrf' => 'test-csrf-token'])->getStatusCode());
        self::assertSame(404, $this->request('GET', $location)->getStatusCode());
    }

    public function testCsrfRejectsMissingAndInvalidTokens(): void
    {
        foreach (['/recipes', '/ingredients', '/recipes/1/delete', '/ingredients/1/delete'] as $path) {
            self::assertSame(403, $this->request('POST', $path, ['name' => 'Rejected'])->getStatusCode());
            self::assertSame(403, $this->request('POST', $path, ['_csrf' => 'incorrect'])->getStatusCode());
        }
        self::assertSame([], $this->recipes->all());
        self::assertSame([], $this->ingredients->all());
    }

    public function testValidationPreservesFormValuesWithoutSaving(): void
    {
        $response = $this->request('POST', '/recipes', ['_csrf' => 'test-csrf-token', 'name' => 'Unsaved soup', 'servings' => '0']);
        self::assertSame(422, $response->getStatusCode());
        self::assertStringContainsString('Unsaved soup', (string) $response->getBody());
        self::assertStringContainsString('servings must be', (string) $response->getBody());
        self::assertStringContainsString('name="servings" required value="0"', (string) $response->getBody());
        self::assertSame([], $this->recipes->all());
    }

    public function testAddIngredientRowPreservesDraftWithoutSaving(): void
    {
        $response = $this->request('POST', '/recipes', ['_csrf' => 'test-csrf-token', '_action' => 'add_ingredient', 'name' => 'Draft soup', 'ingredients' => [['ingredient_id' => '', 'quantity' => '2']]]);
        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('Draft soup', (string) $response->getBody());
        self::assertStringContainsString('ingredients[1][ingredient_id]', (string) $response->getBody());
        self::assertSame([], $this->recipes->all());
    }

    public function testMalformedNestedInputsReturnValidationErrors(): void
    {
        $response = $this->request('POST', '/recipes', ['_csrf' => 'test-csrf-token', 'name' => ['bad'], 'servings' => 2]);
        self::assertSame(422, $response->getStatusCode());
        $response = $this->request('POST', '/ingredients', ['_csrf' => 'test-csrf-token', 'name' => 'Salt', 'aliases' => [['bad']]]);
        self::assertSame(422, $response->getStatusCode());
    }

    public function testUrlEncodedRequestBodiesAreParsedBeforeCsrf(): void
    {
        $request = (new ServerRequestFactory())->createServerRequest('POST', '/ingredients')
            ->withHeader('Content-Type', 'application/x-www-form-urlencoded');
        $request->getBody()->write(http_build_query(['_csrf' => 'test-csrf-token', 'name' => 'Salt']));
        $request->getBody()->rewind();
        self::assertSame(303, $this->app->handle($request)->getStatusCode());
        self::assertSame('Salt', $this->ingredients->all()[0]['name']);
    }

    public function testUnknownRoutesAndRecordsAreNotFoundAndGetCannotDelete(): void
    {
        foreach (['/unknown', '/recipes/999', '/ingredients/999/edit', '/recipes/999/edit'] as $path) {
            self::assertSame(404, $this->request('GET', $path)->getStatusCode());
        }
        self::assertSame(405, $this->request('GET', '/recipes/1/delete')->getStatusCode());
    }
}

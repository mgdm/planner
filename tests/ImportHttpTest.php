<?php

declare(strict_types=1);

namespace Tests;

use App\Bootstrap;
use Psr\Http\Message\ResponseInterface;
use Slim\App;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Factory\StreamFactory;
use Slim\Psr7\UploadedFile;

final class ImportHttpTest extends ImportTestCase
{
    private App $app;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app = Bootstrap::create($this->pdo, 'csrf-test');
    }

    private function request(string $method, string $path, array $data = []): ResponseInterface
    {
        $request = (new ServerRequestFactory())->createServerRequest($method, $path)->withParsedBody($data);
        return $this->app->handle($request);
    }

    private function token(ResponseInterface $response): string
    {
        preg_match('/name="review_token" value="([^"]+)"/', (string) $response->getBody(), $matches);
        self::assertArrayHasKey(1, $matches);
        return html_entity_decode($matches[1], ENT_QUOTES, 'UTF-8');
    }

    public function testPreviewReviewErrorsAndCommitRedirect(): void
    {
        self::assertSame(200, $this->request('GET', '/imports')->getStatusCode());
        $this->ingredientService->save(['name' => 'Flour', 'category' => 'Pantry']);
        $preview = $this->request('POST', '/imports/preview', ['_csrf' => 'csrf-test', 'document' => $this->document(), 'format' => 'canonical']);
        self::assertSame(200, $preview->getStatusCode());
        $previewHtml = (string) $preview->getBody();
        self::assertStringContainsString('No match found', $previewHtml);
        self::assertStringContainsString('class="ingredient-review-list"', $previewHtml);
        self::assertStringContainsString('class="ingredient-review-card"', $previewHtml);
        self::assertStringContainsString('class="ingredient-original"', $previewHtml);
        self::assertStringContainsString('class="ingredient-match unmatched"', $previewHtml);
        self::assertStringContainsString('class="import-confirmation"', $previewHtml);
        self::assertStringContainsString('type="radio" name="mappings[0][choice]"', $previewHtml);
        self::assertStringNotContainsString('<select name="mappings[0][choice]"', $previewHtml);
        self::assertStringContainsString('list="ingredient-categories-0"', $previewHtml);
        self::assertStringContainsString('<option value="Pantry"></option>', $previewHtml);
        self::assertStringContainsString('<script src="/import-review.js" defer></script>', $previewHtml);
        self::assertSame([], $this->recipes->all());
        $token = $this->token($preview);
        $invalid = $this->request('POST', '/imports/commit', ['_csrf' => 'csrf-test', 'review_token' => $token, 'confirmed' => '1', 'mappings' => [['choice' => '']]]);
        self::assertSame(422, $invalid->getStatusCode());
        self::assertStringContainsString('Lime soup', (string) $invalid->getBody());
        self::assertStringContainsString('class="ingredient-review-card"', (string) $invalid->getBody());
        self::assertCount(1, $this->ingredients->all());
        $body = ['_csrf' => 'csrf-test', 'review_token' => $token, 'confirmed' => '1', 'mappings' => [['choice' => 'new', 'name' => 'Lime']]];
        $response = $this->request('POST', '/imports/commit', $body);
        self::assertSame(303, $response->getStatusCode());
        self::assertSame('/recipes/1', $response->getHeaderLine('Location'));
        self::assertSame('/recipes/1', $this->request('POST', '/imports/commit', $body)->getHeaderLine('Location'));
        self::assertCount(1, $this->recipes->all());
    }

    public function testNewCanonicalChoiceReopensItsDetailsAfterValidation(): void
    {
        $preview = $this->request('POST', '/imports/preview', ['_csrf' => 'csrf-test', 'document' => $this->document()]);
        $response = $this->request('POST', '/imports/commit', [
            '_csrf' => 'csrf-test', 'review_token' => $this->token($preview), 'confirmed' => '1',
            'mappings' => [['choice' => 'new', 'name' => '']],
        ]);

        self::assertSame(422, $response->getStatusCode());
        $html = (string) $response->getBody();
        self::assertStringContainsString('value="new" required checked', $html);
        self::assertStringContainsString('<details class="new-ingredient-details" open>', $html);
    }

    public function testCsrfAndPreviewProofAreBothRequired(): void
    {
        foreach (['/imports/text', '/imports/preview', '/imports/commit'] as $path) {
            self::assertSame(403, $this->request('POST', $path)->getStatusCode());
        }
        $response = $this->request('POST', '/imports/commit', ['_csrf' => 'csrf-test', 'confirmed' => '1', 'review_token' => 'forged', 'mappings' => []]);
        self::assertSame(422, $response->getStatusCode());
        self::assertSame([], $this->recipes->all());
    }

    public function testPlainTextRecipeUsesTheReviewedImportPipeline(): void
    {
        $document = <<<'TEXT'
# Tomato pasta
Servings: 2
Tags: quick

## Ingredients
- 200 g pasta
- 1 tomato, chopped

## Instructions
1. Cook the pasta.
2. Add the tomato.
TEXT;
        $preview = $this->request('POST', '/imports/text', ['_csrf' => 'csrf-test', 'recipe_text' => $document]);
        self::assertSame(200, $preview->getStatusCode());
        $html = (string) $preview->getBody();
        self::assertStringContainsString('Review import: Tomato pasta', $html);
        self::assertStringContainsString('200 g', $html);
        self::assertSame([], $this->recipes->all());

        $response = $this->request('POST', '/imports/commit', [
            '_csrf' => 'csrf-test', 'review_token' => $this->token($preview), 'confirmed' => '1',
            'mappings' => [
                ['choice' => 'new', 'name' => 'Pasta'],
                ['choice' => 'new', 'name' => 'Tomato'],
            ],
        ]);
        self::assertSame(303, $response->getStatusCode());
        self::assertSame('Tomato pasta', $this->recipes->all()[0]['name']);
    }

    public function testInvalidPlainTextIsPreservedForCorrection(): void
    {
        $response = $this->request('POST', '/imports/text', ['_csrf' => 'csrf-test', 'recipe_text' => '# <script>alert(1)</script>']);

        self::assertSame(422, $response->getStatusCode());
        $html = (string) $response->getBody();
        self::assertStringContainsString('# &lt;script&gt;alert(1)&lt;/script&gt;', $html);
        self::assertStringNotContainsString('<script>alert(1)</script>', $html);
        self::assertSame([], $this->recipes->all());
    }

    public function testInvalidJsonAndNestedInputsReturnValidationErrors(): void
    {
        foreach ([['document' => '{'], ['document' => ['bad']], ['document' => '{}', 'format' => ['bad']]] as $data) {
            self::assertSame(422, $this->request('POST', '/imports/preview', ['_csrf' => 'csrf-test'] + $data)->getStatusCode());
        }
        self::assertSame([], $this->recipes->all());
    }

    public function testPreviewEscapesImportedContent(): void
    {
        $preview = $this->request('POST', '/imports/preview', ['_csrf' => 'csrf-test', 'document' => $this->document(['name' => '<script>alert(1)</script>'])]);
        self::assertSame(200, $preview->getStatusCode());
        self::assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', (string) $preview->getBody());
        self::assertStringNotContainsString('<script>', (string) $preview->getBody());
    }

    public function testUploadedJsonUsesSameReviewPipeline(): void
    {
        $json = $this->document();
        $upload = new UploadedFile((new StreamFactory())->createStream($json), 'recipe.json', 'application/json', strlen($json));
        $request = (new ServerRequestFactory())->createServerRequest('POST', '/imports/preview')
            ->withParsedBody(['_csrf' => 'csrf-test', 'format' => 'canonical'])
            ->withUploadedFiles(['document_file' => $upload]);
        $response = $this->app->handle($request);
        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('Lime soup', (string) $response->getBody());
        self::assertSame([], $this->recipes->all());
    }
}

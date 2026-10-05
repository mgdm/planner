<?php

declare(strict_types=1);

namespace Tests;

use App\Bootstrap;
use App\Import\Http\FetchResponse;
use App\Import\Http\PageFetcher;
use App\Import\Http\PublicUrlPolicy;
use App\Import\RecipeMetadataExtractor;
use App\Import\SchemaOrgRecipe;
use App\Service\UrlRecipeImportService;
use Psr\Http\Message\ResponseInterface;
use Slim\App;
use Slim\Psr7\Factory\ServerRequestFactory;

final class UrlImportHttpTest extends ImportTestCase
{
    private FakeHttpTransport $http;
    private App $app;

    private function setupPage(string $fixture): void
    {
        $this->http = new FakeHttpTransport([new FetchResponse(200, ['content-type' => 'text/html'], file_get_contents(__DIR__ . '/Fixtures/url-import/' . $fixture))]);
        $urls = new UrlRecipeImportService(new PageFetcher(new PublicUrlPolicy(new FakeDnsResolver()), $this->http), new RecipeMetadataExtractor(new SchemaOrgRecipe()));
        $this->app = Bootstrap::create($this->pdo, 'csrf', $urls);
    }

    private function request(string $path, array $data): ResponseInterface
    {
        return $this->app->handle((new ServerRequestFactory())->createServerRequest('POST', $path)->withParsedBody($data));
    }

    public function testUrlToReviewToConfirmedImportPreservesSourceAndOriginalText(): void
    {
        $this->setupPage('single.html');
        $response = $this->request('/imports/url', ['_csrf' => 'csrf', 'url' => 'https://recipes.example.org/dish']);
        self::assertSame(200, $response->getStatusCode());
        self::assertSame([], $this->recipes->all());
        self::assertSame([], $this->ingredients->all());
        self::assertSame(2, substr_count((string) $response->getBody(), 'class="ingredient-review-card"'));
        self::assertStringContainsString('Original wording', (string) $response->getBody());
        self::assertCount(1, $this->http->calls);
        preg_match('/name="review_token" value="([^"]+)"/', (string) $response->getBody(), $matches);
        self::assertArrayHasKey(1, $matches);
        $response = $this->request('/imports/commit', ['_csrf' => 'csrf', 'review_token' => html_entity_decode($matches[1], ENT_QUOTES, 'UTF-8'), 'confirmed' => '1', 'mappings' => [['choice' => 'new', 'name' => 'Rice'], ['choice' => 'new', 'name' => 'Lime']]]);
        self::assertSame(303, $response->getStatusCode());
        $recipe = $this->recipes->find(1);
        self::assertSame('https://recipes.example.org/dish', $recipe['source_url']);
        self::assertSame('  150g rice  ', $recipe['ingredients'][0]['original_text']);
        self::assertCount(1, $this->http->calls);
    }

    public function testMultipleRecipesRequireSelectionAndDoNotRefetch(): void
    {
        $this->setupPage('multiple.html');
        $response = $this->request('/imports/url', ['_csrf' => 'csrf', 'url' => 'https://recipes.example.org/dish']);
        $html = (string) $response->getBody();
        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('Choose a recipe to import', $html);
        self::assertStringContainsString('Crème &amp; rice', $html);
        self::assertStringNotContainsString('name="review_token"', $html);
        preg_match_all('~<textarea name="document"[^>]*>(.*?)</textarea>~s', $html, $matches);
        self::assertCount(2, $matches[1]);
        $response = $this->request('/imports/preview', ['_csrf' => 'csrf', 'format' => 'schemaorg', 'document' => html_entity_decode($matches[1][1], ENT_QUOTES, 'UTF-8')]);
        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('name="review_token"', (string) $response->getBody());
        self::assertCount(1, $this->http->calls);
        self::assertSame([], $this->recipes->all());
    }

    public function testInvalidMetadataCanBeReviewedAndServingsCorrectedWithoutRefetch(): void
    {
        $this->setupPage('single.html');
        $response = $this->http->responses[0];
        $this->http->responses[0] = new FetchResponse(200, $response->headers, str_replace('2 servings', '1 loaf', $response->body));
        $response = $this->request('/imports/url', ['_csrf' => 'csrf', 'url' => 'https://recipes.example.org/dish']);
        self::assertSame(422, $response->getStatusCode());
        self::assertStringContainsString('servings override', (string) $response->getBody());
        preg_match('~<textarea name="document"[^>]*>(.*?)</textarea>~s', (string) $response->getBody(), $matches);
        $response = $this->request('/imports/preview', ['_csrf' => 'csrf', 'format' => 'schemaorg', 'servings_override' => '8', 'document' => html_entity_decode($matches[1], ENT_QUOTES, 'UTF-8')]);
        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('8 servings', (string) $response->getBody());
        self::assertCount(1, $this->http->calls);
    }

    public function testCsrfAndUrlValidationHappenBeforeFetching(): void
    {
        $this->setupPage('single.html');
        self::assertSame(403, $this->request('/imports/url', ['url' => 'https://recipes.example.org/'])->getStatusCode());
        foreach ([['url' => ['bad']], ['url' => 'http://127.0.0.1/'], ['url' => 'https://recipes.example.org/', 'servings_override' => 'no']] as $input) {
            self::assertSame(422, $this->request('/imports/url', ['_csrf' => 'csrf'] + $input)->getStatusCode());
        }
        self::assertSame([], $this->http->calls);
    }

    public function testBlockedFetchOffersHtmlWithSourcePrefilled(): void
    {
        $this->setupPage('single.html');
        $this->http->responses[0] = new FetchResponse(403, ['content-type' => 'text/html'], 'Blocked');
        $response = $this->request('/imports/url', ['_csrf' => 'csrf', 'url' => 'https://recipes.example.org/dish']);
        self::assertSame(422, $response->getStatusCode());
        self::assertStringContainsString('action="/imports/html"', (string) $response->getBody());
        self::assertStringContainsString('name="source_url" maxlength="2048" value="https://recipes.example.org/dish"', (string) $response->getBody());
    }

    public function testPastedHtmlCanBeReviewedAndCommittedWithoutFetching(): void
    {
        $this->setupPage('single.html');
        $response = $this->request('/imports/html', ['_csrf' => 'csrf', 'html' => $this->http->responses[0]->body, 'source_url' => 'https://recipes.example.org/dish']);
        self::assertSame(200, $response->getStatusCode());
        self::assertSame([], $this->recipes->all());
        self::assertSame([], $this->ingredients->all());
        preg_match('/name="review_token" value="([^"]+)"/', (string) $response->getBody(), $matches);
        self::assertArrayHasKey(1, $matches);
        $response = $this->request('/imports/commit', ['_csrf' => 'csrf', 'review_token' => html_entity_decode($matches[1], ENT_QUOTES, 'UTF-8'), 'confirmed' => '1', 'mappings' => [['choice' => 'new', 'name' => 'Rice'], ['choice' => 'new', 'name' => 'Lime']]]);
        self::assertSame(303, $response->getStatusCode());
        self::assertSame('https://recipes.example.org/dish', $this->recipes->find(1)['source_url']);
        self::assertSame('  150g rice  ', $this->recipes->find(1)['ingredients'][0]['original_text']);
        self::assertSame([], $this->http->calls);
    }

    public function testPastedMultipleRecipesAllowSelectionWithoutSourceUrl(): void
    {
        $this->setupPage('multiple.html');
        $response = $this->request('/imports/html', ['_csrf' => 'csrf', 'html' => $this->http->responses[0]->body]);
        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('in the pasted HTML', (string) $response->getBody());
        preg_match_all('~<textarea name="document"[^>]*>(.*?)</textarea>~s', (string) $response->getBody(), $matches);
        self::assertCount(2, $matches[1]);
        $response = $this->request('/imports/preview', ['_csrf' => 'csrf', 'format' => 'schemaorg', 'document' => html_entity_decode($matches[1][0], ENT_QUOTES, 'UTF-8')]);
        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('name="review_token"', (string) $response->getBody());
        self::assertSame([], $this->http->calls);
    }

    public function testHtmlValidationAndCsrfDoNotFetchOrSave(): void
    {
        $this->setupPage('single.html');
        $html = $this->http->responses[0]->body;
        self::assertSame(403, $this->request('/imports/html', ['html' => $html])->getStatusCode());
        foreach ([['html' => ''], ['html' => ['nested']], ['html' => str_repeat('x', RecipeMetadataExtractor::MAX_HTML_BYTES + 1)], ['html' => $html, 'source_url' => 'javascript:alert(1)'], ['html' => $html, 'source_url' => 'https://user:password@example.org/'], ['html' => $html, 'servings_override' => 'invalid']] as $input) {
            self::assertSame(422, $this->request('/imports/html', ['_csrf' => 'csrf'] + $input)->getStatusCode());
        }
        $unsafe = '</textarea><script>alert(1)</script>';
        $response = $this->request('/imports/html', ['_csrf' => 'csrf', 'html' => $unsafe]);
        self::assertSame(422, $response->getStatusCode());
        self::assertStringContainsString(htmlspecialchars($unsafe, ENT_QUOTES, 'UTF-8'), (string) $response->getBody());
        self::assertStringNotContainsString($unsafe, (string) $response->getBody());
        self::assertSame([], $this->http->calls);
        self::assertSame([], $this->recipes->all());
    }

    public function testNoMetadataOffersPasteUploadFallback(): void
    {
        $this->setupPage('no-recipe.html');
        $response = $this->request('/imports/url', ['_csrf' => 'csrf', 'url' => 'https://recipes.example.org/dish']);
        self::assertSame(422, $response->getStatusCode());
        self::assertStringContainsString('Paste or upload JSON', (string) $response->getBody());
        self::assertStringContainsString('https://recipes.example.org/dish', (string) $response->getBody());
        self::assertSame([], $this->recipes->all());
    }
}

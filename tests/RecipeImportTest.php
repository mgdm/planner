<?php

declare(strict_types=1);

namespace Tests;

use App\Import\SignedReview;
use App\Service\ValidationException;

final class RecipeImportTest extends ImportTestCase
{
    public function testPreviewMatchesAliasesWithoutWritingAndCommitPreservesText(): void
    {
        $id = $this->ingredientService->save(['name' => 'Lime', 'aliases' => ['Limes']]);
        $preview = $this->imports->preview($this->document(['ingredients' => [['name' => 'LIMES', 'quantity' => 2, 'unit' => 'grams', 'optional' => true, 'original_text' => '  2g limes  ']]]), 'canonical');
        self::assertSame($id, $preview['rows'][0]['match']['id']);
        self::assertSame([], $this->recipes->all());
        self::assertSame(0, (int) $this->pdo->query('SELECT count(*) FROM recipe_imports')->fetchColumn());
        $recipeId = $this->imports->commit($preview['review_token'], [['choice' => (string) $id]], true);
        $recipe = $this->recipes->find($recipeId);
        self::assertSame('Lime soup', $recipe['name']);
        self::assertSame("Squeeze the lime.\n\nMake soup.", $recipe['instructions']);
        self::assertSame(['quick'], $recipe['tags']);
        self::assertSame('  2g limes  ', $recipe['ingredients'][0]['original_text']);
        self::assertSame('g', $recipe['ingredients'][0]['unit']);
        self::assertSame(1, $recipe['ingredients'][0]['optional']);
    }

    public function testUnknownIngredientRequiresDeliberateChoice(): void
    {
        $preview = $this->imports->preview($this->document(), 'canonical');
        self::assertNull($preview['rows'][0]['match']);
        self::assertSame([], $this->ingredients->all());
        try {
            $this->imports->commit($preview['review_token'], [['choice' => '']], true);
            self::fail('Expected unresolved mapping.');
        } catch (ValidationException) {
            self::assertSame([], $this->ingredients->all());
            self::assertSame([], $this->recipes->all());
        }
        $id = $this->imports->commit($preview['review_token'], [['choice' => 'new', 'name' => 'Lime', 'perishability' => 'medium', 'use_within_days' => '7']], true);
        self::assertSame(7, $this->ingredients->all()[0]['use_within_days']);
        self::assertSame('  1 lime, juiced  ', $this->recipes->find($id)['ingredients'][0]['original_text']);
    }

    public function testMappingsCanOverrideSuggestedMatch(): void
    {
        $this->ingredient('Lime');
        $lemon = $this->ingredient('Lemon');
        $preview = $this->imports->preview($this->document(), 'canonical');
        $id = $this->imports->commit($preview['review_token'], [['choice' => (string) $lemon]], true);
        self::assertSame($lemon, $this->recipes->find($id)['ingredients'][0]['ingredient_id']);
    }

    public function testWholeImportRollsBackAndCanBeRetried(): void
    {
        $preview = $this->imports->preview($this->document(['ingredients' => [['name' => 'Lime'], ['name' => 'Rice']]]), 'canonical');
        try {
            $this->imports->commit($preview['review_token'], [['choice' => 'new', 'name' => 'Lime'], ['choice' => '999']], true);
            self::fail('Expected missing ingredient error.');
        } catch (ValidationException) {
            self::assertSame([], $this->ingredients->all());
            self::assertSame([], $this->recipes->all());
            self::assertSame(0, (int) $this->pdo->query('SELECT count(*) FROM recipe_imports')->fetchColumn());
        }
        $id = $this->imports->commit($preview['review_token'], [['choice' => 'new', 'name' => 'Lime'], ['choice' => 'new', 'name' => 'Rice']], true);
        self::assertCount(2, $this->recipes->find($id)['ingredients']);
    }

    public function testFinalRecipeWriteFailureAlsoRollsBackNewIngredients(): void
    {
        $preview = $this->imports->preview($this->document(), 'canonical');
        $this->pdo->exec("CREATE TRIGGER reject_recipe BEFORE INSERT ON recipes BEGIN SELECT RAISE(ABORT, 'test failure'); END");
        try {
            $this->imports->commit($preview['review_token'], [['choice' => 'new', 'name' => 'Lime']], true);
            self::fail('Expected database failure.');
        } catch (\PDOException) {
            self::assertSame([], $this->ingredients->all());
            self::assertSame([], $this->recipes->all());
            self::assertSame(0, (int) $this->pdo->query('SELECT count(*) FROM recipe_imports')->fetchColumn());
        }
    }

    public function testDuplicateSubmissionDoesNotDuplicateAndDeletedRecipeCannotBeReplayed(): void
    {
        $preview = $this->imports->preview($this->document(), 'canonical');
        $mapping = [['choice' => 'new', 'name' => 'Lime']];
        $id = $this->imports->commit($preview['review_token'], $mapping, true);
        self::assertSame($id, $this->imports->commit($preview['review_token'], $mapping, true));
        self::assertCount(1, $this->recipes->all());
        self::assertCount(1, $this->ingredients->all());
        $this->recipeService->delete($id);
        $this->expectException(ValidationException::class);
        $this->imports->commit($preview['review_token'], $mapping, true);
    }

    public function testRepeatedNewNamesReuseOneCanonicalIngredient(): void
    {
        $preview = $this->imports->preview($this->document(['ingredients' => [['name' => 'Lime'], ['name' => 'LIME']]]), 'canonical');
        $id = $this->imports->commit($preview['review_token'], [['choice' => 'new', 'name' => 'Lime'], ['choice' => 'new', 'name' => 'LIME']], true);
        self::assertCount(1, $this->ingredients->all());
        self::assertCount(2, $this->recipes->find($id)['ingredients']);
    }

    public function testStaleCreationCannotOverwriteExistingAlias(): void
    {
        $preview = $this->imports->preview($this->document(), 'canonical');
        $this->ingredientService->save(['name' => 'Limes', 'aliases' => ['Lime']]);
        $this->expectException(ValidationException::class);
        $this->imports->commit($preview['review_token'], [['choice' => 'new', 'name' => 'Lime']], true);
    }

    public function testConfirmationIsRequired(): void
    {
        $preview = $this->imports->preview($this->document(), 'canonical');
        $this->expectException(ValidationException::class);
        $this->imports->commit($preview['review_token'], [['choice' => 'new', 'name' => 'Lime']], false);
    }

    public function testTamperedReviewIsRejected(): void
    {
        $preview = $this->imports->preview($this->document(), 'canonical');
        [$payload, $signature] = explode('.', $preview['review_token']);
        $payload = base64_encode(str_replace('Lime soup', 'Tampered soup', base64_decode($payload)));
        $this->expectException(ValidationException::class);
        $this->imports->commit($payload . '.' . $signature, [['choice' => 'new', 'name' => 'Lime']], true);
    }

    public function testExpiredReviewIsRejected(): void
    {
        $now = 1000;
        $reviews = new SignedReview('secret', static function () use (&$now): int { return $now; });
        $token = $reviews->issue(['name' => 'Soup']);
        $now += 3600;
        $this->expectException(ValidationException::class);
        $reviews->read($token);
    }

    public function testReviewFromAnotherSessionIsRejected(): void
    {
        $token = (new SignedReview('one-session'))->issue(['name' => 'Soup']);
        $this->expectException(ValidationException::class);
        (new SignedReview('other-session'))->read($token);
    }
}

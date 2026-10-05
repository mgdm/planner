<?php

declare(strict_types=1);

namespace App;

use App\Database\Connection;
use App\Http\CsrfMiddleware;
use App\Http\IngredientController;
use App\Http\ImportController;
use App\Import\CanonicalRecipe;
use App\Import\PlainTextRecipe;
use App\Import\SchemaOrgRecipe;
use App\Import\SignedReview;
use App\Import\RecipeMetadataExtractor;
use App\Import\Http\PageFetcher;
use App\Import\Http\PublicUrlPolicy;
use App\Import\Http\SystemDnsResolver;
use App\Import\Http\CurlTransport;
use App\Service\UrlRecipeImportService;
use App\Service\RecipeImportService;
use App\Http\RecipeController;
use App\Http\PlannerController;
use App\Http\EventController;
use App\Http\FreezerController;
use App\Http\PlannerSettingsController;
use App\Http\ShoppingListController;
use App\Http\SavedShoppingListController;
use App\Http\PurchaseOptionController;
use App\Repository\MealPlanRepository;
use App\Repository\EventRepository;
use App\Repository\FreezerBatchRepository;
use App\Repository\PlannerSettingsRepository;
use App\Repository\ShoppingListRepository;
use App\Repository\PurchaseOptionRepository;
use App\Service\AutomaticPlanningService;
use App\Planning\MealScorer;
use App\Planning\ExplanationFormatter;
use App\Planning\ScheduleOptimizer;
use App\Service\EventService;
use App\Service\FreezerInventoryService;
use App\Service\MealPlanService;
use App\Service\PlannerQueryService;
use App\Service\PlanningRules;
use App\Service\PlannerSettingsService;
use App\Service\ShoppingListService;
use App\Service\SavedShoppingListService;
use App\Service\PurchaseOptionService;
use App\Support\Calendar;
use App\Support\UnitNormalizer;
use DateTimeZone;
use App\Http\View;
use App\Repository\IngredientRepository;
use App\Repository\ImportReceiptRepository;
use App\Repository\RecipeRepository;
use App\Service\IngredientService;
use App\Service\NotFoundException;
use App\Service\RecipeService;
use PDO;
use Slim\App;
use Slim\Factory\AppFactory;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;

final class Bootstrap
{
    public static function create(?PDO $pdo = null, ?string $csrfToken = null, ?UrlRecipeImportService $urlImports = null): App
    {
        $root = dirname(__DIR__);
        $pdo ??= Connection::open(getenv('DB_PATH') ?: $root . '/var/planner.sqlite');
        $importKey = null;
        if ($csrfToken === null) {
            if (session_status() !== PHP_SESSION_ACTIVE) {
                session_start(['cookie_httponly' => true, 'cookie_samesite' => 'Lax', 'cookie_secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off', 'use_strict_mode' => true]);
            }
            $_SESSION['csrf_token'] ??= bin2hex(random_bytes(32));
            $csrfToken = $_SESSION['csrf_token'];
            $_SESSION['import_review_key'] ??= bin2hex(random_bytes(32));
            $importKey = $_SESSION['import_review_key'];
            session_write_close();
        }
        
        $twig = new Environment(new FilesystemLoader($root . '/templates'), ['autoescape' => 'html']);
        $twig->addGlobal('csrf_token', $csrfToken);
        $view = new View($twig);

        $ingredientRepository = new IngredientRepository($pdo);
        $ingredientService = new IngredientService($ingredientRepository);
        $recipeRepository = new RecipeRepository($pdo);
        $recipeService = new RecipeService($recipeRepository, $ingredientRepository);
        $recipeController = new RecipeController($recipeService, $ingredientService, $view);
        $schemaOrg = new SchemaOrgRecipe();
        $urlImports ??= new UrlRecipeImportService(
            new PageFetcher(new PublicUrlPolicy(new SystemDnsResolver()), new CurlTransport()),
            new RecipeMetadataExtractor($schemaOrg),
        );
        $importController = new ImportController(new RecipeImportService(
            $pdo, new CanonicalRecipe($root . '/schemas/recipe-v1.schema.json'), $schemaOrg, new PlainTextRecipe(),
            new SignedReview($importKey ?? bin2hex(random_bytes(32))), $ingredientRepository, $ingredientService, $recipeService, new ImportReceiptRepository($pdo),
        ), $ingredientService, $view, $urlImports);
        $ingredientController = new IngredientController($ingredientService, $view);
        
        $calendar = new Calendar(new DateTimeZone(getenv('APP_TIMEZONE') ?: 'Europe/London'));
        $mealPlans = new MealPlanRepository($pdo);
        $events = new EventRepository($pdo);
        $freezerBatches = new FreezerBatchRepository($pdo);
        $freezer = new FreezerInventoryService($pdo, $freezerBatches, $recipeRepository, $calendar);
        $settings = new PlannerSettingsService(new PlannerSettingsRepository($pdo));
        $rules = new PlanningRules($calendar);
        $plannerQueries = new PlannerQueryService($mealPlans, $events, $calendar);
        $mealPlanService = new MealPlanService($pdo, $mealPlans, $events, $recipeRepository, $calendar, $rules, $freezer, $settings);
        $eventService = new EventService($pdo, $mealPlans, $events, $calendar, $rules, $freezer);
        $units = new UnitNormalizer();
        $purchaseOptionRepository = new PurchaseOptionRepository($pdo);
        $optimizer = new ScheduleOptimizer(new MealScorer(), new ExplanationFormatter(), $units);
        $automatic = new AutomaticPlanningService($pdo, $mealPlans, $events, $recipeRepository, $freezerBatches, $freezer, $calendar, $optimizer, $settings, $purchaseOptionRepository);
        $plannerController = new PlannerController($plannerQueries, $mealPlanService, $recipeService, $freezer, $view, $automatic);
        $eventController = new EventController($plannerQueries, $eventService, $view);
        $freezerController = new FreezerController($freezer, $recipeService, $view);
        $settingsController = new PlannerSettingsController($settings, $view);
        $shoppingGenerator = new ShoppingListService($mealPlans, $calendar, $units);
        $purchaseOptions = new PurchaseOptionService($pdo, $purchaseOptionRepository, $ingredientRepository, $units);
        $shoppingController = new ShoppingListController($shoppingGenerator, $purchaseOptions, $view);
        $savedShopping = new SavedShoppingListService($pdo, new ShoppingListRepository($pdo), $shoppingGenerator, $ingredientRepository, $units, $purchaseOptions);
        $savedShoppingController = new SavedShoppingListController($savedShopping, $ingredientService, $view);
        $purchaseOptionController = new PurchaseOptionController($purchaseOptions, $view);

        $app = AppFactory::create();
        $app->get('/planner', [$plannerController, 'index']);
        $app->post('/planner/generate', [$plannerController, 'generate']);
        $app->post('/planner/generate/apply', [$plannerController, 'apply']);
        foreach (['entries' => $plannerController, 'events' => $eventController] as $path => $controller) {
            $app->get('/planner/' . $path . '/create', [$controller, 'create']);
            $app->post('/planner/' . $path, [$controller, 'save']);
            $app->get('/planner/' . $path . '/{id:[0-9]+}/edit', [$controller, 'edit']);
            $app->post('/planner/' . $path . '/{id:[0-9]+}', [$controller, 'save']);
            $app->post('/planner/' . $path . '/{id:[0-9]+}/delete', [$controller, 'delete']);
        }
        $app->post('/planner/entries/{id:[0-9]+}/lock', [$plannerController, 'lock']);
        $app->post('/planner/entries/{id:[0-9]+}/complete', [$plannerController, 'complete']);
        $app->get('/freezer', [$freezerController, 'index']);
        $app->get('/freezer/batches/create', [$freezerController, 'create']);
        $app->post('/freezer/batches', [$freezerController, 'save']);
        $app->get('/freezer/batches/{id:[0-9]+}/edit', [$freezerController, 'edit']);
        $app->post('/freezer/batches/{id:[0-9]+}', [$freezerController, 'save']);
        $app->post('/freezer/batches/{id:[0-9]+}/delete', [$freezerController, 'delete']);
        $app->get('/shopping-list', [$shoppingController, 'index']);
        $app->get('/shopping-lists', [$savedShoppingController, 'index']);
        $app->post('/shopping-lists', [$savedShoppingController, 'create']);
        $app->get('/shopping-lists/{id:[0-9]+}', [$savedShoppingController, 'show']);
        $app->post('/shopping-lists/{id:[0-9]+}/delete', [$savedShoppingController, 'delete']);
        $app->post('/shopping-lists/{id:[0-9]+}/items', [$savedShoppingController, 'addItem']);
        $app->post('/shopping-lists/{id:[0-9]+}/items/{item:[0-9]+}', [$savedShoppingController, 'updateItem']);
        $app->post('/shopping-lists/{id:[0-9]+}/items/{item:[0-9]+}/state', [$savedShoppingController, 'state']);
        $app->post('/shopping-lists/{id:[0-9]+}/items/{item:[0-9]+}/delete', [$savedShoppingController, 'deleteItem']);
        $app->get('/shopping-lists/{id:[0-9]+}/refresh', [$savedShoppingController, 'refreshPreview']);
        $app->post('/shopping-lists/{id:[0-9]+}/refresh', [$savedShoppingController, 'refresh']);
        $app->get('/settings/planner', [$settingsController, 'edit']);
        $app->post('/settings/planner', [$settingsController, 'save']);
        $app->get('/ingredients/{ingredient:[0-9]+}/purchase-options', [$purchaseOptionController, 'index']);
        $app->post('/ingredients/{ingredient:[0-9]+}/purchase-options', [$purchaseOptionController, 'save']);
        $app->post('/ingredients/{ingredient:[0-9]+}/purchase-options/{id:[0-9]+}/delete', [$purchaseOptionController, 'delete']);
        $app->get('/imports', [$importController, 'index']);
        $app->post('/imports/text', [$importController, 'text']);
        $app->post('/imports/url', [$importController, 'url']);
        $app->post('/imports/html', [$importController, 'html']);
        $app->post('/imports/preview', [$importController, 'preview']);
        $app->post('/imports/commit', [$importController, 'commit']);
        $app->get('/', static fn ($request, $response) => $view->redirect($response, '/planner'));
        $app->get('/favicon.ico', static fn ($request, $response) => $response->withStatus(404));
        
        foreach (['recipes' => $recipeController, 'ingredients' => $ingredientController] as $path => $controller) {
            $app->get('/' . $path, [$controller, 'index']);
            $app->get('/' . $path . '/create', [$controller, 'create']);
            $app->post('/' . $path, [$controller, 'save']);
            $app->get('/' . $path . '/{id:[0-9]+}', [$controller, 'show']);
            $app->get('/' . $path . '/{id:[0-9]+}/edit', [$controller, 'edit']);
            $app->post('/' . $path . '/{id:[0-9]+}', [$controller, 'save']);
            $app->post('/' . $path . '/{id:[0-9]+}/delete', [$controller, 'delete']);
        }

        $app->add(new CsrfMiddleware($csrfToken));
        $app->addBodyParsingMiddleware();
        $app->addRoutingMiddleware();

        $errors = $app->addErrorMiddleware(getenv('APP_DEBUG') === '1', true, true);
        $errors->setErrorHandler(NotFoundException::class, static function ($request, $exception) use ($app, $view) {
            return $view->render($app->getResponseFactory()->createResponse(), 'error.twig', ['message' => $exception->getMessage()], 404);
        });
        return $app;
    }
}

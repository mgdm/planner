<?php

declare(strict_types=1);

namespace App\Http;

use App\Service\IngredientService;
use App\Service\RecipeService;
use App\Service\ValidationException;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class RecipeController
{
    public function __construct(private RecipeService $recipes, private IngredientService $ingredients, private View $view) {}

    public function index(Request $request, Response $response): Response
    {
        $filters = $request->getQueryParams();
        $errors = [];
        try {
            $recipes = $this->recipes->search($filters);
        } catch (ValidationException $error) {
            $recipes = [];
            $errors = $error->errors;
        }
        return $this->view->render($response, 'recipes/index.twig', ['recipes' => $recipes, 'filters' => FormValues::scalars($filters), 'errors' => $errors, 'ingredients' => $this->ingredients->all()], $errors ? 422 : 200);
    }

    public function show(Request $request, Response $response, array $args): Response
    {
        return $this->view->render($response, 'recipes/show.twig', ['recipe' => $this->recipes->get((int) $args['id'])]);
    }

    public function create(Request $request, Response $response): Response
    {
        return $this->form($response, ['servings' => 4, 'ingredients' => [], 'tags' => []]);
    }

    public function edit(Request $request, Response $response, array $args): Response
    {
        return $this->form($response, $this->recipes->get((int) $args['id']));
    }

    public function save(Request $request, Response $response, array $args): Response
    {
        $id = isset($args['id']) ? (int) $args['id'] : null;
        $input = (array) $request->getParsedBody();
        // Add another blank row using a normal form submission, without JavaScript.
        if (($input['_action'] ?? '') === 'add_ingredient') {
            if ($id !== null) {
                $this->recipes->get($id);
            }
            return $this->form($response, array_replace($input, ['id' => $id]));
        }
        try {
            $id = $this->recipes->save($input, $id);
            return $this->view->redirect($response, '/recipes/' . $id);
        } catch (ValidationException $error) {
            return $this->form($response, array_replace($input, ['id' => $id]), $error->errors, 422);
        }
    }

    public function delete(Request $request, Response $response, array $args): Response
    {
        $id = (int) $args['id'];
        try {
            $this->recipes->delete($id);
            return $this->view->redirect($response, '/recipes');
        } catch (ValidationException $error) {
            return $this->view->render($response, 'recipes/show.twig', ['recipe' => $this->recipes->get($id), 'errors' => $error->errors], 422);
        }
    }

    private function form(Response $response, array $recipe, array $errors = [], int $status = 200): Response
    {
        $recipe = FormValues::recipe($recipe);
        $rows = is_array($recipe['ingredients'] ?? null) ? array_values($recipe['ingredients']) : [];
        $rows[] = [];
        $recipe['ingredients'] = $rows;
        return $this->view->render($response, 'recipes/form.twig', ['recipe' => $recipe, 'ingredients' => $this->ingredients->all(), 'errors' => $errors], $status);
    }
}

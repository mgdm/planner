<?php

declare(strict_types=1);

namespace App\Http;

use App\Service\IngredientService;
use App\Service\SavedShoppingListService;
use App\Service\ValidationException;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class SavedShoppingListController
{
    public function __construct(private SavedShoppingListService $lists, private IngredientService $ingredients, private View $view) {}

    public function index(Request $request, Response $response): Response
    {
        return $this->view->render($response, 'shopping/index.twig', ['lists' => $this->lists->all()]);
    }

    public function create(Request $request, Response $response): Response
    {
        try {
            $id = $this->lists->create((array) $request->getParsedBody());
            return $this->view->redirect($response, '/shopping-lists/' . $id);
        } catch (ValidationException $error) {
            return $this->view->render($response, 'shopping/index.twig', ['lists' => $this->lists->all(), 'errors' => $error->errors], 422);
        }
    }

    public function show(Request $request, Response $response, array $args): Response
    {
        return $this->render($response, (int) $args['id'], showFinished: ($request->getQueryParams()['finished'] ?? null) === '1');
    }

    public function addItem(Request $request, Response $response, array $args): Response
    {
        $listId = (int) $args['id'];
        try {
            $this->lists->addManual($listId, (array) $request->getParsedBody());
            return $this->back($response, $listId);
        } catch (ValidationException $error) {
            return $this->render($response, $listId, $error->errors, 422, FormValues::scalars((array) $request->getParsedBody()));
        }
    }

    public function updateItem(Request $request, Response $response, array $args): Response
    {
        $listId = (int) $args['id'];
        try {
            $this->lists->updateItem($listId, (int) $args['item'], (array) $request->getParsedBody());
            return $this->back($response, $listId);
        } catch (ValidationException $error) {
            return $this->render($response, $listId, $error->errors, 422);
        }
    }

    public function state(Request $request, Response $response, array $args): Response
    {
        $listId = (int) $args['id'];
        $itemId = (int) $args['item'];
        $input = (array) $request->getParsedBody();
        try {
            $this->lists->setState($listId, $itemId, $input['state'] ?? null);
            $resume = $input['resume'] ?? null;
            if ($resume === 'shopping-finished') {
                $location = ($input['state'] ?? null) === 'needed' ? '#item-' . $itemId : '?finished=1#shopping-finished';
                return $this->view->redirect($response, '/shopping-lists/' . $listId . $location);
            }
            if (is_string($resume) && preg_match('/\A(?:item-[1-9][0-9]*|shopping-checklist)\z/', $resume) === 1) {
                return $this->view->redirect($response, '/shopping-lists/' . $listId . '#' . $resume);
            }
            return $this->back($response, $listId);
        } catch (ValidationException $error) {
            return $this->render($response, $listId, $error->errors, 422);
        }
    }

    public function deleteItem(Request $request, Response $response, array $args): Response
    {
        $listId = (int) $args['id'];
        $this->lists->deleteItem($listId, (int) $args['item']);
        return $this->back($response, $listId);
    }

    public function refreshPreview(Request $request, Response $response, array $args): Response
    {
        return $this->view->render($response, 'shopping/refresh.twig', ['list' => $this->lists->refreshPreview((int) $args['id'])]);
    }

    public function refresh(Request $request, Response $response, array $args): Response
    {
        $id = (int) $args['id'];
        $this->lists->refresh($id);
        return $this->back($response, $id);
    }

    public function delete(Request $request, Response $response, array $args): Response
    {
        $this->lists->delete((int) $args['id']);
        return $this->view->redirect($response, '/shopping-lists');
    }

    private function render(Response $response, int $id, array $errors = [], int $status = 200, array $draft = [], bool $showFinished = false): Response
    {
        $list = $this->lists->get($id);
        $finished = $groups = $resume = [];
        foreach ($list['items'] as $item) {
            if ($item['state'] === 'needed') {
                $groups[$item['category']][] = $item;
            } else {
                $finished[] = $item;
            }
        }
        $needed = array_column(array_merge(...array_values($groups)), 'id');
        foreach ($needed as $index => $itemId) {
            $neighbor = $needed[$index + 1] ?? $needed[$index - 1] ?? null;
            $resume[$itemId] = $neighbor === null ? 'shopping-checklist' : 'item-' . $neighbor;
        }
        return $this->view->render($response, 'shopping/show.twig', [
            'list' => $list, 'ingredients' => $this->ingredients->all(),
            'needed_groups' => $groups, 'needed_count' => count($needed), 'resume' => $resume,
            'finished_items' => $finished, 'show_finished' => $showFinished,
            'draft' => $draft, 'errors' => $errors,
        ], $status);
    }

    private function back(Response $response, int $id): Response
    {
        return $this->view->redirect($response, '/shopping-lists/' . $id);
    }
}

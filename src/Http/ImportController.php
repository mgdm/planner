<?php

declare(strict_types=1);

namespace App\Http;

use App\Import\CanonicalRecipe;
use App\Import\RecipeMetadataExtractor;
use App\Service\IngredientService;
use App\Service\Input;
use App\Service\RecipeImportService;
use App\Service\UrlRecipeImportService;
use App\Service\ValidationException;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Message\UploadedFileInterface;

final class ImportController
{
    public function __construct(private RecipeImportService $imports, private IngredientService $ingredients, private View $view, private UrlRecipeImportService $urls) {}

    public function index(Request $request, Response $response): Response
    {
        return $this->view->render($response, 'import/input.twig');
    }

    public function text(Request $request, Response $response): Response
    {
        $input = (array) $request->getParsedBody();
        try {
            $document = Input::text($input['recipe_text'] ?? '', 'recipe text', false);
            return $this->renderReview($response, $this->imports->preview($document, 'plaintext'));
        } catch (ValidationException $error) {
            return $this->view->render($response, 'import/input.twig', ['input' => FormValues::scalars($input), 'errors' => $error->errors], 422);
        }
    }

    public function url(Request $request, Response $response): Response
    {
        $input = (array) $request->getParsedBody();
        try {
            $servings = Input::integer($input['servings_override'] ?? null, 'servings override', 1, true);
            $discovery = $this->urls->discover(Input::text($input['url'] ?? '', 'url'));
        } catch (ValidationException $error) {
            return $this->view->render($response, 'import/input.twig', ['input' => FormValues::scalars($input), 'errors' => $error->errors], 422);
        }
        return $this->renderDiscovery($response, $discovery, $servings);
    }

    public function html(Request $request, Response $response): Response
    {
        $input = (array) $request->getParsedBody();
        try {
            $servings = Input::integer($input['servings_override'] ?? null, 'servings override', 1, true);
            $discovery = $this->urls->fromHtml(Input::text($input['html'] ?? '', 'html', false), Input::text($input['source_url'] ?? '', 'source URL'));
        } catch (ValidationException $error) {
            $values = FormValues::scalars($input);
            if (strlen($values['html'] ?? '') > RecipeMetadataExtractor::MAX_HTML_BYTES) {
                $values['html'] = '';
            }
            return $this->view->render($response, 'import/input.twig', ['input' => $values, 'errors' => $error->errors], 422);
        }
        return $this->renderDiscovery($response, $discovery, $servings);
    }

    private function renderDiscovery(Response $response, array $discovery, ?int $servings): Response
    {
        if (count($discovery['candidates']) === 1) {
            try {
                $preview = $this->imports->preview($discovery['candidates'][0]['document'], 'schemaorg', $servings);
                $preview['warnings'] = array_merge($discovery['warnings'], $preview['warnings']);
                if ($discovery['candidates'][0]['source_fallback']) {
                    $preview['warnings'][] = 'Source URL uses the supplied recipe page URL.';
                }
                return $this->renderReview($response, $preview);
            } catch (ValidationException $error) {
                return $this->view->render($response, 'import/candidates.twig', $discovery + ['errors' => $error->errors, 'servings_override' => $servings], 422);
            }
        }
        return $this->view->render($response, 'import/candidates.twig', $discovery + ['servings_override' => $servings]);
    }

    public function preview(Request $request, Response $response): Response
    {
        $input = (array) $request->getParsedBody();
        $document = '';
        try {
            $document = Input::text($input['document'] ?? '', 'document', false);
            $upload = $request->getUploadedFiles()['document_file'] ?? null;
            if ($upload !== null && (!$upload instanceof UploadedFileInterface || $upload->getError() !== UPLOAD_ERR_NO_FILE)) {
                if (!$upload instanceof UploadedFileInterface || $upload->getError() !== UPLOAD_ERR_OK) {
                    throw new ValidationException(['upload' => 'The JSON file could not be uploaded. Choose a file no larger than 1 MiB.']);
                }
                if (trim($document) !== '') {
                    throw new ValidationException(['upload' => 'Paste JSON or upload a file, not both.']);
                }
                $stream = $upload->getStream();
                if ($stream->isSeekable()) {
                    $stream->rewind();
                }
                $document = $stream->read(CanonicalRecipe::MAX_BYTES + 1);
            }
            $preview = $this->imports->preview($document, Input::text($input['format'] ?? 'canonical', 'format'), Input::integer($input['servings_override'] ?? null, 'servings override', 1, true));
            return $this->renderReview($response, $preview);
        } catch (ValidationException $error) {
            return $this->view->render($response, 'import/input.twig', ['input' => array_replace(FormValues::scalars($input), ['document' => strlen($document) <= CanonicalRecipe::MAX_BYTES ? $document : '']), 'errors' => $error->errors], 422);
        }
    }

    public function commit(Request $request, Response $response): Response
    {
        $input = (array) $request->getParsedBody();
        $token = '';
        try {
            $token = Input::text($input['review_token'] ?? '', 'review token');
            if (!is_array($input['mappings'] ?? null)) {
                throw new ValidationException(['mappings' => 'Choose a mapping for each ingredient.']);
            }
            $id = $this->imports->commit($token, $input['mappings'], (bool) Input::boolean($input['confirmed'] ?? false, 'confirmation'));
            return $this->view->redirect($response, '/recipes/' . $id);
        } catch (ValidationException $error) {
            try {
                $review = $this->imports->review($token);
            } catch (ValidationException) {
                return $this->view->render($response, 'import/input.twig', ['errors' => $error->errors], 422);
            }
            $mappings = [];
            foreach (is_array($input['mappings'] ?? null) ? $input['mappings'] : [] as $index => $mapping) {
                $mappings[$index] = is_array($mapping) ? FormValues::scalars($mapping) : [];
            }
            return $this->renderReview($response, $review + ['errors' => $error->errors, 'mappings' => $mappings], 422);
        }
    }

    private function renderReview(Response $response, array $preview, int $status = 200): Response
    {
        return $this->view->render($response, 'import/review.twig', $preview + [
            'ingredients' => $this->ingredients->all(),
            'categories' => $this->ingredients->categories(),
        ], $status);
    }
}

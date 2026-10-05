<?php

declare(strict_types=1);

namespace App\Import;

use App\Service\ValidationException;
use JsonException;
use Opis\JsonSchema\Errors\ErrorFormatter;
use Opis\JsonSchema\Validator;
use App\Support\HttpUrl;
use stdClass;

final class CanonicalRecipe
{
    public const MAX_BYTES = 1048576;

    public function __construct(private string $schemaPath) {}

    public function decode(string $json): mixed
    {
        if (strlen($json) > self::MAX_BYTES) {
            throw new ValidationException(['document' => 'The document must be no larger than 1 MiB.']);
        }
        try {
            return json_decode($json, false, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException $error) {
            throw new ValidationException(['document' => 'Invalid JSON: ' . $error->getMessage()]);
        }
    }

    /** Validate against our local schema, never a schema supplied by the document. */
    public function validate(string $json): array
    {
        $document = $this->decode($json);
        $schema = json_decode((string) file_get_contents($this->schemaPath), false, 64, JSON_THROW_ON_ERROR);
        $validator = new Validator();
        $validator->setMaxErrors(20);
        $validator->setStopAtFirstError(false);
        $result = $validator->validate($document, $schema);
        if (!$result->isValid()) {
            $errors = [];
            foreach ((new ErrorFormatter())->format($result->error()) as $path => $messages) {
                $errors[$path] = $path . ': ' . implode(' ', $messages);
            }
            throw new ValidationException($errors);
        }
        // Preserve JSON object/array distinctions until schema validation completes.
        assert($document instanceof stdClass);
        $data = json_decode($json, true, 64, JSON_THROW_ON_ERROR);
        if (isset($data['source'])) {
            $sourceUrl = HttpUrl::normalize($data['source']['url']);
            if ($sourceUrl === null) {
                throw new ValidationException(['source' => 'Source URL must be a valid HTTP or HTTPS URL.']);
            }
            $data['source']['url'] = $sourceUrl;
        }
        // JSON Schema integers include numbers such as 4.0; normalize for the catalogue service.
        foreach (['servings', 'prep_time_minutes', 'cook_time_minutes'] as $field) {
            if (isset($data[$field])) {
                $data[$field] = (int) $data[$field];
            }
        }
        return $data;
    }

    public static function encode(array $recipe): string
    {
        return json_encode($recipe, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }
}

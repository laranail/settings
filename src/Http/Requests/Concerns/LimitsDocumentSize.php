<?php

declare(strict_types=1);

namespace Simtabi\Laranail\Settings\Http\Requests\Concerns;

use Closure;
use Illuminate\Contracts\Config\Repository;

/** Bounds the `document` of an import or a diff by `http.max_document_bytes`. */
trait LimitsDocumentSize
{
    /**
     * Measured as JSON, so the request's encoding (a form post, say) makes no difference.
     *
     * @return Closure(string, mixed, Closure(string): mixed): void
     */
    private function withinDocumentLimit(): Closure
    {
        $limit = $this->container->make(Repository::class)->integer('laranail.settings.http.max_document_bytes', 1_048_576);

        return static function (string $attribute, mixed $value, Closure $fail) use ($limit): void {
            if ($limit > 0 && strlen((string) json_encode($value, JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR)) > $limit) {
                $fail(sprintf('The document is larger than the %d bytes http.max_document_bytes allows.', $limit));
            }
        };
    }
}

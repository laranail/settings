<?php

declare(strict_types=1);

namespace Simtabi\Laranail\Settings\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Simtabi\Laranail\Settings\Exceptions\InvalidImport;
use Simtabi\Laranail\Settings\Data\Transfer\ExportDocument;
use Simtabi\Laranail\Settings\Http\Requests\Concerns\LimitsDocumentSize;

/** `POST /stores/{store}/import`: applied only when `apply` is true. */
final class ImportStoreRequest extends FormRequest
{
    use LimitsDocumentSize;

    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        return ['document' => ['bail', 'required', 'array', $this->withinDocumentLimit()], 'apply' => ['nullable', 'boolean']];
    }

    /** @throws InvalidImport */
    public function document(): ExportDocument
    {
        return ExportDocument::fromArray($this->array('document'));
    }
}

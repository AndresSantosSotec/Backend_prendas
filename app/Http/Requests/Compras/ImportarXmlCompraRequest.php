<?php

namespace App\Http\Requests\Compras;

use Illuminate\Foundation\Http\FormRequest;

class ImportarXmlCompraRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'xml_content' => 'required_without:xml_file|nullable|string',
            'xml_file' => 'required_without:xml_content|nullable|file|max:2048',
        ];
    }

    public function messages(): array
    {
        return [
            'xml_content.required_without' => 'Debe proporcionar el contenido XML o adjuntar un archivo .xml.',
            'xml_file.required_without' => 'Debe adjuntar un archivo .xml o pegar su contenido.',
        ];
    }
}

<?php

namespace App\Http\Requests\Enfermeria;

use App\Models\Enfermeria\EnfermeriaCategoria;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class EnfermeriaCategoriaRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $isRequired = $this->isMethod('POST') ? 'required' : 'sometimes';
        $id = $this->route('id');

        // Nombre único al crear o al renombrar. Editar una categoría sin cambiarle el nombre no
        // se bloquea aunque ya exista repetida (hay duplicados viejos en la base).
        $renombra = $this->isMethod('POST') || trim((string) $this->input('nombre')) !== trim((string) EnfermeriaCategoria::whereKey($id)->value('nombre'));

        return [
            'nombre' => array_values(array_filter([
                $isRequired,
                'string',
                'max:200',
                $renombra ? Rule::unique('enfermeria_categoria', 'nombre')->ignore($id) : null,
            ])),
            'tratamiento_sugerido' => [
                'nullable',
                'string',
                'max:350',
            ],
            'activo' => [
                'nullable',
                'integer',
                'in:0,1',
            ],
        ];
    }

    public function messages(): array
    {
        return [
            'nombre.required' => 'El nombre es obligatorio',
            'nombre.string' => 'El nombre debe ser una cadena de texto',
            'nombre.max' => 'El nombre no puede superar los 200 caracteres',
            'nombre.unique' => 'Ya existe una categoría con ese nombre',

            'tratamiento_sugerido.string' => 'El tratamiento sugerido debe ser una cadena de texto',
            'tratamiento_sugerido.max' => 'El tratamiento sugerido no puede superar los 350 caracteres',

            'activo.integer' => 'El estado debe ser un número entero',
            'activo.in' => 'El estado debe ser 0 (inactivo) o 1 (activo)',
        ];
    }
}
